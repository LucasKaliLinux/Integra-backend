<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Uma linha por município no mapa estratégico. O `resource` aqui é sempre
 * um array associativo (vindo de ClassificacaoEstrategicaService), não uma
 * Eloquent model — por isso o acesso via ArrayAccess (`$this['chave']`) em
 * vez de propriedade (`$this->chave`).
 */
class MapaEstrategicoResource extends JsonResource
{
    /**
     * Sem wrapper "data" — contrato do mapa é uma lista simples
     * `[{ id_municipio, nome, status_estrategico, na_estrategia }, ...]`.
     */
    public static $wrap = null;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id_municipio' => (int) $this['id_municipio'],
            'nome' => $this['nome'],
            'status_estrategico' => $this['status_estrategico'],
            'na_estrategia' => (bool) $this['na_estrategia'],
        ];
    }
}
