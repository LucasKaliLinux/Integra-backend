<?php

namespace App\Services\Asaas;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente do gateway Asaas. Lê TODAS as credenciais de config/services.php
 * (que por sua vez vêm de .env). NUNCA loga o corpo com segredos.
 *
 * A fonte da verdade do pagamento é o Asaas — o status local é só espelho.
 */
class AsaasService
{
    /**
     * Status de COBRANÇA (payment) que significam pagamento efetivado. NÃO
     * confundir com o status da assinatura (subscription), que é ACTIVE desde
     * a criação e NÃO indica pagamento.
     */
    public const STATUS_PAGO = ['CONFIRMED', 'RECEIVED', 'RECEIVED_IN_CASH'];

    private string $baseUrl;

    private ?string $apiKey;

    private int $timeout;

    public function __construct()
    {
        $config = config('services.asaas');
        $this->baseUrl = rtrim((string) $config['base_url'], '/');
        $this->apiKey = $config['api_key'] ?: null;
        $this->timeout = (int) $config['timeout'];
    }

    public function configurado(): bool
    {
        return ! empty($this->apiKey);
    }

    private function client(): PendingRequest
    {
        if (! $this->configurado()) {
            throw new AsaasNaoConfiguradoException(
                'Integração Asaas não configurada (defina ASAAS_API_KEY no .env).'
            );
        }

        return Http::baseUrl($this->baseUrl)
            ->timeout($this->timeout)
            ->acceptJson()
            ->withHeaders(['access_token' => $this->apiKey]);
    }

    /**
     * @param  array<string, mixed>  $dados
     * @return array<string, mixed>
     */
    public function criarCliente(array $dados): array
    {
        return $this->processar($this->client()->post('/customers', $dados));
    }

    /**
     * @param  array<string, mixed>  $dados
     * @return array<string, mixed>
     */
    public function criarAssinatura(array $dados): array
    {
        return $this->processar($this->client()->post('/subscriptions', $dados));
    }

    /**
     * @return array<string, mixed>
     */
    public function obterAssinatura(string $id): array
    {
        return $this->processar($this->client()->get("/subscriptions/{$id}"));
    }

    /**
     * @return array<string, mixed>
     */
    public function obterPagamento(string $id): array
    {
        return $this->processar($this->client()->get("/payments/{$id}"));
    }

    /**
     * Cobranças (payments) de uma assinatura. GET /subscriptions/{id}/payments
     * → { data: [ { id, status, ... }, ... ] }.
     *
     * @return list<array<string, mixed>>
     */
    public function obterPagamentosDaAssinatura(string $subscriptionId): array
    {
        $resposta = $this->processar($this->client()->get("/subscriptions/{$subscriptionId}/payments"));

        return $resposta['data'] ?? [];
    }

    /**
     * "Já pagou?" — verdadeiro só se ALGUMA cobrança da assinatura estiver
     * CONFIRMED/RECEIVED. NÃO usa o status da assinatura (ACTIVE desde a
     * criação não significa pagamento).
     */
    public function assinaturaTemPagamentoConfirmado(string $subscriptionId): bool
    {
        foreach ($this->obterPagamentosDaAssinatura($subscriptionId) as $pagamento) {
            $status = strtoupper((string) ($pagamento['status'] ?? ''));

            if (in_array($status, self::STATUS_PAGO, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cancela a assinatura no gateway (usado ao reprovar revisão/suspender).
     *
     * @return array<string, mixed>
     */
    public function cancelarAssinatura(string $id): array
    {
        return $this->processar($this->client()->delete("/subscriptions/{$id}"));
    }

    /**
     * Cancelamento BEST-EFFORT da assinatura: NO-OP sem assinatura; engole falha
     * do gateway apenas logando, para que a operação LOCAL que o chama
     * (suspensão por fraude, exclusão de deputado) nunca seja bloqueada por
     * indisponibilidade/descompasso do Asaas — reconciliável depois.
     *
     * Ponto ÚNICO desse try/catch: tanto a GabineteStateMachine quanto o
     * DeputadoDeletionService delegam aqui em vez de duplicar a lógica.
     *
     * @param  array<string, mixed>  $contexto  metadados para o log (ex.: gabinete_id)
     */
    public function cancelarAssinaturaSeguro(?string $subscriptionId, array $contexto = []): void
    {
        if (! $subscriptionId) {
            return;
        }

        try {
            $this->cancelarAssinatura($subscriptionId);
        } catch (AsaasNaoConfiguradoException $e) {
            Log::warning('Asaas não configurado ao cancelar assinatura.', $contexto);
        } catch (\Throwable $e) {
            Log::error('Falha ao cancelar assinatura no Asaas.', $contexto + ['erro' => $e->getMessage()]);
        }
    }

    /**
     * Trata a resposta do gateway: em 4xx/5xx, relança como AsaasRequestException
     * já SANITIZADA (sem o wrapper "HTTP request returned status code..." nem o
     * corpo bruto). Em vez de `->throw()`, que vazaria o texto técnico.
     *
     * @return array<string, mixed>
     */
    private function processar(Response $response): array
    {
        if ($response->failed()) {
            throw AsaasRequestException::fromResponse($response);
        }

        return $response->json() ?? [];
    }
}
