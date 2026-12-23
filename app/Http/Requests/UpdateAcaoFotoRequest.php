<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Edição por foto: legenda (salva no blur pelo front) e data do evento. Só os
 * campos enviados são alterados (validated() devolve o subconjunto presente).
 */
class UpdateAcaoFotoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'legenda' => ['nullable', 'string', 'max:255'],
            'data' => ['nullable', 'date'],
        ];
    }

    public function messages(): array
    {
        return [
            'legenda.max' => 'A legenda deve ter no máximo 255 caracteres.',
            'data.date' => 'Data inválida.',
        ];
    }
}
