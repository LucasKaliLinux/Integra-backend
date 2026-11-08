<?php

namespace App\Http\Requests\Onboarding;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * Cadastro público (fluxo semi-automático).
 *
 * C2: NENHUM campo de controle aqui (deputado_id, role, status, ativo,
 * revisao_interna, email_verified_at). Tudo isso é definido SERVER-SIDE.
 */
class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            // SEM unique:users,email — a duplicidade é tratada no serviço com
            // resposta genérica (anti-enumeração) e reenvio do link para
            // pré-cadastros pendentes. Validar unicidade aqui vazaria a existência
            // de contas reais e bloquearia o reenvio.
            'email' => 'required|email|max:255',
            'password' => [
                'required',
                Password::min(8)->mixedCase()->numbers()->symbols(),
            ],
            'titulo_eleitoral' => 'required|string|size:12',
            'aceite_termos' => 'required|accepted',
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'O nome é obrigatório.',
            'email.required' => 'O e-mail é obrigatório.',
            'email.email' => 'O e-mail deve ser um endereço válido.',
            'password.required' => 'A senha é obrigatória.',
            'password.min' => 'A senha deve ter no mínimo :min caracteres.',
            'titulo_eleitoral.required' => 'O título eleitoral é obrigatório.',
            'titulo_eleitoral.size' => 'O título eleitoral deve ter 12 dígitos.',
            'aceite_termos.required' => 'É necessário aceitar os termos de uso.',
            'aceite_termos.accepted' => 'É necessário aceitar os termos de uso.',
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'nome',
            'email' => 'e-mail',
            'password' => 'senha',
            'titulo_eleitoral' => 'título eleitoral',
        ];
    }
}
