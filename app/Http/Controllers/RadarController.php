<?php

namespace App\Http\Controllers;

use App\Http\Resources\NoticiaResource;
use App\Models\Noticia;
use Illuminate\Http\Request;

class RadarController extends Controller
{
    /**
     * Feed de notícias relevantes para o deputado do usuário autenticado.
     * Escopo SEMPRE por deputado_id (nunca por user) — notícia é global, a
     * relevância é por gabinete.
     */
    public function index(Request $request)
    {
        $deputadoId = $request->user()->deputado_id;

        $query = Noticia::query()
            ->whereHas('relevancias', function ($q) use ($deputadoId) {
                $q->where('deputado_id', $deputadoId)
                    ->where('status', '!=', 'descartada');
            })
            // Guard de recência: além do corte no ingest, defende contra linhas
            // antigas pré-existentes. Notícia sem data é mantida (consistente
            // com a ingestão). Janela <= 0 desliga o corte.
            ->when($this->cortePorRecencia(), function ($q, $corte) {
                $q->where(function ($sub) use ($corte) {
                    $sub->whereNull('publicado_em')
                        ->orWhere('publicado_em', '>=', $corte);
                });
            })
            ->with([
                'relevancias' => function ($q) use ($deputadoId) {
                    $q->where('deputado_id', $deputadoId)
                        ->where('status', '!=', 'descartada')
                        ->orderByDesc('score');
                },
            ])
            ->orderByDesc('publicado_em')
            ->orderByDesc('id');

        $perPage = min((int) $request->input('per_page', 15), 50);

        $paginated = $query->paginate($perPage)->withQueryString();

        return NoticiaResource::collection($paginated);
    }

    /**
     * Data de corte da janela de recência (config radar.recencia_meses), ou
     * null quando o corte está desligado (janela <= 0).
     */
    private function cortePorRecencia(): ?\Illuminate\Support\Carbon
    {
        $meses = (int) config('radar.recencia_meses', 12);

        return $meses > 0 ? now()->subMonths($meses) : null;
    }
}
