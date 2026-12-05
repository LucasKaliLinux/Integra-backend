<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreRadarFonteRequest;
use App\Http\Requests\UpdateRadarFonteRequest;
use App\Http\Resources\RadarFonteResource;
use App\Models\RadarFonte;
use App\Services\NoticiaIngestService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * CRUD do catálogo GLOBAL de fontes do Radar de Notícias (painel super_admin).
 * O gate de acesso é o middleware `super_admin` da rota — por isso não há Policy
 * (mesmo padrão das telas de catálogo: categorias/órgãos).
 */
class RadarFonteController extends Controller
{
    public function __construct(private readonly NoticiaIngestService $ingest) {}

    /**
     * Lista paginada de fontes.
     *
     * Query params:
     * - search: nome, domínio ou URL do site
     * - ativo: true|false
     * - bloqueada: true|false
     * - per_page (default 15, máx 100)
     */
    public function index(Request $request)
    {
        $query = RadarFonte::query()->withCount('noticias');

        if ($request->filled('search')) {
            // Escapa os curingas do LIKE (\ % _) para que o termo seja tratado
            // como literal — evita varredura ampla e DoS por "%".
            $termo = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string) $request->string('search'));
            $query->where(function ($q) use ($termo) {
                $q->where('nome', 'like', "%{$termo}%")
                    ->orWhere('dominio', 'like', "%{$termo}%")
                    ->orWhere('url_site', 'like', "%{$termo}%");
            });
        }

        if ($request->filled('ativo')) {
            $query->where('ativo', $request->boolean('ativo'));
        }

        if ($request->filled('bloqueada')) {
            $query->where('bloqueada', $request->boolean('bloqueada'));
        }

        $query->orderBy('nome');

        $perPage = min((int) $request->input('per_page', 15), 100);

        return RadarFonteResource::collection(
            $query->paginate($perPage)->withQueryString()
        );
    }

    public function show(int $id)
    {
        $fonte = RadarFonte::withCount('noticias')->findOrFail($id);

        return new RadarFonteResource($fonte);
    }

    /**
     * Cria uma fonte. Quando `url_feed` não é informado, reutiliza a
     * auto-descoberta do serviço de ingestão para achar e salvar o feed, e
     * preenche `dominio` e (se vazio) `nome` a partir do feed.
     */
    public function store(StoreRadarFonteRequest $request)
    {
        $dados = $request->validated();

        $fonte = new RadarFonte;
        $fonte->fill($dados);

        // `dominio` é campo de controle (fora do $fillable): derivado da URL.
        $fonte->dominio = $this->ingest->dominioDe($dados['url_site']);

        // Se o feed não veio, tenta descobrir/validar a partir do site.
        if (empty($dados['url_feed'])) {
            try {
                $info = $this->ingest->inspecionar($dados['url_site']);
            } catch (\Throwable $e) {
                Log::warning('Radar: falha ao descobrir feed na criação de fonte', [
                    'url_site' => $dados['url_site'],
                    'erro' => $e->getMessage(),
                ]);

                return response()->json([
                    'message' => 'Não foi possível descobrir o feed desta fonte. Informe a URL do feed manualmente.',
                ], 422);
            }

            $fonte->url_feed = $info['url_feed'];
            if (empty($fonte->nome) && $info['nome']) {
                $fonte->nome = $info['nome'];
            }
        }

        // Garante um nome mínimo: se ainda vazio, usa o domínio.
        if (empty($fonte->nome)) {
            $fonte->nome = $fonte->dominio;
        }

        $fonte->save();

        return (new RadarFonteResource($fonte->loadCount('noticias')))
            ->additional(['message' => 'Fonte criada com sucesso.'])
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateRadarFonteRequest $request, int $id)
    {
        $fonte = RadarFonte::findOrFail($id);
        $dados = $request->validated();

        $fonte->fill($dados);

        // Se a URL do site mudou, recalcula o domínio (campo de controle).
        if (array_key_exists('url_site', $dados)) {
            $fonte->dominio = $this->ingest->dominioDe($dados['url_site']);
        }

        $fonte->save();

        return (new RadarFonteResource($fonte->loadCount('noticias')))
            ->additional(['message' => 'Fonte atualizada com sucesso.']);
    }

    /**
     * Exclui a fonte. ATENÇÃO: a FK de `noticias` é cascadeOnDelete — remover a
     * fonte apaga as notícias coletadas por ela (e suas relevâncias). O catálogo
     * não usa soft-delete; para só pausar a coleta use o toggle de `ativo`.
     */
    public function destroy(int $id)
    {
        $fonte = RadarFonte::findOrFail($id);
        $fonte->delete();

        return response()->json(['message' => 'Fonte removida com sucesso.']);
    }

    /**
     * Alterna `ativo` ou `bloqueada` (campo informado no body).
     */
    public function toggle(Request $request, int $id)
    {
        $validated = $request->validate([
            'campo' => ['required', Rule::in(['ativo', 'bloqueada'])],
        ], [
            'campo.required' => 'Informe o campo a alternar (ativo ou bloqueada).',
            'campo.in' => 'Campo inválido. Use ativo ou bloqueada.',
        ]);

        $fonte = RadarFonte::findOrFail($id);
        $campo = $validated['campo'];
        $fonte->{$campo} = ! $fonte->{$campo};
        $fonte->save();

        return (new RadarFonteResource($fonte->loadCount('noticias')))
            ->additional(['message' => 'Fonte atualizada com sucesso.']);
    }

    /**
     * Preview/teste: dada uma URL (site ou feed), descobre/valida o feed e
     * devolve nome do veículo + alguns títulos recentes, SEM salvar nada.
     */
    public function preview(Request $request)
    {
        $validated = $request->validate([
            'url_site' => 'required|url:http,https|max:255',
            'url_feed' => 'nullable|url:http,https|max:600',
        ], [
            'url_site.required' => 'A URL do site é obrigatória.',
            'url_site.url' => 'A URL do site é inválida. Use um endereço http ou https.',
            'url_feed.url' => 'A URL do feed é inválida. Use um endereço http ou https.',
        ]);

        try {
            $info = $this->ingest->inspecionar(
                $validated['url_site'],
                $validated['url_feed'] ?? null,
            );
        } catch (\Throwable $e) {
            Log::warning('Radar: falha ao validar feed no preview de fonte', [
                'url_site' => $validated['url_site'],
                'url_feed' => $validated['url_feed'] ?? null,
                'erro' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Não foi possível validar o feed desta fonte.',
            ], 422);
        }

        return response()->json([
            'nome' => $info['nome'],
            'url_feed' => $info['url_feed'],
            'dominio' => $info['dominio'],
            'titulos' => $info['titulos'],
        ]);
    }
}
