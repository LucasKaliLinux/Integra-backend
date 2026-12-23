<?php

namespace App\Http\Controllers;

use App\Http\Requests\IndexTrabalhoFotoRequest;
use App\Http\Requests\StoreAcaoFotoRequest;
use App\Http\Requests\UpdateAcaoFotoRequest;
use App\Http\Resources\AcaoFotoResource;
use App\Http\Resources\TrabalhoAlbumResource;
use App\Models\Acao;
use App\Models\AcaoFoto;
use App\Models\AcaoFotoParticipante;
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

        $fotos = $acao->fotos()->with(['autor:id,name', 'participantes'])->get();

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
        // Participantes NÃO são reindexados por array_values: ficam chaveados pelo
        // índice da foto (participantes[<i>]) e índices ausentes são válidos (foto
        // sem participante). Lemos por índice direto, com fallback [].
        $participantesPorFoto = (array) $request->input('participantes', []);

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

                // Participantes desta foto (índice alinhado a fotos[]).
                $participantes = $this->sincronizarParticipantes(
                    $foto,
                    (array) ($participantesPorFoto[$i] ?? []),
                );
                $foto->setRelation('participantes', $participantes);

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
        $registro = $acao->fotos()->with(['autor:id,name', 'participantes'])->findOrFail($foto);

        // `participantes` e os campos escalares podem gravar em duas tabelas →
        // transação. `validated()` traz só os campos presentes; o sync de
        // participantes só roda quando a chave foi ENVIADA (ausente = preserva).
        DB::transaction(function () use ($request, $registro) {
            $registro->update($request->safe()->except('participantes'));

            if ($request->has('participantes')) {
                $participantes = $this->sincronizarParticipantes(
                    $registro,
                    (array) $request->input('participantes', []),
                );
                $registro->setRelation('participantes', $participantes);
            }
        });

        // Legenda e nomes de participantes pesam no índice de busca da Ação —
        // reindexa (uma query só).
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
                'participantes',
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
                        ->orWhereHas('acao', fn ($a) => $a->where('titulo', 'like', $like))
                        // Participantes já são do mesmo tenant (a foto-raiz está
                        // escopada por deputado_id); casa pelo rótulo/snapshot.
                        ->orWhereHas('participantes', fn ($p) => $p->where('nome', 'like', $like));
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
     * GET /me/trabalho/albuns — galeria agregada POR AÇÃO (álbuns), paginada e
     * escopada por tenant. Cada álbum traz capa, total de fotos e os
     * participantes distintos agregados de todas as suas fotos.
     *
     * Sem N+1: a capa (foto de maior `data`, desempate id desc) sai de uma
     * SUBCONSULTA correlacionada; o total vem de withCount; e os participantes
     * de UMA agregação distinta em lote sobre os ids da página (nunca iterando
     * as fotos por álbum em PHP). Filtros q/município/período decidem QUAIS
     * ações aparecem; capa e total refletem todas as fotos da ação.
     */
    public function albuns(IndexTrabalhoFotoRequest $request)
    {
        $deputadoId = $request->user()->deputado_id;

        $query = Acao::where('deputado_id', $deputadoId)
            ->with('municipio:id_municipio,nome')
            ->withCount('fotos as total_fotos')
            // Capa: id da foto de maior `data` (desempate id desc).
            ->addSelect(['capa_foto_id' => AcaoFoto::select('id')
                ->whereColumn('acao_id', 'acoes.id')
                ->orderByDesc('data')
                ->orderByDesc('id')
                ->limit(1),
            ])
            // Só ações COM fotos (respeitando o período, quando informado).
            ->whereHas('fotos', function ($f) use ($request) {
                if ($request->filled('data_inicio')) {
                    $f->whereDate('data', '>=', $request->date('data_inicio'));
                }
                if ($request->filled('data_fim')) {
                    $f->whereDate('data', '<=', $request->date('data_fim'));
                }
            });

        if ($request->filled('municipio')) {
            $query->where('id_municipio', $request->integer('municipio'));
        }

        // Busca (mesma semântica da galeria): cada token casa o título da ação OU
        // a legenda/participante de alguma de suas fotos (tudo tenant-scopado).
        if ($request->filled('q')) {
            $tokens = array_slice(
                BuscaNormalizador::tokenizar((string) $request->input('q'), false),
                0,
                10,
            );

            foreach ($tokens as $token) {
                $like = '%'.$this->escapeLike($token).'%';
                $query->where(function ($sub) use ($like) {
                    $sub->where('titulo', 'like', $like)
                        ->orWhereHas('fotos', fn ($f) => $f
                            ->where('legenda', 'like', $like)
                            ->orWhereHas('participantes', fn ($p) => $p->where('nome', 'like', $like)));
                });
            }
        }

        // Álbum mais "ativo" primeiro: ordena pela foto mais recente da ação.
        $query->orderByDesc(
            AcaoFoto::selectRaw('MAX(data)')->whereColumn('acao_id', 'acoes.id'),
        );

        $perPage = $request->integer('per_page') ?: 12;
        $paginated = $query->paginate($perPage)->withQueryString();

        $this->anexarParticipantesDosCards($paginated->getCollection(), $deputadoId);

        return TrabalhoAlbumResource::collection($paginated);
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
     * (Re)grava o conjunto de participantes de UMA foto (substitui o atual).
     *
     * `nome` é SEMPRE gravado como snapshot/rótulo (mesmo com `lideranca_id`
     * presente). `deputado_id` e `acao_foto_id` são setados explicitamente a
     * partir da própria foto (nunca do body → sem IDOR/forjar tenant).
     * `lideranca_id` já foi validado no FormRequest (Rule::exists escopado por
     * deputado_id). Entradas com `nome` vazio são descartadas.
     *
     * @param  array<int, array<string, mixed>>  $participantes
     * @return \Illuminate\Support\Collection<int, AcaoFotoParticipante>
     */
    private function sincronizarParticipantes(AcaoFoto $foto, array $participantes)
    {
        // Substitui o conjunto: no store a foto é nova (nada a remover); no update
        // limpa antes de regravar (o conjunto enviado é a verdade).
        $foto->participantes()->delete();

        $criados = collect();

        foreach (array_values($participantes) as $p) {
            $nome = trim((string) ($p['nome'] ?? ''));
            if ($nome === '') {
                continue;
            }

            $participante = new AcaoFotoParticipante;
            $participante->acao_foto_id = $foto->id;   // da foto (tenant), não do body
            $participante->deputado_id = $foto->deputado_id;
            $participante->lideranca_id = isset($p['lideranca_id']) && $p['lideranca_id'] !== ''
                ? (int) $p['lideranca_id']
                : null;
            $participante->nome = $nome;
            $participante->save();

            $criados->push($participante);
        }

        return $criados;
    }

    /**
     * Anexa aos álbuns da página os participantes do card: até 4 distintos +
     * total distinto. UMA query agregada sobre os ids da página (sem N+1).
     *
     * Distinção: mesma liderança (por `lideranca_id`) OU, para participantes sem
     * vínculo, mesmo `nome` — modelada por `chave` no GROUP BY. A fatia de 4 e o
     * total saem de um conjunto já deduplicado e limitado à página (bounded).
     */
    private function anexarParticipantesDosCards($acoes, int $deputadoId): void
    {
        $acaoIds = $acoes->pluck('id')->all();

        if ($acaoIds === []) {
            return;
        }

        $distintos = DB::table('acao_foto_participantes as p')
            ->join('acao_fotos as af', 'af.id', '=', 'p.acao_foto_id')
            ->where('p.deputado_id', $deputadoId)
            ->whereIn('af.acao_id', $acaoIds)
            ->groupBy('af.acao_id', 'chave')
            ->selectRaw(
                'af.acao_id as acao_id, '
                ."COALESCE(CAST(p.lideranca_id AS CHAR), CONCAT('n:', p.nome)) as chave, "
                .'MIN(p.id) as id, MAX(p.nome) as nome, MAX(p.lideranca_id) as lideranca_id',
            )
            ->orderBy('af.acao_id')
            ->orderByRaw('MIN(p.id)')
            ->get()
            ->groupBy('acao_id');

        foreach ($acoes as $acao) {
            $lista = $distintos->get($acao->id, collect());

            $acao->setAttribute('card_participantes_total', $lista->count());
            $acao->setAttribute('card_participantes', $lista->take(4)->map(fn ($r) => [
                'id' => (int) $r->id,
                'nome' => $r->nome,
                'lideranca_id' => $r->lideranca_id !== null ? (int) $r->lideranca_id : null,
            ])->values()->all());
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
        // legendas + nomes de participantes atualizados (após store/update/destroy)
        $acao->load('fotos.participantes');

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
