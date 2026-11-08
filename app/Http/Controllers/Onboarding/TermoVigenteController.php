<?php

namespace App\Http\Controllers\Onboarding;

use App\Http\Controllers\Controller;
use App\Models\Termo;

/**
 * GET /termos/vigente — PÚBLICO. Devolve o termo vigente para o cadastro exibir
 * o que o usuário está aceitando. Sem termo vigente → 204 (sem corpo).
 */
class TermoVigenteController extends Controller
{
    public function show()
    {
        $termo = Termo::vigente();

        if (! $termo) {
            return response()->json(null, 204);
        }

        return response()->json([
            'id' => $termo->id,
            'versao' => $termo->versao,
            'conteudo' => $termo->conteudo,
            'arquivo_url' => $termo->arquivo_url,
            'publicado_em' => $termo->publicado_em?->format('d/m/Y H:i'),
        ]);
    }
}
