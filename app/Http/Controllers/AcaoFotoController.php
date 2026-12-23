<?php

namespace App\Http\Controllers;

use App\Http\Requests\IndexTrabalhoFotoRequest;
use App\Http\Requests\StoreAcaoFotoRequest;
use App\Http\Requests\UpdateAcaoFotoRequest;
use App\Http\Resources\AcaoFotoResource;
use App\Models\Acao;
use App\Models\AcaoFoto;
use App\Services\ImagemService;
use App\Support\BuscaNormalizador;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Seção "Trabalho" — galeria de fotos vinculadas a ações.
 *
 * Padrão de upload/serving espelha a foto da liderança (disco PRIVADO 'local',
 * {uuid}.jpg, transação, dupla validação de MIME, checagem de path traversal).
 * NÃO segue o "instrumento" das ações (que usa disco público — dívida conhecida).
 */
class AcaoFotoController extends Controller
{
    /** Diretório das fotos no disco privado. */
    private const DIR = 'acoes/fotos';

    /** Teto de fotos por ação (número do tech-lead). */
    private const TETO_POR_ACAO = 30;

    /**
     * Ação escopada pelo deputado do usuário — mesmo gancho de
     * AcaoController::baseAcaoQuery (ownership por tenant). Liderança/instrumento
     * usam exatamente esta cláusula; replicada aqui por ser outro controller.
     */
    private function escopoAcao(Request $request)
    {
        return Acao::where('deputado_id', $request->user()->deputado_id);
    }

    /**
     * GET /acoes/{id}/fotos — fotos de uma ação (cronológico desc).
     */
    public function index(Request $request, string $id)
    {
        $acao = $this->escopoAcao($request)->findOrFail($id);
        $this->authorize('view', $acao);

        $fotos = $acao->fotos()->with('autor:id,name')->get();

        return AcaoFotoResource::collection($fotos);
    }

