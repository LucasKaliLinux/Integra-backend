<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Enums\RevisaoInterna;
use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\RevisaoGabineteRequest;
use App\Http\Resources\GabineteResource;
use App\Models\ClaimAuditoria;
use App\Models\Gabinete;
use App\Notifications\TrialAprovado;
use App\Notifications\TrialReprovado;
use App\Services\Gabinete\GabineteStateMachine;
use App\Services\Gabinete\TransicaoInvalidaException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class GabineteController extends Controller
{
    public function __construct(private readonly GabineteStateMachine $stateMachine) {}

    /**
     * GET /super-admin/gabinetes/trial-pendentes — fila de aprovação de trial.
     */
    public function filaTrial()
    {
        $gabinetes = Gabinete::where('status', GabineteStatus::PendenteAprovacaoTrial->value)
            ->with('deputado:id,nome,partido,cargo,titulo_eleitoral')
            ->orderBy('created_at')
            ->get()
            ->map(fn ($g) => [
                'id' => $g->id,
                'deputado' => [
                    'id' => $g->deputado->id,
                    'nome' => $g->deputado->nome,
                    'partido' => $g->deputado->partido,
                    'cargo' => $g->deputado->cargo,
                    'titulo_eleitoral' => $g->deputado->titulo_eleitoral,
                ],
                'solicitado_em' => $g->created_at->format('d/m/Y H:i'),
                // Reforço anti-erro-humano: sinaliza se o gabinete JÁ consumiu um
                // trial antes (com a trava no pedido, a fila não deveria receber
                // repetidos, mas o super_admin vê e confirma).
                'ja_teve_trial' => $g->trial_concedido_em !== null,
                'trial_concedido_em' => $g->trial_concedido_em?->format('d/m/Y H:i'),
            ]);

        return response()->json($gabinetes);
    }

    /**
     * GET /super-admin/gabinetes/revisao-pendentes — fila da revisão interna
     * (antifraude) do PRO. Paginada e ordenada como as demais listas.
     */
    public function revisaoPendentes()
    {
        $gabinetes = Gabinete::where('revisao_interna', RevisaoInterna::Pendente->value)
            ->with('deputado:id,nome,partido,cargo,titulo_eleitoral')
            ->orderBy('created_at')
            ->paginate(20);

        return GabineteResource::collection($gabinetes);
    }

    public function aprovarTrial(Request $request, int $id)
    {
        $gabinete = Gabinete::findOrFail($id);
        $antes = $gabinete->status;

        try {
            $this->stateMachine->aprovarTrial(
                $gabinete,
                $request->user()->id,
                (int) config('onboarding.trial_dias'),
            );
        } catch (TransicaoInvalidaException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Guarda de idempotência: só notifica na transição REAL para Trial
        // (pós-commit, já que transicionar() comita internamente). aprovarTrial
        // já é blindado por exceção contra reconcessão, mas a guarda mantém o
        // mesmo contrato de reprovarTrial e evita e-mail em NO-OP de mesmo status.
        if ($antes !== GabineteStatus::Trial && $gabinete->status === GabineteStatus::Trial) {
            $this->notificarAdmins($gabinete, new TrialAprovado($gabinete));
        }

        return response()->json([
            'message' => 'Trial aprovado.',
            'gabinete' => new GabineteResource($gabinete->refresh()),
        ]);
    }

    public function reprovarTrial(Request $request, int $id)
    {
        $gabinete = Gabinete::findOrFail($id);
        $antes = $gabinete->status;

        try {
            $this->stateMachine->reprovarTrial($gabinete, $request->user()->id);
        } catch (TransicaoInvalidaException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Guarda de idempotência OBRIGATÓRIA: reprovarTrial chamado 2x cai no
        // early-return NO-OP da state machine (mesmo status, sem exceção). Sem
        // esta guarda, o 2º clique reenviaria o e-mail. Só notifica na transição
        // REAL de um status anterior para ReprovadoTrial (pós-commit).
        if ($antes !== GabineteStatus::ReprovadoTrial && $gabinete->status === GabineteStatus::ReprovadoTrial) {
            $this->notificarAdmins($gabinete, new TrialReprovado);
        }

        return response()->json([
            'message' => 'Trial reprovado.',
            'gabinete' => new GabineteResource($gabinete->refresh()),
        ]);
    }

    /**
     * Notifica os administradores (papel `admin`) do gabinete. Destinatário é o
     * admin — nunca o Deputado (não é notifiable) nem broadcast à equipe toda.
     * Itera para cobrir o caso de 2 admins (normalmente 1).
     */
    private function notificarAdmins(Gabinete $gabinete, $notification): void
    {
        $admins = $gabinete->usuarios()->role('admin')->get();

        if ($admins->isNotEmpty()) {
            Notification::send($admins, $notification);
        }
    }

    /**
     * PATCH /super-admin/gabinetes/{id}/revisao — decisão da revisão interna
     * (antifraude) do PRO. Ortogonal ao status: aprovar/reprovar NÃO altera o
     * acesso, EXCETO reprovação por fraude, que suspende + cancela no Asaas +
     * revoga tokens.
     */
    public function revisao(RevisaoGabineteRequest $request, int $id)
    {
        $gabinete = Gabinete::with('deputado')->findOrFail($id);

        if ($gabinete->revisao_interna === RevisaoInterna::NaoAplicavel) {
            return response()->json([
                'message' => 'Este gabinete não está sujeito a revisão interna.',
            ], 422);
        }

        $decisao = $request->input('decisao');
        $fraude = $request->boolean('fraude');
        $revisor = $request->user();

        DB::transaction(function () use ($gabinete, $decisao, $fraude, $revisor, $request) {
            if ($decisao === 'aprovada') {
                $gabinete->revisao_interna = RevisaoInterna::Aprovada;
                $gabinete->save();
            } else {
                $gabinete->revisao_interna = RevisaoInterna::Reprovada;
                $gabinete->save();

                if ($fraude && $gabinete->status === GabineteStatus::Ativo) {
                    // Suspende por fraude: overlay `suspensao` (ortogonal ao
                    // status) + cancelamento no Asaas + revogação de tokens,
                    // tudo atômico dentro de GabineteStateMachine::suspender().
                    $this->stateMachine->suspender($gabinete, 'fraude');
                }
            }

            // Auditoria APPEND-ONLY da decisão da revisão.
            ClaimAuditoria::create([
                'user_id' => $revisor->id,
                'gabinete_id' => $gabinete->id,
                'titulo_reivindicado' => $gabinete->deputado?->titulo_eleitoral,
                'plano' => $gabinete->plano instanceof GabinetePlano ? $gabinete->plano->value : (string) $gabinete->plano,
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'gateway_transaction_id' => $gabinete->gateway_subscription_id,
                'sinais' => $fraude ? ['fraude' => true] : null,
                'decisao' => $decisao.($fraude ? '_fraude' : ''),
                'revisor_id' => $revisor->id,
                'decidido_em' => now(),
            ]);
        });

        return response()->json([
            'message' => 'Revisão registrada.',
            'gabinete' => new GabineteResource($gabinete->refresh()),
        ]);
    }
}
