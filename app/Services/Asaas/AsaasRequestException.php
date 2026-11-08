<?php

namespace App\Services\Asaas;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Erro 4xx/5xx retornado pelo Asaas, já SANITIZADO. Guarda apenas as
 * descrições conhecidas (`errors[].description`, que vêm em português e são
 * apropriadas ao usuário) — NUNCA o wrapper técnico "HTTP request returned
 * status code ..." nem o corpo bruto/segredos.
 */
class AsaasRequestException extends RuntimeException
{
    /** @var list<string> */
    private array $descricoes = [];

    private int $statusCode = 0;

    public static function fromResponse(Response $response): self
    {
        $descricoes = [];
        $body = $response->json();

        if (is_array($body) && ! empty($body['errors']) && is_array($body['errors'])) {
            foreach ($body['errors'] as $erro) {
                if (is_array($erro) && ! empty($erro['description'])) {
                    $descricoes[] = (string) $erro['description'];
                }
            }
        }

        // A mensagem interna NUNCA carrega o corpo bruto — só as descrições.
        $e = new self($descricoes !== []
            ? implode(' ', $descricoes)
            : 'Falha na requisição ao gateway de pagamento.');

        $e->descricoes = $descricoes;
        $e->statusCode = $response->status();

        return $e;
    }

    /** @return list<string> */
    public function descricoes(): array
    {
        return $this->descricoes;
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * Mensagem pronta para o usuário: descrições do Asaas ou fallback genérico.
     */
    public function mensagemUsuario(): string
    {
        if ($this->descricoes !== []) {
            return implode(' ', $this->descricoes);
        }

        return 'Não foi possível validar seus dados de pagamento. Verifique o CPF/CNPJ informado.';
    }
}
