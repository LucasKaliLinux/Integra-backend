<?php

namespace App\Http\Resources;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AniversarioMunicipioResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id_municipio' => $this->id_municipio,
            'nome' => $this->nome,
            'populacao' => (int) $this->populacao,
            'emancipacao_dia' => (int) $this->emancipacao_dia,
            'emancipacao_mes' => (int) $this->emancipacao_mes,
            'proxima_data_aniversario' => Carbon::parse($this->proxima_data_aniversario)->format('Y-m-d'),
            'dias_ate_aniversario' => (int) $this->dias_ate_aniversario,
            'total_liderancas' => (int) $this->total_liderancas,
        ];
    }
}