    /**
     * POST /acoes/{id}/fotos — upload MÚLTIPLO atômico (campo `fotos[]`, 1..10).
     */
    public function store(StoreAcaoFotoRequest $request, string $id, ImagemService $imagens)
    {
        $acao = $this->escopoAcao($request)->findOrFail($id);
        $this->authorize('update', $acao);

        $arquivos = $request->file('fotos');

        // Teto por ação (existentes + novas).
        $existentes = $acao->fotos()->count();
        if ($existentes + count($arquivos) > self::TETO_POR_ACAO) {
            $restantes = max(0, self::TETO_POR_ACAO - $existentes);

            return response()->json([
                'message' => 'Limite de '.self::TETO_POR_ACAO.' fotos por ação. '
                    ."Esta ação já tem {$existentes}; você pode adicionar mais {$restantes}.",
            ], 422);
        }

        // Processa TODOS os binários ANTES de tocar no disco: se qualquer imagem
        // for inválida (conteúdo corrompido que passou pelo MIME), aborta 422 sem
        // gravar nada (atomicidade real, mesmo em falha de decodificação).
        $binarios = [];
        foreach ($arquivos as $arquivo) {
            try {
                $binarios[] = $imagens->processarArquivo($arquivo);
            } catch (\Throwable $e) {
                return response()->json([
                    'message' => 'Uma das imagens é inválida ou não pôde ser processada.',
                ], 422);
            }
        }

        // Metadados alinhados por índice a fotos[] (o StoreAcaoFotoRequest já
        // travou que as chaves são 0..N-1 sequenciais). $binarios já foi montado
        // sequencialmente na ordem de iteração de fotos[]; array_values() em
        // datas/legendas é defesa em profundidade para que a gravação por índice
        // nunca leia uma chave faltante, qualquer que seja o formato recebido.
        $datas = array_values((array) $request->input('datas'));
        $legendas = array_values((array) $request->input('legendas', []));

        $gravados = [];

        DB::beginTransaction();

        try {
            $criadas = [];

            foreach ($binarios as $i => $binario) {
                $path = self::DIR.'/'.Str::uuid()->toString().'.jpg';
                Storage::disk('local')->put($path, $binario);
                $gravados[] = $path;

                $foto = new AcaoFoto;
                $foto->acao_id = $acao->id;
                $foto->deputado_id = $acao->deputado_id; // denormalizado do tenant da ação
                $foto->foto_path = $path;
                $foto->data = $datas[$i];
                $foto->legenda = $legendas[$i] ?? null;
                $foto->created_by = $request->user()->id;
                $foto->save();

                // Autor é o próprio usuário autenticado — seta a relação direto
                // (sem query extra) para o Resource expor {id, nome}.
                $foto->setRelation('autor', $request->user());

                $criadas[] = $foto;
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            // Em falha, remove os arquivos já escritos (não deixa órfãos).
            foreach ($gravados as $path) {
                $this->removerArquivo($path);
            }

            return response()->json(['message' => 'Erro ao enviar as fotos.'], 500);
        }

        // Legendas entram no índice de busca da Ação: reindexa UMA vez após o
        // lote (não por foto — 10 fotos reindexariam a ação 10x).
        $this->reindexarBuscaAcao($acao);

        return AcaoFotoResource::collection(collect($criadas))
            ->additional(['message' => 'Fotos enviadas com sucesso.']);
    }

    /**
     * PATCH /acoes/{id}/fotos/{foto} — atualiza legenda e/ou data (só os campos
     * enviados são alterados).
     */
    public function update(UpdateAcaoFotoRequest $request, string $id, string $foto)
    {
        $acao = $this->escopoAcao($request)->findOrFail($id);
        $this->authorize('update', $acao);

        // Foto necessariamente da ação (e, por consequência, do deputado).
        $registro = $acao->fotos()->with('autor:id,name')->findOrFail($foto);

        $registro->update($request->validated());

        // A legenda pesa no índice de busca da Ação — reindexa (uma query só).
        $this->reindexarBuscaAcao($acao);

        // Envelope `data` explícito: o Resource agora expõe um campo `data` (data
        // do evento), que colide com a chave de wrapping automática do Laravel e
        // ACHATARIA o recurso singular. Embrulhar à mão mantém o contrato
        // {data:{...}} idêntico ao das coleções (store/index/galeria) — a mudança
        // vira puramente aditiva (ganha o campo `data` dentro do objeto).
        return response()->json(['data' => new AcaoFotoResource($registro)]);
    }

    /**
     * DELETE /acoes/{id}/fotos/{foto} — remove a foto (linha + arquivo).
     */
    public function destroy(Request $request, string $id, string $foto)
    {
        $acao = $this->escopoAcao($request)->findOrFail($id);
        $this->authorize('update', $acao);

        $registro = $acao->fotos()->findOrFail($foto);

        // O evento deleting de AcaoFoto apaga o arquivo do disco privado.
        $registro->delete();

        // Removeu uma legenda do índice de busca da Ação — reindexa (uma query).
        $this->reindexarBuscaAcao($acao);

        return response()->json(['message' => 'Foto removida com sucesso.']);
    }

    /**
     * GET /me/trabalho/fotos — galeria agregada paginada, escopada por tenant.
     *
     * Filtros opcionais: q (texto livre em legenda + título da ação), municipio
     * (id), acao (id) e período (data_inicio/data_fim sobre a DATA DO EVENTO da
     * foto). Ordena pela data do evento (desc), não pela data de upload. O filtro
     * por município usa whereHas('acao') só quando aplicado — não denormalizamos
     * id_municipio na foto.
     */
    public function galeria(IndexTrabalhoFotoRequest $request)
    {
        $query = AcaoFoto::where('deputado_id', $request->user()->deputado_id)
            ->with([
                'acao:id,titulo,id_municipio',
                'acao.municipio:id_municipio,nome',
                'autor:id,name',
            ])
            ->orderByDesc('data')
            ->orderByDesc('id');

        // Busca "inteligente": tolerante a acento/caixa (normalização + collation).
        // Conjunto já escopado ao tenant → LIKE basta (sem fulltext/coluna busca).
        // AND entre tokens; cada token casa a legenda OU o título da ação.
        if ($request->filled('q')) {
            // Teto de tokens: cada token vira uma subconsulta correlacionada
            // (whereHas). Mesmo com `q` limitado a 100 chars, limitamos a 10
            // tokens efetivos para não gerar N subconsultas numa string densa.
            $tokens = array_slice(
                BuscaNormalizador::tokenizar((string) $request->input('q'), false),
                0,
                10,
            );

            foreach ($tokens as $token) {
                $like = '%'.$this->escapeLike($token).'%';
                $query->where(function ($sub) use ($like) {
                    $sub->where('legenda', 'like', $like)
                        ->orWhereHas('acao', fn ($a) => $a->where('titulo', 'like', $like));
                });
            }
        }

        if ($request->filled('acao')) {
            $query->where('acao_id', $request->integer('acao'));
        }

        if ($request->filled('municipio')) {
            $municipio = $request->integer('municipio');
            $query->whereHas('acao', fn ($q) => $q->where('id_municipio', $municipio));
        }

        if ($request->filled('data_inicio')) {
            $query->whereDate('data', '>=', $request->date('data_inicio'));
        }

        if ($request->filled('data_fim')) {
            $query->whereDate('data', '<=', $request->date('data_fim'));
        }

        $perPage = $request->integer('per_page') ?: 24;
        $paginated = $query->paginate($perPage)->withQueryString();

        return AcaoFotoResource::collection($paginated);
    }

    /**
     * GET /trabalho/fotos/{foto}/arquivo — streaming da imagem (disco privado).
     *
     * Rota PÚBLICA protegida por middleware `signed` (a URL vai num <img src>,
     * que não trafega bearer). Defesa em profundidade: mesmo com assinatura
     * válida, revalidamos que a foto pertence ao `deputado_id` embutido na URL
     * assinada (`d`) — como `d` faz parte da assinatura, não é falsificável, e a
     * URL só é gerada em queries escopadas do próprio dono. Objetivo: nenhuma
     * foto de um gabinete acessível por outro.
     */
    public function arquivo(Request $request, AcaoFoto $foto)
    {
        // Revalidação do dono esperado (cinto e suspensório).
        abort_unless((int) $request->query('d') === (int) $foto->deputado_id, 403, 'Acesso negado.');

        $disk = Storage::disk('local');

        if (! $foto->foto_path || ! $disk->exists($foto->foto_path)) {
            abort(404, 'Arquivo não encontrado.');
        }

        $fullPath = $disk->path($foto->foto_path);
        $basePath = $disk->path(self::DIR);

        // Path traversal: o arquivo resolvido tem que estar dentro de acoes/fotos.
        if (strpos(realpath($fullPath), realpath($basePath)) !== 0) {
            abort(403, 'Acesso negado.');
        }

        return response()->file($fullPath, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function removerArquivo(?string $path): void
    {
        if ($path && Storage::disk('local')->exists($path)) {
            Storage::disk('local')->delete($path);
        }
    }

    /**
     * Recalcula a coluna desnormalizada `busca` da Ação-pai (as legendas das
     * fotos entram no índice — ver Acao::camposParaBusca). Grava com query
     * builder cru, como o BuscaIndexador: não re-dispara observers nem mexe em
     * updated_at. Chamado UMA vez por operação (após o lote no store).
     */
    private function reindexarBuscaAcao(Acao $acao): void
    {
        $acao->load('fotos'); // legendas atualizadas (após store/update/destroy)

        DB::table('acoes')
            ->where('id', $acao->id)
            ->update(['busca' => $acao->montarTextoBusca()]);
    }

    /**
     * Escapa os curingas do LIKE (% _ \) para que entrem como literais.
     */
    private function escapeLike(string $valor): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $valor);
    }
}
