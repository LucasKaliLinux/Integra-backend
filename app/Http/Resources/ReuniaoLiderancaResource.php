<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReuniaoLiderancaResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'lideranca' => $this->whenLoaded('lideranca', fn () => [
                'id' => $this->lideranca->id,
                'nome' => $this->lideranca->nome,
            ]),
            'data' => $this->data?->format('d/m/Y'),
            'tipo' => $this->tipo,
            'resultado' => $this->resultado,
            'observacao' => $this->observacao,
            'created_at' => $this->created_at?->format('d/m/Y H:i'),
        ];
    }
}
