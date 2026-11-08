<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class GerarInsightRequest extends FormRequest
{
    /**
     * A autorização de papel/escopo é feita via Policy no controller.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'observacao' => ['nullable', 'string', 'max:800'],
        ];
    }

    public function messages(): array
    {
        return [
            'observacao.string' => 'A observação deve ser um texto.',
            'observacao.max' => 'A observação pode ter no máximo 800 caracteres.',
        ];
    }
}
