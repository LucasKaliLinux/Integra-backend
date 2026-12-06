<?php

namespace App\Http\Controllers;

use App\Http\Resources\FeedAtividadeResource;
use App\Models\FeedAtividade;
use Illuminate\Http\Request;

class FeedController extends Controller
{
    /**
     * Feed de atividade da equipe do gabinete (Sala de Situação).
     *
     * Escopo ESTRITO pelo deputado do usuário autenticado (anti-IDOR).
     * Paginado, sem cache, ator eager-loaded.
     */
    public function index(Request $request)
    {
        $perPage = min(max((int) $request->input('per_page', 15), 1), 50);

        $feed = FeedAtividade::where('deputado_id', $request->user()->deputado_id)
            ->with('ator:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        return FeedAtividadeResource::collection($feed);
    }
}
