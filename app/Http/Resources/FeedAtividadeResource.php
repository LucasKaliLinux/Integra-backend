<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FeedAtividadeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,

            // Ator: null => "Usuário removido" (o front monta o rótulo).
            'ator' => $this->ator ? [
                'id' => $this->ator->id,
                'nome' => $this->ator->name,
            ] : null,

            // O backend é dono do verbo e do rótulo; o front monta a frase e o
            // link (por alvo.tipo).
            'verbo' => $this->verbo,
            'alvo' => [
                'tipo' => $this->alvo_tipo,
                'id' => $this->alvo_id,
                'rotulo' => $this->alvo_rotulo,
            ],
            'contexto' => $this->contexto,

            // ISO 8601 para o front montar o tempo relativo ("há 2h"); label
            // pronta como conveniência.
            'created_at' => $this->created_at?->toIso8601String(),
            'created_at_label' => $this->created_at?->format('d/m/Y H:i'),
        ];
    }
}
