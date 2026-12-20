<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LiderancaResource extends JsonResource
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
            'nome' => $this->nome,
            'telefone' => $this->telefone,
            'instagram' => $this->instagram,
            'data_nascimento' => $this->data_nascimento,
            'observacao' => $this->observacao,

            // Conceito canônico de "liderança política": classificacao.slug === 'politica'.
            // Flag única consumida pelo frontend (hint/label/bloqueio de edição) e espelha
            // o predicado Lideranca::isPolitica() usado no lock do update(). Sempre presente.
            'is_politica' => (bool) $this->isPolitica(),

            // Endpoint autorizado de streaming (disco privado) — nunca o path cru.
            // `?v=` quebra cache quando a foto é trocada. Null quando não há foto.
            'foto_url' => $this->foto_path
                ? '/liderancas/'.$this->id.'/foto?v='.(optional($this->updated_at)->timestamp ?? 0)
                : null,

            // Bloco eleitoral: array para lideranças políticas (enriquecido pelo
            // EleicaoLiderancaService no show/index/update), null para manuais.
            'eleicao' => $this->eleicao,

            'municipio' => $this->whenLoaded('municipio', function () {
                return [
                    'id_municipio' => $this->municipio->id_municipio,
                    'nome' => $this->municipio->nome,
                ];
            }),

            'classificacao' => $this->whenLoaded('classificacao', function () {
                return [
                    'id' => $this->classificacao->id,
                    'nome' => $this->classificacao->nome,
                    'slug' => $this->classificacao->slug,
                ];
            }),

            'funcao' => $this->whenLoaded('funcao', function () {
                return [
                    'id' => $this->funcao->id,
                    'nome' => $this->funcao->nome,
                    'slug' => $this->funcao->slug,
                ];
            }),

            'engajamento' => $this->when(
                isset($this->engajamento),
                fn () => $this->engajamento
            ),

            // Ações solicitadas pela liderança (presente só no show / ficha lateral).
            'acoes' => $this->whenLoaded('acoes', fn () => $this->acoes->map(fn ($acao) => [
                'id' => $acao->id,
                'titulo' => $acao->titulo,
                'numero_sei' => $acao->numero_sei,
                'valor' => (float) $acao->valor,
                'ano' => $acao->ano,
                'status' => $acao->status->nome ?? null,
                'municipio' => $acao->municipio->nome ?? null,
            ])),
        ];
    }
}
