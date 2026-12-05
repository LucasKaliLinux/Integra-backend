<?php

namespace App\Http\Controllers;

use App\Http\Resources\NoticiaResource;
use App\Models\Noticia;
use Illuminate\Http\Request;

class RadarController extends Controller
{
    /**
     * Feed de notícias relevantes para o deputado do usuário autenticado.
     * Escopo SEMPRE por deputado_id (nunca por user) — notícia é global, a
     * relevância é por gabinete.
     */
    public function index(Request $request)
    {
        $deputadoId = $request->user()->deputado_id;

        $query = Noticia::query()
            ->whereHas('relevancias', function ($q) use ($deputadoId) {
                $q->where('deputado_id', $deputadoId)
                    ->where('status', '!=', 'descartada');
            })
            ->with([
                'relevancias' => function ($q) use ($deputadoId) {
                    $q->where('deputado_id', $deputadoId)
                        ->where('status', '!=', 'descartada')
                        ->orderByDesc('score');
                },
            ])
            ->orderByDesc('publicado_em')
            ->orderByDesc('id');

        $perPage = min((int) $request->input('per_page', 15), 50);

        $paginated = $query->paginate($perPage)->withQueryString();

        return NoticiaResource::collection($paginated);
    }
}
