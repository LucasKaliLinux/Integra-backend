<?php

namespace App\Http\Controllers\Onboarding;

use App\Enums\SolicitacaoAcessoStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Onboarding\DecidirSolicitacaoRequest;
use App\Http\Requests\Onboarding\SolicitarAcessoPublicoRequest;
use App\Http\Requests\Onboarding\SolicitarAcessoRequest;
use App\Models\Deputado;
use App\Models\SolicitacaoAcesso;
use App\Services\Onboarding\ContaJaVinculadaException;
use App\Services\Onboarding\SolicitacaoAcessoService;
use Illuminate\Http\Request;

class SolicitacaoAcessoController extends Controller
{
    public function __construct(private readonly SolicitacaoAcessoService $service) {}

    /**
     * POST /solicitar-acesso — PÚBLICO (visitante sem conta). A conta só é
     * criada quando o admin do gabinete aprova.
     *
     * Anti-enumeração: resposta IDÊNTICA exista ou não o gabinete.
     * Anti-spam: no máximo 1 pedido PENDENTE por (email, gabinete).
     */
    public function storePublico(SolicitarAcessoPublicoRequest $request)
    {
        $mensagemGenerica = ['message' => 'Se houver um gabinete para este título, sua solicitação foi registrada.'];

        $deputado = Deputado::where('titulo_eleitoral', $request->input('titulo_eleitoral'))
            ->with('gabinete')
            ->first();

        $gabinete = $deputado?->gabinete;

        if (! $gabinete) {
            return response()->json($mensagemGenerica, 202);
        }

        $email = $request->input('email');

        $jaPendente = SolicitacaoAcesso::where('email', $email)
            ->where('gabinete_id', $gabinete->id)
            ->where('status', SolicitacaoAcessoStatus::Pendente->value)
            ->exists();

        if (! $jaPendente) {
            SolicitacaoAcesso::create([
                'user_id' => null,
                'gabinete_id' => $gabinete->id,
                'nome' => $request->input('nome'),
                'email' => $email,
                'mensagem' => $request->input('mensagem'),
            ]);
        }

        return response()->json($mensagemGenerica, 202);
    }

    /**
     * POST /me/solicitar-acesso — usuário autenticado pede acesso ao gabinete
     * de um deputado existente.
     *
     * Anti-enumeração: a resposta é IDÊNTICA exista ou não o gabinete.
     * Anti-spam: no máximo 1 pedido PENDENTE por (usuário, gabinete).
     */
    public function store(SolicitarAcessoRequest $request)
    {
        $user = $request->user();
        $mensagemGenerica = ['message' => 'Se houver um gabinete para este título, sua solicitação foi registrada.'];

        $deputado = Deputado::where('titulo_eleitoral', $request->input('titulo_eleitoral'))
            ->with('gabinete')
            ->first();

        $gabinete = $deputado?->gabinete;

        // Sem gabinete → resposta genérica (não revela ausência).
        if (! $gabinete) {
            return response()->json($mensagemGenerica, 202);
        }

        // Já é membro deste gabinete → resposta genérica (não revela).
        if ($user->deputado_id === $gabinete->deputado_id) {
            return response()->json($mensagemGenerica, 202);
        }

        // Anti-spam: só cria se não houver pedido pendente do mesmo usuário.
        $jaPendente = SolicitacaoAcesso::where('user_id', $user->id)
            ->where('gabinete_id', $gabinete->id)
            ->where('status', SolicitacaoAcessoStatus::Pendente->value)
            ->exists();

        if (! $jaPendente) {
            SolicitacaoAcesso::create([
                'user_id' => $user->id,
                'gabinete_id' => $gabinete->id,
                'mensagem' => $request->input('mensagem'),
            ]);
        }

        return response()->json($mensagemGenerica, 202);
    }

