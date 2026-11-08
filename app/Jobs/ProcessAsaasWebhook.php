<?php

namespace App\Jobs;

use App\Enums\GabineteStatus;
use App\Models\Gabinete;
use App\Models\WebhookEvent;
use App\Services\Asaas\AsaasNaoConfiguradoException;
use App\Services\Asaas\AsaasService;
use App\Services\Gabinete\GabineteStateMachine;
use App\Services\Gabinete\TransicaoInvalidaException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Processa um evento de webhook do Asaas. RECONSULTA a API do Asaas antes de
 * liberar acesso — nunca confia no corpo do webhook.
 */
class ProcessAsaasWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public function __construct(private readonly int $webhookEventId) {}

    public function handle(AsaasService $asaas, GabineteStateMachine $stateMachine): void
    {
        $evento = WebhookEvent::find($this->webhookEventId);

        if (! $evento || $evento->status === 'processado') {
            return; // idempotente
        }

        $payload = $evento->payload ?? [];
        $subscriptionId = $this->extrairSubscriptionId($payload);

        if (! $subscriptionId) {
            $this->marcar($evento, 'ignorado', 'Sem subscription id no payload.');

            return;
        }

        $gabinete = Gabinete::where('gateway_subscription_id', $subscriptionId)->first();

        if (! $gabinete) {
            $this->marcar($evento, 'ignorado', 'Nenhum gabinete para a assinatura.');

            return;
        }

        try {
            $this->aplicar($gabinete, $payload, $subscriptionId, $asaas, $stateMachine);
        } catch (AsaasNaoConfiguradoException $e) {
            $this->marcar($evento, 'ignorado', 'Asaas não configurado.');

            return;
        } catch (\Throwable $e) {
            $this->marcar($evento, 'falhou', $e->getMessage());
            throw $e; // permite retry
        }

        $this->marcar($evento, 'processado');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function aplicar(Gabinete $gabinete, array $payload, string $subscriptionId, AsaasService $asaas, GabineteStateMachine $sm): void
    {
        $tipoEvento = (string) ($payload['event'] ?? '');
        $paymentId = $payload['payment']['id'] ?? null;

        try {
            // Eventos de pagamento: reconsulta a PRÓPRIA COBRANÇA do evento antes
            // de liberar (nunca confia no corpo; protege contra evento forjado).
            if (in_array($tipoEvento, ['PAYMENT_CONFIRMED', 'PAYMENT_RECEIVED'], true)) {
                if (! $paymentId) {
                    return; // sem cobrança para reconsultar → não ativa
                }

                $pagamento = $asaas->obterPagamento((string) $paymentId);
                $status = strtoupper((string) ($pagamento['status'] ?? ''));

                // Só libera se a cobrança estiver REALMENTE confirmada/recebida.
                if (! in_array($status, AsaasService::STATUS_PAGO, true)) {
                    return;
                }

                // Defesa em profundidade: a cobrança RECONSULTADA precisa
                // pertencer à MESMA assinatura do gabinete-alvo (identificado
                // acima pelo subscription id do payload). Só explorável se o
                // token do webhook vazar, mas é uma checagem barata — evita
                // que uma cobrança de OUTRA assinatura ative este gabinete.
                $subscriptionDoPagamento = $pagamento['subscription'] ?? null;
                if ($subscriptionDoPagamento !== $subscriptionId) {
                    Log::warning('Webhook Asaas ignorado: subscription da cobrança não bate com o gabinete-alvo.', [
                        'gabinete_id' => $gabinete->id,
                        'payment_id' => $paymentId,
                        'subscription_esperada' => $subscriptionId,
                        'subscription_da_cobranca' => $subscriptionDoPagamento,
                    ]);

                    return;
                }

                // Ativa independentemente do status de origem do pagamento:
                // - assinatura_pendente → onboarding PRO direto
                // - trial / trial_expirado → upgrade PRO (o trial pagou; se pagou
                //   após expirar, a subscription pendente ainda valida o pagamento)
                if (in_array($gabinete->status, [
                    GabineteStatus::AssinaturaPendente,
                    GabineteStatus::Trial,
                    GabineteStatus::TrialExpirado,
                ], true)) {
                    $sm->ativarPorPagamento($gabinete);

                    return;
                }

                // Regularização após inadimplência → reativa.
                if ($gabinete->status === GabineteStatus::Inadimplente) {
                    $sm->transicionar($gabinete, GabineteStatus::Ativo);
                }

                return;
            }

            // Pagamento vencido → inadimplente.
            if ($tipoEvento === 'PAYMENT_OVERDUE' && $gabinete->status === GabineteStatus::Ativo) {
                $sm->transicionar($gabinete, GabineteStatus::Inadimplente);
            }
        } catch (TransicaoInvalidaException $e) {
            Log::warning('Transição ignorada no webhook Asaas.', [
                'gabinete_id' => $gabinete->id,
                'evento' => $tipoEvento,
                'erro' => $e->getMessage(),
            ]);
        }
    }

    private function extrairSubscriptionId(array $payload): ?string
    {
        return $payload['payment']['subscription']
            ?? $payload['subscription']['id']
            ?? $payload['payment']['subscriptionId']
            ?? null;
    }

    private function marcar(WebhookEvent $evento, string $status, ?string $erro = null): void
    {
        $evento->status = $status;
        $evento->erro = $erro;
        $evento->processado_em = now();
        $evento->save();
    }
}
