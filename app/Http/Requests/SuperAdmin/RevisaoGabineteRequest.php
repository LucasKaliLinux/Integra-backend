<?php

namespace App\Http\Requests\SuperAdmin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Decisão da revisão interna (antifraude) de um gabinete PRO.
 */
class RevisaoGabineteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decisao' => 'required|in:aprovada,reprovada',
            // Quando reprovada por fraude, suspende o gabinete e cancela no Asaas.
            'fraude' => 'nullable|boolean',
            'motivo' => 'nullable|string|max:1000',
        ];
    }

    public function messages(): array
    {
        return [
            'decisao.required' => 'A decisão é obrigatória.',
            'decisao.in' => 'Decisão inválida.',
        ];
    }
}
