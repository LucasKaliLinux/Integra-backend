<?php

namespace App\Http\Requests\Onboarding;

use Illuminate\Foundation\Http\FormRequest;

class SolicitarAcessoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'titulo_eleitoral' => 'required|string|size:12',
            'mensagem' => 'nullable|string|max:1000',
        ];
    }

    public function messages(): array
    {
        return [
            'titulo_eleitoral.required' => 'O título eleitoral é obrigatório.',
            'titulo_eleitoral.size' => 'O título eleitoral deve ter 12 dígitos.',
        ];
    }
}
