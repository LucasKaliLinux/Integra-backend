<?php

namespace App\Http\Controllers;

use App\Http\Resources\NoticiaResource;
use App\Http\Resources\RadarFontePublicaResource;
use App\Models\Noticia;
use App\Models\NoticiaRelevancia;
use App\Models\RadarFonte;
use Illuminate\Http\Request;

class RadarController extends Controller
{
    /**
     * Feed de notícias para o deputado do usuário autenticado. Mistura, no mesmo
     * feed, DUAS fontes de relevância — sempre escopado por deputado_id (nunca
     * por user), porque notícia é global e a relevância é por gabinete:
     *
     *  (a) CITAÇÕES do próprio deputado (tem relevância no gabinete) — janela de
     *      recência de `recencia_meses` (12 meses);
     *  (b) POLÍTICA REGIONAL da BA (`eh_politica_regional`), compartilhada por
     *      todos os gabinetes — janela PRÓPRIA de `politica_regional_recencia_dias`
     *      (45 dias), mais curta.
     *
     * Ordenação anti-afogamento: cronológico por DIA, mas dentro do mesmo dia as
     * citações ao nome (cita_deputado) sobem acima do regional.
     */
    public function index(Request $request)
    {
        $deputadoId = $request->user()->deputado_id;

        $corteCitacao = $this->cortePorRecencia();
        $corteRegional = $this->cortePorRecenciaRegional();

        $query = Noticia::query()
            ->select('noticias.*')
            // Booleano derivado (1/null) usado só para ordenar: a notícia cita o
            // deputado do usuário? Escopado — nunca vaza relevância de outro.
            ->addSelect(['cita_deputado' => NoticiaRelevancia::query()
                ->selectRaw('1')
                ->whereColumn('noticia_relevancias.noticia_id', 'noticias.id')
                ->where('deputado_id', $deputadoId)
                ->where('status', '!=', 'descartada')
                ->limit(1),
            ])
            ->where(function ($escopo) use ($deputadoId, $corteCitacao, $corteRegional) {
                // (a) Ramo CITAÇÃO: notícia com relevância do deputado, dentro
                // dos 12 meses (notícia sem data é mantida).
                $escopo->where(function ($ramo) use ($deputadoId, $corteCitacao) {
                    $ramo->whereHas('relevancias', function ($q) use ($deputadoId) {
                        $q->where('deputado_id', $deputadoId)
                            ->where('status', '!=', 'descartada');
                    });
                    if ($corteCitacao) {
                        $ramo->where(fn ($sub) => $sub
                            ->whereNull('publicado_em')
                            ->orWhere('publicado_em', '>=', $corteCitacao));
                    }
                });

                // (b) Ramo REGIONAL: política regional da BA, janela de 45 dias.
                $escopo->orWhere(function ($ramo) use ($corteRegional) {
                    $ramo->where('eh_politica_regional', true);
                    if ($corteRegional) {
                        $ramo->where(fn ($sub) => $sub
                            ->whereNull('publicado_em')
                            ->orWhere('publicado_em', '>=', $corteRegional));
                    }
                });
            })
            // relevancias SEMPRE escopada ao deputado do usuário: um artigo
            // regional que cita o deputado B, carregado pelo deputado A, vem com
            // relevancias vazias (Resource devolve relevancia = null p/ A).
            ->with([
                'relevancias' => function ($q) use ($deputadoId) {
                    $q->where('deputado_id', $deputadoId)
                        ->where('status', '!=', 'descartada')
                        ->orderByDesc('score');
                },
            ])
            // Cronológico por dia; dentro do dia, citação acima do regional.
            ->orderByRaw('DATE(publicado_em) DESC')
            ->orderByRaw('cita_deputado DESC')
            ->orderByDesc('publicado_em')
            ->orderByDesc('id');

        $perPage = min((int) $request->input('per_page', 15), 50);

        $paginated = $query->paginate($perPage)->withQueryString();

        return NoticiaResource::collection($paginated);
    }

    /**
     * Catálogo de fontes monitoradas, para o painel de transparência do gabinete
     * ("de onde vêm as notícias"). O catálogo é GLOBAL (gerido no super_admin),
     * então NÃO escopa por deputado — só expõe as fontes ativas e não bloqueadas,
     * num shape enxuto (sem saúde/erros de coleta). Ordenado por nome.
     */
    public function fontes()
    {
        $fontes = RadarFonte::query()
            ->where('ativo', true)
            ->where('bloqueada', false)
            ->orderBy('nome')
            ->get();

        return RadarFontePublicaResource::collection($fontes);
    }

    /**
     * Data de corte da janela de recência das CITAÇÕES (config
     * radar.recencia_meses), ou null quando o corte está desligado (janela <= 0).
     */
    private function cortePorRecencia(): ?\Illuminate\Support\Carbon
    {
        $meses = (int) config('radar.recencia_meses', 12);

        return $meses > 0 ? now()->subMonths($meses) : null;
    }

    /**
     * Data de corte da janela PRÓPRIA da política regional (config
     * radar.politica_regional_recencia_dias), ou null quando desligada (<= 0).
     */
    private function cortePorRecenciaRegional(): ?\Illuminate\Support\Carbon
    {
        $dias = (int) config('radar.politica_regional_recencia_dias', 45);

        return $dias > 0 ? now()->subDays($dias) : null;
    }
}
