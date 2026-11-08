<?php

namespace App\Services\Asaas;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Models\ClaimAuditoria;
use App\Models\Gabinete;
use App\Models\User;
use App\Services\Gabinete\GabineteStateMachine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Orquestra o checkout/downgrade da assinatura PRO no Asaas. Extraído de
 * PlanoController para separar orquestração de gateway da resolução de
 * ownership/autorização (que PERMANECE no controller).
 *
 * REGRA DE SEGURANÇA: este service SEMPRE recebe um `Gabinete` já resolvido e
 * autorizado pelo caller — NUNCA aceita um `gabinete_id` cru para refazer o
 * fetch. Isso não é estilo, é para não reabrir a porta de IDOR que a
 * resolução via `$request->user()->deputado->gabinete` fecha no controller.
 */
class AssinaturaService
{
    public function __construct(
        private readonly AsaasService $asaas,
        private readonly GabineteStateMachine $stateMachine,
    ) {}

    /**
     * Elegível ao checkout:
     *  - onboarding PRO direto: status assinatura_pendente; OU
     *  - upgrade a partir de um trial ATIVO: status Trial (preserva acesso
     *    até o webhook confirmar o pagamento).
     */
    public function elegivelParaCheckout(Gabinete $gabinete): bool
    {
        return $gabinete->status === GabineteStatus::AssinaturaPendente
            || $gabinete->status === GabineteStatus::Trial;
    }

    /**
     * Cria (ou reaproveita, idempotente) o cliente e a assinatura no Asaas,
     * persiste os gateway ids + auditoria, e resolve o link de pagamento
     * (best-effort). Pode lançar AsaasNaoConfiguradoException/
     * AsaasRequestException — o caller (controller) traduz para a resposta
     * HTTP.
     *
     * @return array{assinatura: array<string, mixed>, link_pagamento: ?string}
     */
    public function checkout(
        Gabinete $gabinete,
        User $user,
        string $cpfCnpj,
        string $formaPagamento,
        ?string $ip,
        ?string $userAgent,
    ): array {
        // Idempotência: reaproveita o cliente já criado num retry (evita
        // cliente órfão/duplicado no Asaas). Persistimos o customer id ASSIM
        // QUE ele existe, para o retry reusar.
        if (! $gabinete->gateway_customer_id) {
            $cliente = $this->asaas->criarCliente([
                'name' => $user->deputado?->nome ?? $user->name,
                'email' => $user->email,
                'cpfCnpj' => preg_replace('/\D/', '', $cpfCnpj),
                'externalReference' => 'gabinete:'.$gabinete->id,
            ]);

            $gabinete->gateway_customer_id = $cliente['id'] ?? null;
            $gabinete->save();
        }

        // Idempotência: se a assinatura já existe (retry após sucesso), reusa
        // em vez de duplicar; caso contrário cria.
        if ($gabinete->gateway_subscription_id) {
            $assinatura = $this->asaas->obterAssinatura($gabinete->gateway_subscription_id);
        } else {
            $assinatura = $this->asaas->criarAssinatura([
                'customer' => $gabinete->gateway_customer_id,
                'billingType' => $formaPagamento,
                'value' => (float) config('onboarding.pro_preco'),
                'cycle' => 'MONTHLY',
                'description' => (string) config('onboarding.pro_descricao'),
                'externalReference' => 'gabinete:'.$gabinete->id,
            ]);
        }

        DB::transaction(function () use ($gabinete, $user, $assinatura, $ip, $userAgent) {
            // gateway_subscription_id só é gravado quando a assinatura existe de
            // fato — nunca "pela metade".
            $gabinete->gateway_subscription_id = $assinatura['id'] ?? $gabinete->gateway_subscription_id;
            $gabinete->save();

            // Auditoria APPEND-ONLY do claim de titularidade (antifraude).
            ClaimAuditoria::create([
                'user_id' => $user->id,
                'gabinete_id' => $gabinete->id,
                'titulo_reivindicado' => $user->deputado?->titulo_eleitoral,
                'plano' => GabinetePlano::Pro->value,
                'ip' => $ip,
                'user_agent' => $userAgent,
                'gateway_transaction_id' => $assinatura['id'] ?? null,
            ]);
        });

        // Link de pagamento: a SUBSCRIPTION do Asaas NÃO traz `invoiceUrl` — esse
        // campo pertence à COBRANÇA (payment) gerada pela assinatura. Buscamos a
        // 1ª cobrança para extrair o link. BEST-EFFORT: uma falha aqui NÃO pode
        // derrubar o checkout nem desfazer a assinatura já registrada acima; o
        // front tem fallback e o usuário pode reabrir a fatura depois.
        $linkPagamento = $assinatura['invoiceUrl'] ?? null;

        if (! $linkPagamento && ! empty($assinatura['id'])) {
            try {
                $pagamentos = $this->asaas->obterPagamentosDaAssinatura($assinatura['id']);
                $linkPagamento = $pagamentos[0]['invoiceUrl'] ?? $pagamentos[0]['bankSlipUrl'] ?? null;
            } catch (\Throwable $e) {
                // Sem CPF/CNPJ no log — só ids e a mensagem técnica.
                Log::warning('Falha ao obter cobrança da assinatura para o link de pagamento.', [
                    'gabinete_id' => $gabinete->id,
                    'subscription_id' => $assinatura['id'] ?? null,
                    'erro' => $e->getMessage(),
                ]);
            }
        }

        return ['assinatura' => $assinatura, 'link_pagamento' => $linkPagamento];
    }

