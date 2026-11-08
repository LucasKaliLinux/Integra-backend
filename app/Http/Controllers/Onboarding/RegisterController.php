<?php

namespace App\Http\Controllers\Onboarding;

use App\Http\Controllers\Controller;
use App\Http\Requests\Onboarding\RegisterRequest;
use App\Services\Onboarding\OnboardingService;
use App\Services\Onboarding\TituloInvalidoException;

class RegisterController extends Controller
{
    public function __construct(private readonly OnboardingService $onboarding) {}

    public function store(RegisterRequest $request)
    {
        $dados = $request->only(['name', 'email', 'password', 'titulo_eleitoral']);

        try {
            // O serviço cria APENAS o pré-cadastro (User pendente) e dispara o link
            // de verificação. Deputado + Gabinete só nascem na verificação do e-mail.
            $this->onboarding->registrar(
                $dados,
                $request->ip(),
                $request->userAgent(),
            );
        } catch (TituloInvalidoException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Resposta GENÉRICA e uniforme (anti-enumeração): idêntica para e-mail
        // novo, pré-cadastro reenviado ou conta já existente. Não expõe dados do
        // usuário e não materializa gabinete (`gabinete` é sempre null aqui).
        return response()->json([
            'message' => 'Cadastro recebido. Se este e-mail ainda não estiver cadastrado, '
                .'você receberá um link para confirmar e continuar.',
            'gabinete' => null,
        ], 201);
    }
}
