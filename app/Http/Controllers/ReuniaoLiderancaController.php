<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreReuniaoLiderancaRequest;
use App\Http\Resources\ReuniaoLiderancaResource;
use App\Models\ReuniaoLideranca;
use Illuminate\Http\Request;

class ReuniaoLiderancaController extends Controller
{
    private const RELACOES = [
        'lideranca:id,nome',
    ];

    /**
     * Lista reuniões com lideranças do deputado.
     * Paginadas por padrão (100 por página) e ordenadas por data DESC.
     * Filtro opcional por lideranca_id.
     */
    public function index(Request $request)
    {
        $query = ReuniaoLideranca::where('deputado_id', $request->user()->deputado_id)
            ->with(self::RELACOES)
            ->orderByDesc('data');

        // Filtro opcional por liderança
        if ($request->has('lideranca_id')) {
            $query->where('lideranca_id', $request->input('lideranca_id'));
        }

        $perPage = min($request->input('per_page', 100), 100);

        return ReuniaoLiderancaResource::collection(
            $query->paginate($perPage)->withQueryString()
        );
    }

    /**
     * Registra uma nova reunião com uma liderança.
     */
    public function store(StoreReuniaoLiderancaRequest $request)
    {
        $reuniao = new ReuniaoLideranca($request->validated());
        $reuniao->deputado_id = $request->user()->deputado_id;
        $reuniao->save();

        return new ReuniaoLiderancaResource($reuniao->load(self::RELACOES));
    }

    /**
     * Remove uma reunião registrada.
     */
    public function destroy(Request $request, string $id)
    {
        $reuniao = ReuniaoLideranca::where('deputado_id', $request->user()->deputado_id)
            ->findOrFail($id);

        $reuniao->delete();

        return response()->json([
            'message' => 'Reunião removida com sucesso.',
        ]);
    }
}
