<?php

namespace App\Http\Requests\Onboarding;

use Illuminate\Foundation\Http\FormRequest;

class CheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Forma de cobrança da recorrência no Asaas.
            'forma_pagamento' => 'required|in:PIX,BOLETO,CREDIT_CARD,UNDEFINED',
            // Documento do titular (obrigatório para criar cliente no Asaas).
            // Valida os dígitos verificadores localmente para evitar idas ao
            // gateway com documentos obviamente inválidos.
            'cpf_cnpj' => ['required', 'string', function (string $attribute, mixed $value, callable $fail) {
                if (! self::documentoValido((string) $value)) {
                    $fail('O CPF/CNPJ informado é inválido.');
                }
            }],
        ];
    }

    public function messages(): array
    {
        return [
            'forma_pagamento.required' => 'A forma de pagamento é obrigatória.',
            'forma_pagamento.in' => 'Forma de pagamento inválida.',
            'cpf_cnpj.required' => 'O CPF/CNPJ é obrigatório.',
        ];
    }

    /**
     * Valida CPF (11 dígitos) ou CNPJ (14 dígitos) pelos dígitos verificadores.
     */
    private static function documentoValido(string $documento): bool
    {
        $numero = preg_replace('/\D/', '', $documento);

        return match (strlen((string) $numero)) {
            11 => self::cpfValido($numero),
            14 => self::cnpjValido($numero),
            default => false,
        };
    }

    private static function cpfValido(string $cpf): bool
    {
        // Rejeita sequências repetidas (000..., 111..., etc.).
        if (preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }

        for ($t = 9; $t < 11; $t++) {
            $soma = 0;
            for ($i = 0; $i < $t; $i++) {
                $soma += (int) $cpf[$i] * (($t + 1) - $i);
            }
            $digito = ((10 * $soma) % 11) % 10;
            if ((int) $cpf[$t] !== $digito) {
                return false;
            }
        }

        return true;
    }

    private static function cnpjValido(string $cnpj): bool
    {
        if (preg_match('/^(\d)\1{13}$/', $cnpj)) {
            return false;
        }

        $pesos1 = [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
        $pesos2 = [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];

        foreach ([[12, $pesos1], [13, $pesos2]] as [$posicao, $pesos]) {
            $soma = 0;
            for ($i = 0; $i < $posicao; $i++) {
                $soma += (int) $cnpj[$i] * $pesos[$i];
            }
            $resto = $soma % 11;
            $digito = $resto < 2 ? 0 : 11 - $resto;
            if ((int) $cnpj[$posicao] !== $digito) {
                return false;
            }
        }

        return true;
    }
}
