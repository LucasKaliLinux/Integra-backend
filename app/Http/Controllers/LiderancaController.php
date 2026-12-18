<?php

namespace App\Http\Controllers;

use App\Helpers\CacheHelper;
use App\Http\Requests\StoreLiderancaRequest;
use App\Http\Requests\UpdateLiderancaRequest;
use App\Http\Resources\LiderancaResource;
use App\Models\CargoLideranca;
use App\Models\Lideranca;
use App\Services\FeedService;
use App\Services\RankingLideranacaService;
use Illuminate\Http\Request;

class LiderancaController extends Controller
{
    public function index(Request $request, RankingLideranacaService $rankingService)
    {
        $query = Lideranca::where('deputado_id', $request->user()->deputado_id)
            ->with([
                'municipio:id_municipio,nome',
                'classificacao:id,nome,slug',
                'funcao:id,nome,slug',
            ])
            ->filter($request->all())
            ->latest();

        if ($request->boolean('all')) {
            return LiderancaResource::collection($query->get());
        }

        $perPage = min($request->input('per_page', 12), 16);
        $paginated = $query->paginate($perPage)->withQueryString();

        $deputado = $request->user()->deputado;

        // Scores recalculados on-demand (cacheados pelo service; o command diário
        // é apenas rede de segurança). Chaveados por lideranca_id.
        $scores = $rankingService->calcularScores($deputado)->keyBy('lideranca_id');

        // Top-5 "trending" a partir da coluna persistida pelo command diário.
        $topIds = Lideranca::where('deputado_id', $deputado->id)
            ->where('pontuacao', '>', 0)
            ->orderByDesc('pontuacao')
            ->limit(5)
            ->pluck('id')
            ->all();

        // Enriquecer APENAS o ramo paginado com engajamento (pontuação + subnotas + trending)
        $paginated->getCollection()->transform(function ($lideranca) use ($scores, $topIds) {
            $score = $scores->get($lideranca->id);

            $lideranca->engajamento = [
                'pontuacao' => $score['pontuacao'] ?? null,
                'nivel_atividade' => $score['nivel_atividade'] ?? null,
                'subnotas' => $score ? [
                    'recencia' => $score['pontos_recencia'],
                    'frequencia' => $score['pontos_frequencia'],
                    'sucesso' => $score['pontos_sucesso'],
                    'acoes' => $score['pontos_acoes'],
                ] : [
                    'recencia' => null,
                    'frequencia' => null,
                    'sucesso' => null,
                    'acoes' => null,
                ],
                'trending' => in_array($lideranca->id, $topIds, true),
            ];

            return $lideranca;
        });

        return LiderancaResource::collection($paginated);
    }

    public function store(StoreLiderancaRequest $request)
    {
        $this->authorize('create', Lideranca::class);

        if (! Lideranca::cargoPertenceAClassificacao(
            $request->funcao_id,
            $request->classificacao_id
        )) {
            return response()->json([
                'error' => 'Função não pertence à classificação informada.',
            ], 422);
        }

        $lideranca = new Lideranca($request->validated());
        $lideranca->deputado_id = $request->user()->deputado_id;
        $lideranca->user_id = $request->user()->id;
        $lideranca->save();

        CacheHelper::invalidarMunicipio($lideranca->id_municipio, $request->user()->id);
        CacheHelper::invalidarMapaEstrategico($lideranca->deputado_id);

        FeedService::registrar('criar', 'lideranca', $lideranca->id, (string) $lideranca->nome, [
            'municipio_nome' => $lideranca->municipio?->nome,
        ]);

        return new LiderancaResource($lideranca);
    }

    public function show(Request $request, string $id)
    {
        $lideranca = Lideranca::where('deputado_id', $request->user()->deputado_id)->with([
            'municipio',
            'classificacao',
            'funcao',
        ])->findOrFail($id);

        $this->authorize('view', $lideranca);

        return new LiderancaResource($lideranca);
    }

    public function update(UpdateLiderancaRequest $request, $id)
    {
        $lideranca = Lideranca::where('deputado_id', $request->user()->deputado_id)
            ->with('funcao')
            ->findOrFail($id);

        $this->authorize('update', $lideranca);

        $isPrefeitoOuVereador = in_array($lideranca->funcao?->slug, ['prefeito', 'vereador']);

        if ($isPrefeitoOuVereador) {
            // ⬇️ ATUALIZADO: Incluído 'instagram'
            $lideranca->update($request->only(['telefone', 'instagram', 'observacao']));
        } else {
            // Bloqueia tentativa de virar prefeito/vereador
            $novoCargo = CargoLideranca::find($request->funcao_id);
            if ($novoCargo && in_array($novoCargo->slug, ['prefeito', 'vereador'])) {
                return response()->json([
                    'error' => 'Não é permitido atribuir cargo de prefeito ou vereador manualmente.',
                ], 422);
            }

            if (! Lideranca::cargoPertenceAClassificacao($request->funcao_id, $request->classificacao_id)) {
                return response()->json([
                    'error' => 'Função não pertence à classificação informada.',
                ], 422);
            }

            $lideranca->update($request->validated());
        }

        CacheHelper::invalidarMunicipio($lideranca->id_municipio, $request->user()->id);
        CacheHelper::invalidarMapaEstrategico($lideranca->deputado_id);

        FeedService::registrar('editar', 'lideranca', $lideranca->id, (string) $lideranca->nome, [
            'municipio_nome' => $lideranca->municipio?->nome,
        ]);

        return new LiderancaResource($lideranca->fresh());
    }

    public function destroy(Request $request, $id)
    {
        $lideranca = Lideranca::where('deputado_id', $request->user()->deputado_id)->findOrFail($id);
        $this->authorize('delete', $lideranca);

        // Snapshot antes de deletar.
        $liderancaId = $lideranca->id;
        $nome = $lideranca->nome;
        $idMunicipio = $lideranca->id_municipio;
        $deputadoId = $lideranca->deputado_id;

        $lideranca->delete();

        CacheHelper::invalidarMunicipio($idMunicipio, $request->user()->id);
        CacheHelper::invalidarMapaEstrategico($deputadoId);

        FeedService::registrar('excluir', 'lideranca', $liderancaId, (string) $nome);

        return response()->json(['message' => 'Deletado com sucesso']);
    }

    /**
     * Autocomplete: lideranças de um município para o campo de participantes
     * do compromisso (agenda).
     *
     * Query: /me/liderancas/por-municipio?id_municipio=X
     */
    public function porMunicipio(Request $request)
    {
        $municipio = $request->query('id_municipio');

        if (! $municipio) {
            return response()->json(['data' => []], 400);
        }

        $liderancas = Lideranca::where('id_municipio', $municipio)
            ->where('deputado_id', $request->user()->deputado_id)
            ->get(['id', 'nome', 'funcao_id', 'classificacao_id']);

        return response()->json(['data' => $liderancas]);
    }
}
