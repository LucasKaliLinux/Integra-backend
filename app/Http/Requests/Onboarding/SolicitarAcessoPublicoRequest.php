<?php

namespace App\Http\Requests\Onboarding;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Solicitação de acesso PÚBLICA (visitante sem conta). Direcionado aqui quando
 * o /register bate num deputado cujo gabinete já existe.
 */
class SolicitarAcessoPublicoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'nome' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'titulo_eleitoral' => 'required|string|size:12',
            'mensagem' => 'nullable|string|max:1000',
        ];
    }

    public function messages(): array
    {
        return [
            'nome.required' => 'O nome é obrigatório.',
            'email.required' => 'O e-mail é obrigatório.',
            'email.email' => 'Informe um e-mail válido.',
            'titulo_eleitoral.required' => 'O título eleitoral é obrigatório.',
            'titulo_eleitoral.size' => 'O título eleitoral deve ter 12 dígitos.',
        ];
    }
}
