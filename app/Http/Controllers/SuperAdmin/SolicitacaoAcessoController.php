<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Enums\SolicitacaoAcessoStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Onboarding\DecidirSolicitacaoRequest;
use App\Models\SolicitacaoAcesso;
use App\Services\Onboarding\SolicitacaoAcessoService;

/**
 * Fallback do super_admin para decidir solicitações de acesso (quando o admin
 * do gabinete não responde). Não é escopado por gabinete — o super_admin decide
 * qualquer uma.
 */
class SolicitacaoAcessoController extends Controller
{
    public function __construct(private readonly SolicitacaoAcessoService $service) {}

    public function index()
    {
        $solicitacoes = SolicitacaoAcesso::where('status', SolicitacaoAcessoStatus::Pendente->value)
            ->with(['user:id,name,email', 'gabinete.deputado:id,nome'])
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
                'gabinete' => [
                    'id' => $s->gabinete->id,
                    'deputado' => $s->gabinete->deputado?->nome,
                ],
                'mensagem' => $s->mensagem,
                'criado_em' => $s->created_at->format('d/m/Y H:i'),
            ]);

        return response()->json($solicitacoes);
    }

    public function decidir(DecidirSolicitacaoRequest $request, int $id)
    {
        $solicitacao = SolicitacaoAcesso::with(['user', 'gabinete'])->findOrFail($id);

        if ($request->input('decisao') === 'aprovada') {
            $this->service->aprovar($solicitacao, $request->user(), $request->input('papel', 'cabinet'));

            return response()->json(['message' => 'Solicitação aprovada.']);
        }

        $this->service->recusar($solicitacao, $request->user());

        return response()->json(['message' => 'Solicitação recusada.']);
    }
}