    /**
     * "Voltar / trocar de plano": assinatura_pendente → email_verificado.
     * REGRA: pagamento SEMPRE vence. Reconsulta o gateway sob lock antes de
     * qualquer downgrade; se estiver pago, aborta e ativa. O cancelamento no
     * Asaas roda FORA do lock, após o commit (reconciliável).
     *
     * @return array{tipo:string, gabinete:Gabinete, cancelar?:?string}
     */
    public function voltar(Gabinete $gabineteBase, User $user, ?string $ip, ?string $userAgent): array
    {
        $resultado = DB::transaction(function () use ($gabineteBase, $user, $ip, $userAgent) {
            // Lock + releitura fresca do status.
            $gabinete = Gabinete::whereKey($gabineteBase->id)->lockForUpdate()->firstOrFail();

            // Já ativo → pagamento venceu; nada a desfazer.
            if ($gabinete->status === GabineteStatus::Ativo) {
                return ['tipo' => 'ja_pago', 'gabinete' => $gabinete];
            }

            // Estado mudou para algo que não é assinatura_pendente nem ativo.
            if ($gabinete->status !== GabineteStatus::AssinaturaPendente) {
                return ['tipo' => 'conflito', 'gabinete' => $gabinete];
            }

            // PAGAMENTO SEMPRE VENCE: reconsulta o gateway ANTES de cancelar.
            // "Pago" = existe COBRANÇA confirmada/recebida (NÃO o status ACTIVE
            // da assinatura, que já nasce ACTIVE sem qualquer pagamento).
            if ($gabinete->cobrancaGerada()) {
                try {
                    $pago = $this->asaas->assinaturaTemPagamentoConfirmado($gabinete->gateway_subscription_id);
                } catch (AsaasNaoConfiguradoException|\Throwable) {
                    // Não dá para provar que NÃO pagou → não faz downgrade.
                    return ['tipo' => 'gateway_indisponivel', 'gabinete' => $gabinete];
                }

                if ($pago) {
                    // Já pago → ativa e manda para o dashboard; nada a cancelar.
                    $this->stateMachine->ativarPorPagamento($gabinete);
                    $this->auditar($gabinete, $user, $ip, $userAgent, 'voltar_abortado_ja_pago', $gabinete->gateway_subscription_id);

                    return ['tipo' => 'ja_pago', 'gabinete' => $gabinete];
                }
            }

            // Comprovadamente NÃO pago (ou sem cobrança) → downgrade.
            $subscriptionId = $gabinete->gateway_subscription_id;
            $this->stateMachine->voltarParaEscolhaDePlano($gabinete);
            $this->auditar($gabinete, $user, $ip, $userAgent, 'downgrade_voltar', $subscriptionId);

            return ['tipo' => 'downgrade', 'gabinete' => $gabinete, 'cancelar' => $subscriptionId];
        });

        // Cancelamento no Asaas roda FORA do lock, após o commit. Reconciliável.
        if (($resultado['tipo'] ?? null) === 'downgrade' && ! empty($resultado['cancelar'])) {
            $this->cancelarAssinaturaSeguro($resultado['cancelar'], $resultado['gabinete']->id);
        }

        return $resultado;
    }

    private function auditar(Gabinete $gabinete, User $user, ?string $ip, ?string $userAgent, string $decisao, ?string $subscriptionId = null): void
    {
        ClaimAuditoria::create([
            'user_id' => $user->id,
            'gabinete_id' => $gabinete->id,
            'titulo_reivindicado' => $user->deputado?->titulo_eleitoral,
            'plano' => GabinetePlano::Pro->value,
            'ip' => $ip,
            'user_agent' => $userAgent,
            'gateway_transaction_id' => $subscriptionId,
            'decisao' => $decisao,
            'decidido_em' => now(),
        ]);
    }

    private function cancelarAssinaturaSeguro(string $subscriptionId, int $gabineteId): void
    {
        try {
            $this->asaas->cancelarAssinatura($subscriptionId);
        } catch (\Throwable $e) {
            // Não reverte o downgrade: deixa reconciliável (o guard do webhook
            // impede que um pagamento tardio ressuscite a assinatura abandonada).
            Log::warning('Falha ao cancelar assinatura no Asaas após "voltar".', [
                'gabinete_id' => $gabineteId,
                'subscription_id' => $subscriptionId,
                'erro' => $e->getMessage(),
            ]);
        }
    }
}
