<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Atualização da legenda de uma foto (salva no blur pelo front).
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
        ];
    }

    public function messages(): array
    {
        return [
            'legenda.max' => 'A legenda deve ter no máximo 255 caracteres.',
        ];
    }
}
