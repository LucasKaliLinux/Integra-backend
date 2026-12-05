<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RadarFonteResource extends JsonResource
{
    /**
     * Shape da fonte do Radar para o painel super_admin.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nome' => $this->nome,
            'url_site' => $this->url_site,
            'url_feed' => $this->url_feed,
            'dominio' => $this->dominio,
            'categoria' => $this->categoria,
            'abrangencia' => $this->abrangencia,
            'ativo' => (bool) $this->ativo,
            'bloqueada' => (bool) $this->bloqueada,
            // Saúde da fonte (alimentada pela coleta).
            'ultimo_sucesso_em' => $this->ultimo_sucesso_em?->format('d/m/Y H:i'),
            'ultimo_erro' => $this->ultimo_erro,
            'noticias_count' => $this->whenCounted('noticias'),
            'created_at' => $this->created_at?->format('d/m/Y H:i'),
        ];
    }
}
