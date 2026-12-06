<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCompromissoRequest;
use App\Http\Requests\UpdateCompromissoRequest;
use App\Http\Resources\CompromissoResource;
use App\Models\Compromisso;
use Illuminate\Http\Request;

class CompromissoController extends Controller
{
    private const RELACOES = [
        'municipio:id_municipio,nome',
        'responsavel:id,name',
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

        $compromisso = new Compromisso($request->validated());
        $compromisso->deputado_id = $request->user()->deputado_id;
        $compromisso->user_id = $request->user()->id;
        $compromisso->status = $request->input('status', 'confirmado');
        $compromisso->save();

        return new CompromissoResource($compromisso->load(self::RELACOES));
    }

    public function show(Request $request, string $id)
    {
        $compromisso = Compromisso::where('deputado_id', $request->user()->deputado_id)
            ->with(self::RELACOES)
            ->findOrFail($id);

        $this->authorize('view', $compromisso);

        return new CompromissoResource($compromisso);
    }

    public function update(UpdateCompromissoRequest $request, string $id)
    {
        $compromisso = Compromisso::where('deputado_id', $request->user()->deputado_id)
            ->findOrFail($id);

        $this->authorize('update', $compromisso);

        $compromisso->update($request->validated());

        return new CompromissoResource($compromisso->fresh()->load(self::RELACOES));
    }

    public function destroy(Request $request, string $id)
    {
        $compromisso = Compromisso::where('deputado_id', $request->user()->deputado_id)
            ->findOrFail($id);

        $this->authorize('delete', $compromisso);

        $compromisso->delete();

        return response()->json(['message' => 'Compromisso removido com sucesso.']);
    }
}
