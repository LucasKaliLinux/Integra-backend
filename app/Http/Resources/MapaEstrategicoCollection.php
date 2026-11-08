<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\ResourceCollection;

/**
 * `MapaEstrategicoResource::collection()` sozinho não basta para remover o
 * wrapper "data": a coleção anônima que ele gera tem sua PRÓPRIA propriedade
 * estática `$wrap` (compartilhada com o `JsonResource` base), independente
 * do `$wrap = null` declarado em `MapaEstrategicoResource`. Esta classe
 * dedicada resolve isso — contrato do mapa é uma lista simples
 * `[{ id_municipio, nome, status_estrategico, na_estrategia }, ...]`, sem
 * wrapper.
 */
class MapaEstrategicoCollection extends ResourceCollection
{
    public static $wrap = null;

    public $collects = MapaEstrategicoResource::class;
}