    /**
     * POST /me/solicitar-acesso-pretendido — usuário AUTENTICADO e VERIFICADO que
     * perdeu a corrida de materialização (ou cujo deputado já tinha gabinete)
     * solicita acesso ao gabinete do SEU título pretendido.
     *
     * O título vem SEMPRE de `titulo_eleitoral_pretendido` do próprio usuário
     * logado, NUNCA do body → sem IDOR (impossível mirar gabinete arbitrário).
     * Diferente dos fluxos anti-enumeração, aqui a resposta é CLARA/ACIONÁVEL: o
     * usuário é o reivindicante legítimo e o /verify já lhe sinalizou
     * solicitar_acesso. O middleware `verified` já barra pré-cadastro pendente.
     */
    public function storePretendido(Request $request)
    {
        $user = $request->user();
        $request->validate(['mensagem' => 'nullable|string|max:1000']);

        // Guard (fail-closed) 1: quem já tem gabinete não solicita.
        if ($user->deputado_id !== null) {
            return response()->json([
                'message' => 'Você já possui um gabinete; não é necessário solicitar acesso.',
            ], 422);
        }

        // Guard 2: precisa haver um título pretendido gravado na conta.
        $titulo = $user->titulo_eleitoral_pretendido;
        if ($titulo === null) {
            return response()->json([
                'message' => 'Não há título eleitoral pretendido associado à sua conta.',
            ], 422);
        }

        // Guard 3: o gabinete-alvo precisa existir DE FATO. Estado inesperado
        // (sem gabinete) → erro claro; NUNCA cria deputado/gabinete por aqui.
        $deputado = Deputado::where('titulo_eleitoral', $titulo)->with('gabinete')->first();
        $gabinete = $deputado?->gabinete;

        if (! $gabinete) {
            return response()->json([
                'message' => 'Não há gabinete cadastrado para o seu título eleitoral.',
            ], 422);
        }

        // Idempotência: já existe pedido PENDENTE deste usuário para este gabinete.
        $pendente = SolicitacaoAcesso::where('user_id', $user->id)
            ->where('gabinete_id', $gabinete->id)
            ->where('status', SolicitacaoAcessoStatus::Pendente->value)
            ->exists();

        if ($pendente) {
            return response()->json([
                'message' => 'Você já possui uma solicitação de acesso pendente para este gabinete.',
                'status' => SolicitacaoAcessoStatus::Pendente->value,
            ], 200);
        }

        // Solicitação ACIONÁVEL: grava a identidade do usuário logado. O admin do
        // gabinete (ou super_admin) aprova pelo fluxo decidir() já existente.
        SolicitacaoAcesso::create([
            'user_id' => $user->id,
            'gabinete_id' => $gabinete->id,
            'nome' => $user->name,
            'email' => $user->email,
            'mensagem' => $request->input('mensagem'),
        ]);

        return response()->json([
            'message' => 'Solicitação de acesso enviada ao gabinete.',
            'status' => SolicitacaoAcessoStatus::Pendente->value,
        ], 201);
    }

    /**
     * GET /me/solicitacoes — admin/manager lista pendências do PRÓPRIO gabinete.
     */
    public function pendentes(Request $request)
    {
        $ator = $request->user();

        if (! $ator->hasAnyRole(['admin', 'manager'])) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        $gabinete = $ator->deputado?->gabinete;
        if (! $gabinete) {
            return response()->json(['message' => 'Gabinete não encontrado.'], 404);
        }

        $solicitacoes = SolicitacaoAcesso::where('gabinete_id', $gabinete->id)
            ->where('status', SolicitacaoAcessoStatus::Pendente->value)
            ->with('user:id,name,email')
            ->orderBy('created_at')
            ->get()
            ->map(fn ($s) => [
                'id' => $s->id,
                'solicitante' => [
                    'user_id' => $s->user?->id,
                    'nome' => $s->user?->name ?? $s->nome,
                    'email' => $s->user?->email ?? $s->email,
                    'possui_conta' => $s->user !== null,
                ],
                'mensagem' => $s->mensagem,
                'criado_em' => $s->created_at->format('d/m/Y H:i'),
            ]);

        return response()->json($solicitacoes);
    }

    /**
     * PATCH /me/solicitacoes/{id}/decidir — admin do gabinete decide.
     * IDOR-safe: escopo pelo gabinete do ator ANTES do findOrFail.
     */
    public function decidir(DecidirSolicitacaoRequest $request, int $id)
    {
        $ator = $request->user();

        if (! $ator->hasAnyRole(['admin', 'manager'])) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        $gabinete = $ator->deputado?->gabinete;
        if (! $gabinete) {
            return response()->json(['message' => 'Gabinete não encontrado.'], 404);
        }

        $solicitacao = SolicitacaoAcesso::where('gabinete_id', $gabinete->id)
            ->with(['user', 'gabinete'])
            ->findOrFail($id);

        if ($request->input('decisao') === 'aprovada') {
            try {
                $this->service->aprovar($solicitacao, $ator, $request->input('papel', 'cabinet'));
            } catch (ContaJaVinculadaException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return response()->json(['message' => 'Solicitação aprovada.']);
        }

        $this->service->recusar($solicitacao, $ator);

        return response()->json(['message' => 'Solicitação recusada.']);
    }
}
