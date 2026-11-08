<?php

namespace App\Http\Middleware;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Models\Gabinete;
use App\Services\Gabinete\GabineteStateMachine;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Garante que o gabinete do usuário está em um estado que permite uso do
 * produto. Roda DEPOIS de `active` e `client`.
 *
 * FALHA FECHADO: gabinete ausente, status nulo/desconhecido ou suspenso
 * bloqueiam. Plano `cortesia` é imune a billing e sempre passa (desde que
 * ativo). Delega o predicado a GabineteStateMachine::acessoLiberado() — ÚNICO
 * ponto de verdade de acesso operacional, nunca reimplementado aqui.
 */
class EnsurePlanoAtivo
{
    public function __construct(private readonly GabineteStateMachine $stateMachine) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // super_admin não passa por aqui (não tem gabinete); deixa seguir para
        // que o middleware `client` cuide da separação de papéis.
        if ($user->hasRole('super_admin')) {
            return $next($request);
        }

        $gabinete = $user->deputado?->gabinete;

        if (! $gabinete) {
            return response()->json([
                'message' => 'Gabinete não encontrado. Complete o cadastro para acessar.',
                'motivo' => 'sem_gabinete',
            ], 403);
        }

        // Trial EXPIRADO em tempo real: bloqueia IMEDIATAMENTE (sem esperar o
        // command/cron materializar o status). Materializa preguiçosamente para
        // trial_expirado — best-effort, o bloqueio vale de qualquer forma.
        if ($gabinete->trialExpirado()) {
            $this->expirarTrialPreguicoso($gabinete);
        }

        if (! $this->stateMachine->acessoLiberado($gabinete)) {
            return response()->json([
                'message' => 'Seu acesso ao Integra está indisponível no plano atual.',
                'motivo' => 'plano_inativo',
                'status' => $gabinete->status?->value,
                'plano' => $gabinete->plano instanceof GabinetePlano ? $gabinete->plano->value : null,
            ], 403);
        }

        return $next($request);
    }

    /**
     * Transição preguiçosa trial → trial_expirado, protegida pelo compare-and-set
     * atômico da máquina de estados. Qualquer falha (concorrência, transição já
     * feita) é ignorada: o acesso já foi negado, isto só materializa o registro.
     */
    private function expirarTrialPreguicoso(Gabinete $gabinete): void
    {
        try {
            $this->stateMachine->transicionar($gabinete, GabineteStatus::TrialExpirado);
        } catch (\Throwable) {
            // Best-effort: o command `trials:expirar` materializa depois se falhar.
        }
    }
}
