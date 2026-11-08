<?php

namespace App\Http\Controllers\Onboarding;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Gabinete\GabineteStateMachine;
use App\Services\Onboarding\OnboardingService;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\Request;

class EmailVerificationController extends Controller
{
    public function __construct(
        private readonly GabineteStateMachine $stateMachine,
        private readonly OnboardingService $onboarding,
    ) {}

    /**
     * Rota assinada (middleware `signed:relative` + throttle). Idempotente.
     * Nome da rota: `verification.verify` (esperado pelo notification nativo).
     */
    public function verify(Request $request, int $id, string $hash)
    {
        $user = User::findOrFail($id);

        // Confere o hash do e-mail (defesa extra além da assinatura da URL).
        if (! hash_equals(sha1($user->getEmailForVerification()), (string) $hash)) {
            return response()->json(['message' => 'Link de verificação inválido.'], 403);
        }

        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'E-mail já verificado.']);
        }

        $user->markEmailAsVerified();
        event(new Verified($user));

        if ($user->deputado_id === null) {
            // Pré-cadastro do onboarding: a MATERIALIZAÇÃO (Deputado + Gabinete +
            // role admin) acontece agora, só após o e-mail confirmado. Quem
            // verifica primeiro cria o gabinete; o perdedor da corrida recai em
            // solicitar_acesso (o gabinete já existe de verdade).
            $resultado = $this->onboarding->materializar($user);

            if ($resultado['action'] === 'solicitar_acesso') {
                return response()->json([
                    'message' => 'E-mail verificado. Este deputado já possui um gabinete; '
                        .'solicite acesso ao administrador.',
                    'action' => 'solicitar_acesso',
                ]);
            }

            return response()->json(['message' => 'E-mail verificado com sucesso.']);
        }

        // Fluxo manual/legado (usuário já vinculado a um gabinete): apenas avança
        // o estado — idempotente na state machine.
        $gabinete = $user->deputado?->gabinete;
        if ($gabinete) {
            $this->stateMachine->marcarEmailVerificado($gabinete);
        }

        return response()->json(['message' => 'E-mail verificado com sucesso.']);
    }

    /**
     * Reenvio do link de verificação. Rota autenticada + throttle `verify-resend`.
     */
    public function resend(Request $request)
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'E-mail já verificado.']);
        }

        $user->sendEmailVerificationNotification();

        return response()->json(['message' => 'Link de verificação reenviado.']);
    }
}
