<?php

namespace App\Http\Controllers;

use App\Helpers\CacheHelper;
use App\Helpers\StringHelper;
use App\Http\Requests\StoreLiderancaPoliticaRequest;
use App\Http\Resources\EstrategiaLiderancaResource;
use App\Models\ClassificacaoLideranca;
use App\Models\Lideranca;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class EstrategiaLiderancaController extends Controller
{
    private const ANO_ELEICAO = 2024;

    public function index(Request $request, $id)
    {
        $perPage = min($request->input('per_page', 12), 20);
        $page = $request->input('page', 1);

        $cacheKey = "candidatos_municipio_{$id}_page_{$page}_per_{$perPage}";

        $dados = Cache::remember($cacheKey, 3600, function () use ($id, $perPage, $page) {

            $prefeitos = DB::table('votacao as v')
                ->join('candidaturas as c', 'v.titulo_eleitoral_candidato', '=', 'c.titulo_eleitoral')
                ->where('v.id_municipio', $id)
                ->where('v.ano', self::ANO_ELEICAO)
                ->where('v.cargo', 'prefeito')
                ->select([
                    DB::raw('MAX(v.sequencial_candidato) as sequencial_candidato'),
                    'v.cargo',
                    'v.sigla_partido',
                    DB::raw('MAX(v.votos) as votos'),
                    DB::raw('MAX(v.resultado) as resultado'),
                    'v.ano',
                    DB::raw('MAX(c.nome) as nome'),
                    DB::raw('MAX(c.nome_urna) as nome_urna'),
                ])
                ->groupBy('v.titulo_eleitoral_candidato', 'v.cargo', 'v.sigla_partido', 'v.ano')
                ->orderByDesc('votos')
                ->get();

            $vereadores = DB::table('votacao as v')
                ->join('candidaturas as c', 'v.titulo_eleitoral_candidato', '=', 'c.titulo_eleitoral')
                ->where('v.id_municipio', $id)
                ->where('v.ano', self::ANO_ELEICAO)
                ->where('v.cargo', 'vereador')
                ->select([
                    DB::raw('MAX(v.sequencial_candidato) as sequencial_candidato'),
                    'v.cargo',
                    'v.sigla_partido',
                    DB::raw('MAX(v.votos) as votos'),
                    DB::raw('MAX(v.resultado) as resultado'),
                    'v.ano',
                    DB::raw('MAX(c.nome) as nome'),
                    DB::raw('MAX(c.nome_urna) as nome_urna'),
                ])
                ->groupBy('v.titulo_eleitoral_candidato', 'v.cargo', 'v.sigla_partido', 'v.ano')
                ->orderByDesc('votos')
                ->paginate($perPage, ['*'], 'page', $page);

            return [
                'prefeitos' => $prefeitos,
                'vereadores' => $vereadores,
            ];
        });

        // `foto_url` resolvida FORA do cache de dados: reflete imports de foto
        // feitos depois (sem esperar o TTL). Lookup em lote em candidato_fotos.
        $this->anexarFotoUrl($dados);

        return response()->json([
            'prefeito' => EstrategiaLiderancaResource::collection($dados['prefeitos']),
            'vereadores' => [
                'data' => EstrategiaLiderancaResource::collection(collect($dados['vereadores']->items())),
                'current_page' => $dados['vereadores']->currentPage(),
                'last_page' => $dados['vereadores']->lastPage(),
                'per_page' => $dados['vereadores']->perPage(),
                'total' => $dados['vereadores']->total(),
                'from' => $dados['vereadores']->firstItem(),
                'to' => $dados['vereadores']->lastItem(),
            ],
        ]);
    }

    public function selecionados(Request $request, $idMunicipio)
    {
        $user = $request->user();

        $selecionados = DB::table('liderancas_politicas as lp')
            ->join('liderancas as l', 'lp.lideranca_id', '=', 'l.id')
            ->where('l.deputado_id', $user->deputado_id)
            ->where('l.id_municipio', $idMunicipio)
            ->where('lp.ano', self::ANO_ELEICAO)
            ->pluck('lp.sequencial_candidato')
            ->toArray();

        return response()->json(['selecionados' => $selecionados]);
    }

    /**
     * Streaming autorizado da foto GLOBAL de um candidato (store candidato_fotos).
     *
     * Dado PÚBLICO da base eleitoral: NÃO há escopo por deputado — mas o input é
     * validado (sequencial inteiro) e nada além da imagem é exposto (404 se não
     * existir). Mesma mecânica de disco privado do LiderancaController::fotoShow.
     */
    public function foto(Request $request, string $sequencial)
    {
        if (! ctype_digit($sequencial)) {
            abort(404);
        }

        $ano = (int) $request->query('ano', (string) self::ANO_ELEICAO);

        $registro = DB::table('candidato_fotos')
            ->where('ano', $ano)
            ->where('sequencial_candidato', (int) $sequencial)
            ->first();

        if (! $registro) {
            abort(404);
        }

        $disk = Storage::disk('local');

        if (! $disk->exists($registro->foto_path)) {
            abort(404);
        }

        // Confinamento falha-FECHADA: realpath() === false (arquivo/base ausente)
        // é negação explícita, e a comparação usa separador final para evitar que
        // um prefixo de string frouxo (ex.: .../candidatos/fotos-x) passe.
        $realFull = realpath($disk->path($registro->foto_path));
        $realBase = realpath($disk->path('candidatos/fotos'));

        if ($realFull === false || $realBase === false) {
            abort(404);
        }

        $baseComSep = rtrim($realBase, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        if (strpos($realFull, $baseComSep) !== 0) {
            abort(403, 'Acesso negado.');
        }

        $fullPath = $realFull;

        return response()->file($fullPath, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Anexa `foto_url` (URL do endpoint de streaming) a cada candidato da listagem
     * 2024, quando houver foto global no store. Lookup em lote (1 query) — sem N+1.
     *
     * @param  array{prefeitos:\Illuminate\Support\Collection,vereadores:\Illuminate\Pagination\LengthAwarePaginator}  $dados
     */
    private function anexarFotoUrl(array $dados): void
    {
        $vereadores = $dados['vereadores']->items();

        $seqs = collect($dados['prefeitos'])
            ->concat($vereadores)
            ->pluck('sequencial_candidato')
            ->filter()
            ->map(fn ($s) => (int) $s)
            ->unique()
            ->values();

        $comFoto = $seqs->isEmpty()
            ? collect()
            : DB::table('candidato_fotos')
                ->where('ano', self::ANO_ELEICAO)
                ->whereIn('sequencial_candidato', $seqs->all())
                ->pluck('sequencial_candidato')
                ->map(fn ($s) => (int) $s)
                ->flip();

        $atribuir = function ($row) use ($comFoto) {
            $seq = (int) $row->sequencial_candidato;
            $row->foto_url = $comFoto->has($seq)
                ? '/me/estrategia/lideranca/foto/'.$seq.'?ano='.self::ANO_ELEICAO
                : null;
        };

        foreach ($dados['prefeitos'] as $row) {
            $atribuir($row);
        }
        foreach ($vereadores as $row) {
            $atribuir($row);
        }
    }

    public function store(StoreLiderancaPoliticaRequest $request)
    {
        $this->authorize('create', Lideranca::class);

        $user = $request->user();
        $idMunicipio = $request->id_municipio;

        // Sem alinhamento, toda liderança é parceiro: o request traz uma LISTA
        // ÚNICA de candidatos (sequenciais), sem recorte de lado. Converte para
        // string (segurança extra).
        $selecionados = array_map('strval', $request->liderancas ?? []);

        if (empty($selecionados)) {
            return response()->json([
                'error' => 'Selecione pelo menos um candidato.',
            ], 422);
        }

        // Trava atômica por deputado: evita que dois requests simultâneos do mesmo
        // deputado (duplo-clique/retry) passem ambos pela checagem de duplicidade
        // antes do commit e insiram lideranças duplicadas (infla "votos potenciais").
        $lock = Cache::lock("estrategia_lideranca_store_{$user->deputado_id}", 10);

        if (! $lock->get()) {
            return response()->json([
                'error' => 'Já existe um cadastro em andamento. Tente novamente em instantes.',
            ], 429);
        }

        try {
            return $this->processarCadastro($user, $idMunicipio, $selecionados, $request);
        } finally {
            $lock->release();
        }
    }

    private function processarCadastro($user, $idMunicipio, array $selecionados, Request $request)
    {
        DB::beginTransaction();

        try {
            $idsValidos = DB::table('votacao')
                ->where('id_municipio', $idMunicipio)
                ->where('ano', self::ANO_ELEICAO)
                ->whereIn('cargo', ['prefeito', 'vereador'])
                ->whereIn('sequencial_candidato', $selecionados)
                ->distinct()
                ->pluck('sequencial_candidato')
                ->toArray();

            if (count($idsValidos) !== count($selecionados)) {
                $idsInvalidos = array_diff($selecionados, $idsValidos);

                return response()->json([
                    'error' => 'IDs inválidos encontrados.',
                    'ids_invalidos' => array_values($idsInvalidos),
                ], 422);
            }

            $candidatos = DB::table('votacao as v')
                ->join('candidaturas as c', 'v.titulo_eleitoral_candidato', '=', 'c.titulo_eleitoral')
                ->where('v.id_municipio', $idMunicipio)
                ->where('v.ano', self::ANO_ELEICAO)
                ->whereIn('v.cargo', ['prefeito', 'vereador'])
                ->whereIn('v.sequencial_candidato', $selecionados)
                ->select([
                    'v.sequencial_candidato',
                    'v.titulo_eleitoral_candidato',
                    'v.cargo',
                    DB::raw('MAX(v.resultado) as resultado'),
                    DB::raw('MAX(c.nome) as nome'),
                    DB::raw('MAX(c.nome_urna) as nome_urna'),
                    DB::raw('MAX(c.data_nascimento) as data_nascimento'),
                ])
                ->groupBy('v.sequencial_candidato', 'v.titulo_eleitoral_candidato', 'v.cargo') // ⬅️ CRITICAL
                ->get();

            $sequenciais = $candidatos->pluck('sequencial_candidato')->toArray();

            $jaExiste = DB::table('liderancas_politicas as lp')
                ->join('liderancas as l', 'lp.lideranca_id', '=', 'l.id')
                ->where('l.deputado_id', $user->deputado_id)
                ->whereIn('lp.sequencial_candidato', $sequenciais)
                ->where('lp.ano', self::ANO_ELEICAO)
                ->exists();

            if ($jaExiste) {
                DB::rollBack();

                return response()->json([
                    'error' => 'Um ou mais candidatos já estão cadastrados como lideranças políticas.',
                ], 422);
            }

            $classificacaoPolitica = Cache::remember('classificacao_politica', 3600, function () {
                return ClassificacaoLideranca::where('slug', 'politica')->first();
            });

            if (! $classificacaoPolitica) {
                DB::rollBack();

                return response()->json(['error' => 'Classificação "politica" não encontrada.'], 500);
            }

            $cargosMap = Cache::remember("cargos_politica_{$classificacaoPolitica->id}", 3600, function () use ($classificacaoPolitica) {
                return $classificacaoPolitica->cargos()
                    ->whereIn('slug', ['prefeito', 'vereador'])
                    ->pluck('id', 'slug')
                    ->toArray();
            });

            if (empty($cargosMap['prefeito']) || empty($cargosMap['vereador'])) {
                DB::rollBack();

                return response()->json(['error' => 'Cargos "prefeito" ou "vereador" não encontrados.'], 500);
            }

            $liderancasParaInserir = [];

            foreach ($candidatos as $candidato) {
                $funcaoId = $cargosMap[$candidato->cargo] ?? null;

                if (! $funcaoId) {
                    continue;
                }

                $resultadoMapeado = str_starts_with($candidato->resultado, 'eleito') ? 'eleito' : 'nao_eleito';

                $liderancasParaInserir[] = [
                    'deputado_id' => $user->deputado_id,
                    'user_id' => $user->id,
                    'id_municipio' => $idMunicipio,
                    'classificacao_id' => $classificacaoPolitica->id,
                    'funcao_id' => $funcaoId,
                    'nome' => StringHelper::formatarNome($candidato->nome_urna),
                    'telefone' => null,
                    'data_nascimento' => $candidato->data_nascimento,
                    'observacao' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                    '_sequencial_candidato' => $candidato->sequencial_candidato,
                    '_titulo_eleitoral' => $candidato->titulo_eleitoral_candidato,
                    '_resultado' => $resultadoMapeado,
                ];
            }

            foreach ($liderancasParaInserir as $lideranca) {
                $sequencialCandidato = $lideranca['_sequencial_candidato'];
                $tituloEleitoral = $lideranca['_titulo_eleitoral'];
                $resultado = $lideranca['_resultado'];

                unset(
                    $lideranca['_sequencial_candidato'],
                    $lideranca['_titulo_eleitoral'],
                    $lideranca['_resultado']
                );

                $liderancaId = DB::table('liderancas')->insertGetId($lideranca);

                DB::table('liderancas_politicas')->insert([
                    'lideranca_id' => $liderancaId,
                    'sequencial_candidato' => $sequencialCandidato,
                    'ano' => self::ANO_ELEICAO,
                    'titulo_eleitoral' => $tituloEleitoral,
                    'resultado' => $resultado,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::commit();

            CacheHelper::invalidarMunicipio($idMunicipio, $request->user()->id);
            CacheHelper::invalidarMapaEstrategico($user->deputado_id);

            return response()->json([
                'message' => 'Lideranças políticas cadastradas com sucesso.',
                'total_cadastrados' => count($liderancasParaInserir),
            ], 201);

        } catch (QueryException $e) {
            DB::rollBack();

            // Toda violação de integridade é logada (inclusive duplicidade), para não
            // mascarar erros reais (FK órfã, NOT NULL, etc.) num 422 enganoso.
            Log::error('Erro ao cadastrar lideranças políticas (QueryException)', [
                'deputado_id' => $user->deputado_id,
                'id_municipio' => $idMunicipio,
                'exception' => $e->getMessage(),
            ]);

            // Duplicidade real = código de erro do MySQL 1062 (Duplicate entry),
            // não o SQLSTATE genérico 23000 que cobre qualquer violação de integridade.
            $violacaoDuplicidade = (isset($e->errorInfo[1]) && $e->errorInfo[1] === 1062)
                || str_contains($e->getMessage(), 'Duplicate entry');

            if ($violacaoDuplicidade) {
                return response()->json([
                    'error' => 'Um ou mais candidatos já estão cadastrados como lideranças políticas.',
                ], 422);
            }

            return response()->json([
                'error' => 'Erro ao cadastrar lideranças políticas. Tente novamente.',
            ], 500);
        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Erro ao cadastrar lideranças políticas', [
                'deputado_id' => $user->deputado_id,
                'id_municipio' => $idMunicipio,
                'exception' => $e->getMessage(),
            ]);

            return response()->json([
                'error' => 'Erro ao cadastrar lideranças políticas. Tente novamente.',
            ], 500);
        }
    }
}
