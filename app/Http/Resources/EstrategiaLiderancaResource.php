<?php

namespace App\Http\Resources;

use App\Helpers\StringHelper;
use Illuminate\Http\Resources\Json\JsonResource;

class EstrategiaLiderancaResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        return [
            'sequencial_candidato' => $this->sequencial_candidato,
            'cargo' => $this->cargo,
            'sigla_partido' => $this->sigla_partido,
            'votos' => $this->votos,
            'resultado' => $this->resultado,
            'ano' => $this->ano,
            'nome' => StringHelper::formatarNome($this->nome),
            'nome_urna' => StringHelper::formatarNome($this->nome_urna),

            // URL do endpoint de streaming da foto GLOBAL do candidato (store
            // candidato_fotos), pré-resolvida no controller; null quando não há.
            'foto_url' => $this->foto_url ?? null,
        ];
    }
}
