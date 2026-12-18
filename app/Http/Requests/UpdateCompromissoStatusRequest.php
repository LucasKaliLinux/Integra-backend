<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Atualização rápida APENAS do status do compromisso (toggle no calendário /
 * drawer). Aceita somente `status` — qualquer outro campo é ignorado. A
 * autorização (ownership + role) é feita por Policy no controller.
 */
class UpdateCompromissoStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => 'required|in:confirmado,aguardando,concluido,cancelado',
        ];
    }

    public function messages(): array
    {
        return [
            'status.required' => 'O status é obrigatório.',
            'status.in' => 'Status inválido.',
        ];
    }
}
