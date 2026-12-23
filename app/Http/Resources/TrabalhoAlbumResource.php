<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

/**
 * Álbum da seção "Trabalho": uma AÇÃO com suas fotos agregadas
 * (GET /me/trabalho/albuns). O recurso embrulha uma `Acao` enriquecida pelo
 * controller com `total_fotos` (withCount), `capa_foto_id` (subconsulta) e os
 * atributos `card_participantes`/`card_participantes_total` (agregação distinta).
 */
class TrabalhoAlbumResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'acao' => [
                'id' => $this->id,
                'titulo' => $this->titulo,
            ],

            'municipio' => $this->municipio
                ? ['id' => $this->municipio->id_municipio, 'nome' => $this->municipio->nome]
                : null,

            'total_fotos' => (int) $this->total_fotos,

            // Capa = foto de maior `data` (desempate id desc), resolvida por
            // subconsulta no controller. URL ASSINADA temporária como as demais
            // fotos; `d` embute o dono (o álbum já saiu escopado por deputado_id).
            'capa' => $this->capa_foto_id
                ? [
                    'url' => URL::temporarySignedRoute(
                        'trabalho.foto.arquivo',
                        now()->addMinutes(60),
                        ['foto' => $this->capa_foto_id, 'd' => $this->deputado_id],
                    ),
                ]
                : null,

            // Até 4 participantes DISTINTOS agregados de todas as fotos da ação,
            // + total distinto (para o "+N" do card). `lideranca_id` null =
            // participante desconhecido pelo sistema.
            'participantes' => $this->card_participantes ?? [],
            'participantes_total' => (int) ($this->card_participantes_total ?? 0),
        ];
    }
}
