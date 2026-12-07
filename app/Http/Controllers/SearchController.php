<?php

namespace App\Http\Controllers;

use App\Http\Requests\BuscaRequest;
use App\Services\BuscaService;
use Illuminate\Http\JsonResponse;

class SearchController extends Controller
{
    public function __construct(private readonly BuscaService $busca) {}

    /**
     * Busca universal do gabinete (ações, lideranças, municípios, compromissos).
     *
     * Escopo SEMPRE por `deputado_id` do usuário autenticado (anti-IDOR) nas
     * entidades de negócio; município é referência global. Resposta agrupada
     * por tipo, só grupos não-vazios, ordem fixa (acao, lideranca, municipio,
     * compromisso). `q` com menos de 3 caracteres devolve lista vazia (200).
     */
    public function index(BuscaRequest $request): JsonResponse
    {
        $q = (string) $request->input('q');

        if (mb_strlen(trim($q)) < 3) {
            return response()->json(['resultados' => []]);
        }

        $resultados = $this->busca->buscar($request->user()->deputado_id, $q);

        return response()->json(['resultados' => $resultados]);
    }
}
