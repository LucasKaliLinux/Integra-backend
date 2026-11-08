<?php

namespace App\Http\Controllers;

use App\Exceptions\InsightGenerationException;
use App\Http\Requests\GerarInsightRequest;
use App\Http\Resources\InsightResource;
use App\Models\Acao;
use App\Models\Insight;
use App\Models\Lideranca;
use App\Models\Municipio;
use App\Services\InsightService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class InsightMunicipioController extends Controller
{
    public function __construct(private readonly InsightService $service) {}

    /**
     * GET — serve o ÚLTIMO insight de (município, deputado). NUNCA chama a
     * OpenAI e NÃO exige match de hash (o retrieval não depende da observação
     * nem da ordenação das queries).
     *
     * Estados: gerado (+ dados_desatualizados) | nao_gerado | dados_insuficientes.
     */
    public function show(Request $request, $id)
    {
        $user = $request->user();
        $this->authorize('view', Insight::class);

        $municipio = $this->resolverMunicipio($id, $user);
        if (! $municipio) {
            return response()->json(['message' => 'Município não encontrado.'], 404);
        }

        $insight = $this->service->ultimo($municipio, $user);

        // Existindo insight, serve sem depender de hash/observação.
        if ($insight) {
            $resource = new InsightResource($insight);
            $resource->dadosDesatualizados = $this->dadosDesatualizados($municipio, $user, $insight);

            return $resource;
        }

        // Sem insight: só aqui reconstrói o dossiê, para distinguir
        // "ainda não gerado" de "dados insuficientes".
        $preparado = $this->service->preparar($municipio, $user);

        if ($preparado['status'] === 'dados_insuficientes') {
            return response()->json([
                'status' => 'dados_insuficientes',
                'motivo' => $preparado['motivo'],
                'faltantes' => $preparado['faltantes'],
            ]);
        }

        return response()->json(['status' => 'nao_gerado']);
    }

    /**
     * POST — gera/regenera o insight (síncrono; usuário espera na tela).
     *
     * Cache-hit por hash (dossiê + observação idênticos e válidos) evita pagar
     * a OpenAI de novo. Cache::lock serializa gerações concorrentes do mesmo
     * gabinete (dois logins não geram — e cobram — dois insights).
     */
    public function store(GerarInsightRequest $request, $id)
    {
        $user = $request->user();
        $this->authorize('generate', Insight::class);

        $municipio = $this->resolverMunicipio($id, $user);
        if (! $municipio) {
            return response()->json(['message' => 'Município não encontrado.'], 404);
        }

        $preparado = $this->service->preparar($municipio, $user, $request->input('observacao'));

        if ($preparado['status'] === 'dados_insuficientes') {
            return response()->json([
                'status' => 'dados_insuficientes',
                'motivo' => $preparado['motivo'],
                'faltantes' => $preparado['faltantes'],
            ]);
        }

        // Fast-path: cache-hit fora do lock (sem custo de API).
        if ($cacheHit = $this->service->buscarValido($municipio, $user, $preparado['hash'])) {
            return new InsightResource($cacheHit);
        }

        $lock = Cache::lock("insight_lock_{$user->deputado_id}_{$municipio->getKey()}", 60);

        try {
            // Espera uma geração concorrente terminar (até 15s) em vez de gerar em dobro.
            $lock->block(15);
        } catch (LockTimeoutException) {
            return response()->json([
                'status' => 'cooldown',
                'message' => 'Já existe uma geração em andamento. Aguarde alguns segundos.',
                'retry_after' => (int) config('services.openai.cooldown_segundos', 60),
            ], 429);
        }

        try {
            // Reavalia o cache-hit DENTRO do lock: se o request concorrente
            // acabou de gerar este mesmo dossiê, reusa e não paga de novo.
            if ($cacheHit = $this->service->buscarValido($municipio, $user, $preparado['hash'])) {
                return new InsightResource($cacheHit);
            }

            $cooldownKey = "insight_cooldown_{$user->deputado_id}_{$municipio->getKey()}";
            if (Cache::has($cooldownKey)) {
                return response()->json([
                    'status' => 'cooldown',
                    'message' => 'Aguarde alguns segundos antes de gerar novamente.',
                    'retry_after' => (int) config('services.openai.cooldown_segundos', 60),
                ], 429);
            }

            try {
                $insight = $this->service->gerar(
                    $municipio,
                    $user,
                    $preparado['dossie'],
                    $preparado['observacao'],
                    $preparado['hash'],
                );
            } catch (InsightGenerationException) {
                return response()->json([
                    'status' => 'erro',
                    'message' => 'Não foi possível gerar o insight no momento. Tente novamente em instantes.',
                ], 502);
            }

            Cache::put($cooldownKey, true, now()->addSeconds((int) config('services.openai.cooldown_segundos', 60)));

            // Força 200 (uniforme com o cache-hit); sem 201 por wasRecentlyCreated.
            return (new InsightResource($insight))->response()->setStatusCode(200);
        } finally {
            $lock->release();
        }
    }

    /**
     * Compara o hash de dados atual com o do insight servido. Divergindo, o
     * dossiê mudou desde a geração — sinaliza sem esconder o insight.
     */
    private function dadosDesatualizados(Municipio $municipio, $user, Insight $insight): bool
    {
        $atual = $this->service->preparar($municipio, $user);

        if ($atual['status'] !== 'ok') {
            return true;
        }

        $hashArmazenado = $this->service->hashDados($insight->payload['dossie'] ?? []);

        return $atual['dados_hash'] !== $hashArmazenado;
    }

    /**
     * Resolve o município APENAS se ele existir E pertencer ao universo do
     * deputado. Fora do universo retorna null -> 404, evitando rodar o build
     * (10+ queries) para qualquer id_municipio do país (amplificação de custo).
     */
    private function resolverMunicipio($id, $user): ?Municipio
    {
        $municipio = Municipio::where('id_municipio', $id)
            ->select('id_municipio', 'nome', 'populacao')
            ->first();

        if (! $municipio) {
            return null;
        }

        return $this->municipioNoUniverso($municipio, $user) ? $municipio : null;
    }

    /**
     * Universo do deputado = municípios que ele consegue abrir em /cities.
     *
     * Critério abrangente (o mais seguro): portfólio estratégico selecionado
     * (user_municipios, base da lista navegável) OU município onde o deputado
     * já tem lideranças/ações — para nunca bloquear um insight legítimo fora do
     * portfólio. O caso vazio é tratado de forma barata pelo guardrail
     * dados_insuficientes, sem precisar deste bloqueio.
     */
    private function municipioNoUniverso(Municipio $municipio, $user): bool
    {
        $deputadoId = $user->deputado_id;
        $municipioId = $municipio->getKey();

        $noPortfolio = DB::table('user_municipios')
            ->where('deputado_id', $deputadoId)
            ->where('id_municipio', $municipioId)
            ->exists();

        if ($noPortfolio) {
            return true;
        }

        $temLideranca = Lideranca::where('deputado_id', $deputadoId)
            ->where('id_municipio', $municipioId)
            ->exists();

        if ($temLideranca) {
            return true;
        }

        return Acao::where('deputado_id', $deputadoId)
            ->where('id_municipio', $municipioId)
            ->exists();
    }
}
