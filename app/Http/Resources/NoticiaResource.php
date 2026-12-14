<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class NoticiaResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // relevancias já vem filtrada pelo deputado do usuário e ordenada por score.
        $relevancia = $this->whenLoaded('relevancias')->first();

        return [
            'id' => $this->id,
            'titulo' => $this->titulo,
            'resumo' => $this->resumo,
            'url' => $this->url_canonica,
            'imagem_url' => $this->imagem_url,
            'categoria' => $this->categoria,
            'fonte' => [
                'nome' => $this->fonte_nome,
                'dominio' => $this->fonte_dominio,
            ],
            'relevancia' => $relevancia ? [
                'tipo' => $relevancia->tipo_match,
                'termo' => $relevancia->termo,
            ] : null,
            // Flag GLOBAL do artigo (política regional da BA). NÃO sintetiza uma
            // relevância falsa — `relevancia` continua sendo o contrato honesto
            // por deputado (null quando a notícia não cita o gabinete).
            'eh_politica_regional' => (bool) $this->eh_politica_regional,
            'publicado_em' => $this->publicado_em?->format('d/m/Y H:i'),
        ];
    }
}
