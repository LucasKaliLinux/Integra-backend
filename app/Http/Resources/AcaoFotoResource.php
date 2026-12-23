<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

class AcaoFotoResource extends JsonResource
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

            // URL ASSINADA temporária (60 min) para a imagem no disco PRIVADO.
            // Gerada SOMENTE aqui, a partir de fotos que já saíram de uma query
            // escopada por deputado_id → sem IDOR na geração. O `{foto}` faz parte
            // da URL assinada (não dá para trocar o id sem quebrar a assinatura);
            // `d` embute o dono esperado e o handler revalida (cinto e suspensório
            // — ver AcaoFotoController::arquivo). Absoluta de propósito: vai direto
            // num <img src> (sem bearer).
            'url' => URL::temporarySignedRoute(
                'trabalho.foto.arquivo',
                now()->addMinutes(60),
                ['foto' => $this->id, 'd' => $this->deputado_id],
            ),

            'legenda' => $this->legenda,
            // Data DO EVENTO (dimensão da galeria); created_at é a data do upload.
            'data' => optional($this->data)->format('d/m/Y'),
            'created_at' => optional($this->created_at)->format('d/m/Y'),

            // Autoria no padrão {id, nome}; null quando o autor foi removido.
            'autor' => $this->autor
                ? ['id' => $this->autor->id, 'nome' => $this->autor->name]
                : null,

            // Participantes da foto (quem aparece). Campo ADITIVO: só sai quando a
            // relação é eager-loaded. `lideranca_id` null = participante
            // desconhecido pelo sistema; `nome` é sempre o rótulo/snapshot.
            'participantes' => $this->whenLoaded('participantes', fn () => $this->participantes
                ->map(fn ($p) => [
                    'id' => $p->id,
                    'nome' => $p->nome,
                    'lideranca_id' => $p->lideranca_id,
                ])
                ->values()),

            // Presentes APENAS na galeria agregada (/me/trabalho/fotos), onde a
            // relação `acao` (e seu município) é eager-loaded.
            'acao' => $this->whenLoaded('acao', fn () => [
                'id' => $this->acao->id,
                'titulo' => $this->acao->titulo,
            ]),
            'municipio' => $this->whenLoaded('acao', fn () => $this->acao->municipio
                ? ['id' => $this->acao->municipio->id_municipio, 'nome' => $this->acao->municipio->nome]
                : null),
        ];
    }
}
