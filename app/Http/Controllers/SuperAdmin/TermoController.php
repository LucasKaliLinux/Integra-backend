<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\StoreTermoRequest;
use App\Http\Requests\SuperAdmin\UpdateTermoRequest;
use App\Models\Termo;
use Illuminate\Support\Facades\DB;

class TermoController extends Controller
{
    public function index()
    {
        $termos = Termo::orderByDesc('created_at')->get()->map(fn ($t) => [
            'id' => $t->id,
            'versao' => $t->versao,
            'vigente' => $t->vigente,
            'publicado_em' => $t->publicado_em?->format('d/m/Y H:i'),
            'tem_arquivo' => ! empty($t->arquivo_url),
            'total_aceites' => $t->aceites()->count(),
        ]);

        return response()->json($termos);
    }

    /**
     * GET /super-admin/termos/{id} — termo completo (para visualizar/editar).
     */
    public function show(int $id)
    {
        $termo = Termo::findOrFail($id);

        return response()->json([
            'id' => $termo->id,
            'versao' => $termo->versao,
            'conteudo' => $termo->conteudo,
            'arquivo_url' => $termo->arquivo_url,
            'vigente' => $termo->vigente,
            'publicado_em' => $termo->publicado_em?->format('d/m/Y H:i'),
            'total_aceites' => $termo->aceites()->count(),
        ]);
    }

    public function store(StoreTermoRequest $request)
    {
        $vigente = $request->boolean('vigente');

        $termo = DB::transaction(function () use ($request, $vigente) {
            if ($vigente) {
                // Só um termo vigente por vez.
                Termo::where('vigente', true)->update(['vigente' => false]);
            }

            return Termo::create([
                'versao' => $request->input('versao'),
                'conteudo' => $request->input('conteudo'),
                'arquivo_url' => $request->input('arquivo_url'),
                'vigente' => $vigente,
                'publicado_em' => $vigente ? now() : null,
            ]);
        });

        return response()->json([
            'message' => 'Termo criado com sucesso.',
            'termo' => ['id' => $termo->id, 'versao' => $termo->versao, 'vigente' => $termo->vigente],
        ], 201);
    }

    public function update(UpdateTermoRequest $request, int $id)
    {
        $termo = Termo::findOrFail($id);

        DB::transaction(function () use ($request, $termo) {
            if ($request->has('vigente') && $request->boolean('vigente')) {
                Termo::where('vigente', true)->where('id', '!=', $termo->id)->update(['vigente' => false]);
                $termo->publicado_em = $termo->publicado_em ?? now();
            }

            $termo->fill($request->only(['versao', 'conteudo', 'arquivo_url', 'vigente']));
            $termo->save();
        });

        return response()->json([
            'message' => 'Termo atualizado com sucesso.',
            'termo' => ['id' => $termo->id, 'versao' => $termo->versao, 'vigente' => $termo->vigente],
        ]);
    }

    public function destroy(int $id)
    {
        $termo = Termo::findOrFail($id);

        // Nunca apagar um termo com aceites — é prova jurídica do consentimento.
        if ($termo->aceites()->exists()) {
            return response()->json([
                'message' => 'Não é possível excluir um termo que já possui aceites.',
            ], 422);
        }

        $termo->delete();

        return response()->json(['message' => 'Termo removido com sucesso.']);
    }
}
