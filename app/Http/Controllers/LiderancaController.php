<?php

namespace App\Http\Controllers;

use App\Helpers\CacheHelper;
use App\Http\Requests\StoreLiderancaRequest;
use App\Http\Requests\UpdateLiderancaRequest;
use App\Http\Resources\LiderancaResource;
use App\Models\CargoLideranca;
use App\Models\Lideranca;
use App\Services\EleicaoLiderancaService;
use App\Services\FeedService;
use App\Services\ImagemService;
use App\Services\RankingLideranacaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class LiderancaController extends Controller
{
    public function index(Request $request, RankingLideranacaService $rankingService, EleicaoLiderancaService $eleicaoService)
    {
        $query = Lideranca::where('deputado_id', $request->user()->deputado_id)
            ->with([
                'municipio:id_municipio,nome',
                'classificacao:id,nome,slug',
                'funcao:id,nome,slug',
                // Vínculo eleitoral (para o bloco `eleicao` da listagem/ficha).
                'politica',
            ])
            ->filter($request->all());

        if ($request->boolean('all')) {
            $todas = $query->latest()->get();
            $this->anexarFotoCandidato($todas);

            return LiderancaResource::collection($todas);
        }

        $deputado = $request->user()->deputado;

        // Conjunto de destaque ("foguinho") a partir das COLUNAS PERSISTIDAS
        // (mesma fonte da ordenação). Map [lideranca_id => nivel_atividade 1|2|3].
        $destaques = $rankingService->destaquesDoGabinete($deputado);
        $destaqueIds = array_keys($destaques);

        // Ordenação em duas chaves: flutua SÓ os fogos ao topo por pontuacao desc,
        // preservando `latest()` para o restante. Com conjunto vazio, cai no
        // `latest()` puro (ordem idêntica à de hoje) — `IN ()` quebraria o SQL.
        if (! empty($destaqueIds)) {
            $placeholders = implode(',', array_fill(0, count($destaqueIds), '?'));
            $query->orderByRaw(
                "CASE WHEN id IN ($placeholders) THEN pontuacao ELSE -1 END DESC",
                $destaqueIds
            );
        }

        $query->latest();

        $perPage = min($request->input('per_page', 12), 16);
        $paginated = $query->paginate($perPage)->withQueryString();

        // Scores recalculados on-demand (cacheados pelo service; o command diário
        // é apenas rede de segurança). Alimentam o badge (pontuação + subnotas).
        $scores = $rankingService->calcularScores($deputado)->keyBy('lideranca_id');

        // Enriquecer APENAS o ramo paginado com engajamento (pontuação + subnotas + destaque)
        $paginated->getCollection()->transform(function ($lideranca) use ($scores, $destaques) {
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
                'destaque' => $destaques[$lideranca->id] ?? 0,
            ];

            return $lideranca;
        });

        // Bloco eleitoral em lote (2 queries no total; sem N+1).
        $eleicaoService->anexar($paginated->getCollection());

        // Disponibilidade da foto global do candidato (herança por referência),
        // pré-carregada em lote para o fallback de `foto_url` do Resource.
        $this->anexarFotoCandidato($paginated->getCollection());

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
        CacheHelper::invalidarMapaLiderancas($lideranca->deputado_id);

        FeedService::registrar('criar', 'lideranca', $lideranca->id, (string) $lideranca->nome, [
            'municipio_nome' => $lideranca->municipio?->nome,
        ]);

        return new LiderancaResource($lideranca);
    }

    public function show(Request $request, string $id, EleicaoLiderancaService $eleicaoService)
    {
        $lideranca = Lideranca::where('deputado_id', $request->user()->deputado_id)->with([
            'municipio',
            'classificacao',
            'funcao',
            // Vínculo eleitoral (bloco `eleicao` da ficha).
            'politica',
            // Ações solicitadas pela liderança (ficha lateral) — só o necessário.
            'acoes' => fn ($q) => $q->with(['status', 'municipio'])->orderByDesc('ano'),
        ])->findOrFail($id);

        $this->authorize('view', $lideranca);

        $eleicaoService->anexar(collect([$lideranca]));
        $this->anexarFotoCandidato(collect([$lideranca]));

        return new LiderancaResource($lideranca);
    }

    public function update(UpdateLiderancaRequest $request, $id)
    {
        $lideranca = Lideranca::where('deputado_id', $request->user()->deputado_id)
            ->with(['funcao', 'classificacao'])
            ->findOrFail($id);

        $this->authorize('update', $lideranca);

        // Conceito canônico de "política": classificacao.slug === 'politica'.
        // `classificacao` é eager-loaded acima para o predicado não disparar query extra.
        if ($lideranca->isPolitica()) {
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
        CacheHelper::invalidarMapaLiderancas($lideranca->deputado_id);

        FeedService::registrar('editar', 'lideranca', $lideranca->id, (string) $lideranca->nome, [
            'municipio_nome' => $lideranca->municipio?->nome,
        ]);

        $fresh = $lideranca->fresh();
        $fresh->load(['politica', 'classificacao']);
        app(EleicaoLiderancaService::class)->anexar(collect([$fresh]));
        $this->anexarFotoCandidato(collect([$fresh]));

        return new LiderancaResource($fresh);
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
        CacheHelper::invalidarMapaLiderancas($deputadoId);

        FeedService::registrar('excluir', 'lideranca', $liderancaId, (string) $nome);

        return response()->json(['message' => 'Deletado com sucesso']);
    }

    /**
     * Upload manual da foto da liderança.
     *
     * Vale para QUALQUER liderança (inclusive políticas): a foto é tratada FORA
     * do fluxo de `update()`, então não esbarra no bloqueio de edição dos dados
     * sincronizados do TSE. Grava em disco PRIVADO ('local') e substitui a anterior.
     */
    public function uploadFoto(Request $request, string $id, ImagemService $imagens)
    {
        $this->validateFoto($request);

        $lideranca = Lideranca::where('deputado_id', $request->user()->deputado_id)->findOrFail($id);
        $this->authorize('update', $lideranca);

        $binario = $imagens->processarArquivo($request->file('foto'));
        $novoPath = 'liderancas/fotos/'.Str::uuid()->toString().'.jpg';

        DB::beginTransaction();

        try {
            Storage::disk('local')->put($novoPath, $binario);

            $antigoPath = $lideranca->foto_path;
            $lideranca->foto_path = $novoPath;
            $lideranca->save();

            DB::commit();

            // Remove a anterior só depois do commit (não perder a nova em caso de rollback).
            $this->removerFoto($antigoPath);

            return (new LiderancaResource($lideranca))
                ->additional(['message' => 'Foto enviada com sucesso.']);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->removerFoto($novoPath);

            return response()->json(['message' => 'Erro ao enviar a foto.'], 500);
        }
    }

    /**
     * Remove a foto da liderança (volta ao avatar padrão no frontend).
     */
    public function deleteFoto(Request $request, string $id)
    {
        $lideranca = Lideranca::where('deputado_id', $request->user()->deputado_id)->findOrFail($id);
        $this->authorize('update', $lideranca);

        if (! $lideranca->foto_path) {
            return response()->json(['message' => 'Nenhuma foto cadastrada.'], 404);
        }

        $antigoPath = $lideranca->foto_path;
        $lideranca->foto_path = null;
        $lideranca->save();

        $this->removerFoto($antigoPath);

        return response()->json(['message' => 'Foto removida com sucesso.']);
    }

    /**
     * Streaming autorizado da foto (disco privado). Escopado por deputado_id e
     * pela Policy `view`; valida path traversal antes de servir.
     */
    public function fotoShow(Request $request, string $id)
    {
        $lideranca = Lideranca::where('deputado_id', $request->user()->deputado_id)->findOrFail($id);
        $this->authorize('view', $lideranca);

        if (! $lideranca->foto_path) {
            return response()->json(['message' => 'Nenhuma foto cadastrada.'], 404);
        }

        $disk = Storage::disk('local');

        if (! $disk->exists($lideranca->foto_path)) {
            // Registro aponta para arquivo inexistente: limpa e responde 404.
            $lideranca->foto_path = null;
            $lideranca->save();

            return response()->json(['message' => 'Arquivo não encontrado.'], 404);
        }

        $fullPath = $disk->path($lideranca->foto_path);
        $basePath = $disk->path('liderancas/fotos');

        if (strpos(realpath($fullPath), realpath($basePath)) !== 0) {
            abort(403, 'Acesso negado.');
        }

        return response()->file($fullPath, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Validação dupla do upload: regra `mimes` (extensão/declarado) + checagem do
     * MIME REAL via finfo (espelha AcaoController::validateInstrumento).
     */
    private function validateFoto(Request $request): void
    {
        $request->validate([
            'foto' => [
                'required',
                'file',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
                function ($attribute, $value, $fail) {
                    $permitidos = ['image/jpeg', 'image/png', 'image/webp'];

                    if (! in_array($value->getMimeType(), $permitidos)) {
                        $fail('O tipo de arquivo não é permitido.');
                    }

                    $finfo = finfo_open(FILEINFO_MIME_TYPE);
                    $realMime = finfo_file($finfo, $value->getRealPath());
                    finfo_close($finfo);

                    if (! in_array($realMime, $permitidos)) {
                        $fail('O arquivo possui conteúdo inválido.');
                    }
                },
            ],
        ], [
            'foto.required' => 'Você precisa enviar uma imagem.',
            'foto.file' => 'O arquivo enviado é inválido.',
            'foto.mimes' => 'A imagem deve ser JPG, PNG ou WEBP.',
            'foto.max' => 'A imagem deve ter no máximo 5MB.',
        ]);
    }

    private function removerFoto(?string $path): void
    {
        if ($path && Storage::disk('local')->exists($path)) {
            Storage::disk('local')->delete($path);
        }
    }

    /**
     * Pré-carrega, em UMA query, quais lideranças políticas têm foto global do
     * candidato no store `candidato_fotos` (herança por referência) e marca o
     * flag transitório `candidato_tem_foto` em cada model — consumido pelo
     * fallback de `foto_url` do LiderancaResource (sem N+1).
     *
     * @param  iterable<\App\Models\Lideranca>  $liderancas
     */
    private function anexarFotoCandidato(iterable $liderancas): void
    {
        $colecao = collect($liderancas);

        // Só lideranças políticas com vínculo eleitoral carregado têm candidato.
        $politicas = $colecao->filter(
            fn ($l) => $l->isPolitica() && $l->relationLoaded('politica') && $l->politica
        );

        $disponiveis = collect();

        if ($politicas->isNotEmpty()) {
            $seqs = $politicas
                ->map(fn ($l) => (int) $l->politica->sequencial_candidato)
                ->unique()
                ->values()
                ->all();

            // Chave "ano:sequencial" para distinguir fotos de anos diferentes.
            $disponiveis = DB::table('candidato_fotos')
                ->whereIn('sequencial_candidato', $seqs)
                ->get(['ano', 'sequencial_candidato'])
                ->map(fn ($r) => ((int) $r->ano).':'.((int) $r->sequencial_candidato))
                ->flip();
        }

        foreach ($colecao as $l) {
            $tem = false;

            if ($l->isPolitica() && $l->relationLoaded('politica') && $l->politica) {
                $chave = ((int) $l->politica->ano).':'.((int) $l->politica->sequencial_candidato);
                $tem = $disponiveis->has($chave);
            }

            $l->candidato_tem_foto = $tem;
        }
    }

    /**
     * Agregação por município para o MAPA DE CALOR de lideranças do painel.
     *
     * Lê as colunas PERSISTIDAS (`pontuacao`, `nivel_atividade`) da tabela
     * `liderancas` — recalculadas diariamente por `liderancas:atualizar-pontuacao`.
     * NÃO chama o RankingLideranacaService em request: é só um groupBy barato.
     *
     * Escopado SEMPRE pelo deputado do usuário autenticado (ownership). Retorna
     * apenas municípios com ≥1 liderança. Cacheado por deputado (~10 min), como
     * EstrategiaController@mapa — a resposta é a mesma para todo o gabinete.
     *
     * `destaques` usa o MESMO Gate A do foguinho da listagem
     * (RankingLideranacaService::destaquesDoGabinete): pontuacao >= 7 E
     * nivel_atividade >= 1.
     */
    public function mapa(Request $request)
    {
        $user = $request->user();

        $municipios = Cache::remember(
            "mapa_liderancas_{$user->deputado_id}",
            600,
            fn () => DB::table('liderancas as l')
                ->join('municipios as m', 'm.id_municipio', '=', 'l.id_municipio')
                ->where('l.deputado_id', $user->deputado_id)
                ->groupBy('l.id_municipio', 'm.nome')
                ->orderBy('m.nome')
                ->select([
                    'l.id_municipio',
                    'm.nome',
                    DB::raw('COUNT(*) as total'),
                    DB::raw('ROUND(AVG(l.pontuacao), 1) as pontuacao_media'),
                    DB::raw('SUM(CASE WHEN l.pontuacao >= 7 AND l.nivel_atividade >= 1 THEN 1 ELSE 0 END) as destaques'),
                ])
                ->get()
                ->map(fn ($row) => [
                    'id_municipio' => (int) $row->id_municipio,
                    'nome' => $row->nome,
                    'total' => (int) $row->total,
                    'pontuacao_media' => (float) ($row->pontuacao_media ?? 0),
                    'destaques' => (int) $row->destaques,
                ])
                ->values()
        );

        return response()->json(['data' => $municipios]);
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
