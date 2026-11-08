<?php

namespace App\Http\Requests\Onboarding;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Escolha de plano no onboarding. Só `trial` ou `pro` — `cortesia` é exclusivo
 * do fluxo manual (super_admin) e nunca vem do payload público.
 */
class EscolherPlanoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'plano' => 'required|in:trial,pro',
        ];
    }

    public function messages(): array
    {
        return [
            'plano.required' => 'O plano é obrigatório.',
            'plano.in' => 'Plano inválido. Escolha entre trial ou pro.',
        ];
    }
}
