<?php

namespace App\Http\Controllers\Onboarding;

use App\Http\Controllers\Controller;
use App\Http\Requests\Onboarding\ForgotPasswordRequest;
use App\Http\Requests\Onboarding\ResetPasswordRequest;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Redefinição de senha via broker padrão (guard web / provider users) — o mesmo
 * broker usado pelo convite de acesso (ConviteAcessoGabinete::Password::createToken).
 */
class PasswordResetController extends Controller
{
    /**
     * POST /reset-password — consome o token do convite / do "esqueci a senha".
     */
    public function reset(ResetPasswordRequest $request)
    {
        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                ])->setRememberToken(Str::random(60));

                $user->save();

                event(new PasswordReset($user));
            }
        );

        if ($status === Password::PasswordReset) {
            return response()->json([
                'message' => 'Senha definida com sucesso. Você já pode entrar.',
            ]);
        }

        // Anti-enumeração: NUNCA eco a mensagem crua do broker (`__($status)`),
        // que distingue "e-mail inexistente" de "token inválido/expirado" e
        // permitiria descobrir contas cadastradas testando qualquer token.
        // Mesma mensagem genérica para QUALQUER falha.
        $mensagemGenerica = 'Link inválido ou expirado. Solicite um novo.';

        return response()->json([
            'message' => $mensagemGenerica,
            'errors' => ['email' => [$mensagemGenerica]],
        ], 422);
    }

    /**
     * POST /forgot-password — dispara o link de redefinição. Anti-enumeração:
     * resposta genérica exista ou não o e-mail.
     */
    public function forgot(ForgotPasswordRequest $request)
    {
        Password::sendResetLink($request->only('email'));

        return response()->json([
            'message' => 'Se o e-mail estiver cadastrado, enviamos um link para redefinir a senha.',
        ]);
    }
}
