<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCompromissoRequest;
use App\Http\Requests\UpdateCompromissoRequest;
use App\Http\Requests\UpdateCompromissoStatusRequest;
use App\Http\Resources\CompromissoResource;
use App\Models\Compromisso;
use App\Services\FeedService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CompromissoController extends Controller
{
    private const RELACOES = [
        'municipio:id_municipio,nome',
        'orgao:id,nome,sigla',
        'responsavel:id,name',
    ];

    // Relações extras carregadas só no `show` (drawer / briefing) — NUNCA no
    // `index`, para não pesar o calendário. As colunas de FK (status_id,
    // orgao_governo_id, categoria_investimento_id) precisam vir no select das
    // ações para hidratar as relações aninhadas.
    private const RELACOES_SHOW = [
        'acoes:id,titulo,numero_sei,valor,ano,observacao,status_id,orgao_governo_id,categoria_investimento_id',
        'acoes.status:id,nome',
        'acoes.orgao:id,sigla',
        'acoes.categoriaInvestimento:id,nome',
    ];

    public function index(Request $request)
    {
        $query = Compromisso::where('deputado_id', $request->user()->deputado_id)
            ->with(self::RELACOES)
            ->filter($request->all())
            // Agenda ordena por data e depois pela hora (sem hora = "dia inteiro",
            // aparece antes dos com horário marcado).
            ->orderBy('data')
            ->orderByRaw('hora_inicio IS NULL DESC')
            ->orderBy('hora_inicio');

        // Teto de segurança quando não vier janela de datas.
        return CompromissoResource::collection($query->limit(500)->get());
    }

    public function store(StoreCompromissoRequest $request)
    {
        $this->authorize('create', Compromisso::class);

        $compromisso = DB::transaction(function () use ($request) {
            $compromisso = new Compromisso($request->validated());
            $compromisso->deputado_id = $request->user()->deputado_id;
            $compromisso->user_id = $request->user()->id;
            $compromisso->status = $request->input('status', 'confirmado');
            $compromisso->save();

            $compromisso->acoes()->sync($request->input('acoes', []));

            return $compromisso;
        });

        FeedService::registrar('criar', 'compromisso', $compromisso->id, (string) $compromisso->titulo);

        return new CompromissoResource($compromisso->load(self::RELACOES));
    }

    public function show(Request $request, string $id)
    {
        $compromisso = Compromisso::where('deputado_id', $request->user()->deputado_id)
            ->with(array_merge(self::RELACOES, self::RELACOES_SHOW))
            ->findOrFail($id);

        $this->authorize('view', $compromisso);

        return new CompromissoResource($compromisso);
    }

    public function update(UpdateCompromissoRequest $request, string $id)
    {
        $compromisso = Compromisso::where('deputado_id', $request->user()->deputado_id)
            ->findOrFail($id);

        $this->authorize('update', $compromisso);

        // Snapshot do status (string) ANTES para detectar a mudança.
        $statusAnterior = $compromisso->status;

        DB::transaction(function () use ($request, $compromisso) {
            $compromisso->update($request->validated());
            $compromisso->acoes()->sync($request->input('acoes', []));
        });

        // Feed da equipe: "status" quando o status mudou (ex.: virou concluído);
        // senão "editar".
        if ($compromisso->status !== $statusAnterior) {
            FeedService::registrar('status', 'compromisso', $compromisso->id, (string) $compromisso->titulo, [
                'status_nome' => $compromisso->status,
            ]);
        } else {
            FeedService::registrar('editar', 'compromisso', $compromisso->id, (string) $compromisso->titulo);
        }

        return new CompromissoResource($compromisso->fresh()->load(self::RELACOES));
    }

    /**
     * Atualização rápida só do status (toggle no calendário / drawer) sem mexer
     * em outros campos nem nas ações vinculadas. Grava uma única tabela, logo não
     * precisa de transação.
     */
    public function atualizarStatus(UpdateCompromissoStatusRequest $request, string $id)
    {
        $compromisso = Compromisso::where('deputado_id', $request->user()->deputado_id)
            ->findOrFail($id);

        $this->authorize('update', $compromisso);

        $statusAnterior = $compromisso->status;
        $novoStatus = $request->validated()['status'];

        // Só grava e registra o feed quando o status realmente muda — evita
        // ruído no feed da equipe com toggles idempotentes.
        if ($novoStatus !== $statusAnterior) {
            $compromisso->update(['status' => $novoStatus]);

            FeedService::registrar('status', 'compromisso', $compromisso->id, (string) $compromisso->titulo, [
                'status_nome' => $compromisso->status,
            ]);
        }

        return new CompromissoResource($compromisso->load(self::RELACOES));
    }

    public function destroy(Request $request, string $id)
    {
        $compromisso = Compromisso::where('deputado_id', $request->user()->deputado_id)
            ->findOrFail($id);

        $this->authorize('delete', $compromisso);

        // Snapshot antes de deletar.
        $compromissoId = $compromisso->id;
        $titulo = $compromisso->titulo;

        $compromisso->delete();

        FeedService::registrar('excluir', 'compromisso', $compromissoId, (string) $titulo);

        return response()->json(['message' => 'Compromisso removido com sucesso.']);
    }
}
