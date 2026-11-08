<?php

namespace App\Http\Requests\Onboarding;

use Illuminate\Foundation\Http\FormRequest;

class DecidirSolicitacaoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decisao' => 'required|in:aprovada,recusada',
            // Papel concedido ao aprovar — nunca acima de admin, default cabinet
            // (menor privilégio). Definido server-side se ausente.
            'papel' => 'nullable|in:manager,cabinet',
        ];
    }

    public function messages(): array
    {
        return [
            'decisao.required' => 'A decisão é obrigatória.',
            'decisao.in' => 'Decisão inválida.',
            'papel.in' => 'Papel inválido.',
        ];
    }
}
