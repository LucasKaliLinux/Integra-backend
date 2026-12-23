<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CompromissoResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'titulo' => $this->titulo,
            'tipo' => $this->tipo,

            // Datas em ISO para o calendário do front parsear sem ambiguidade
            // (diferente do padrão d/m/Y do resto da API — aqui precisa ser
            // ordenável/parseável no cliente).
            'data' => $this->data?->format('Y-m-d'),
            'hora_inicio' => $this->hora_inicio
                ? substr($this->hora_inicio, 0, 5) // "HH:MM"
                : null,

            'status' => $this->status,
            'local' => $this->local,

            // Local do compromisso: órgão selecionado (FK) OU `local` texto livre.
            'orgao_governo_id' => $this->orgao_governo_id,
            'orgao' => $this->whenLoaded('orgao', fn () => $this->orgao ? [
                'id' => $this->orgao->id,
                'nome' => $this->orgao->nome,
                'sigla' => $this->orgao->sigla,
            ] : null),

            'municipio' => $this->whenLoaded('municipio', fn () => $this->municipio ? [
                'id_municipio' => $this->municipio->id_municipio,
                'nome' => $this->municipio->nome,
            ] : null),

            // Responsável: usuário do gabinete OU nome em texto livre.
            'responsavel_user_id' => $this->responsavel_user_id,
            'responsavel' => $this->whenLoaded('responsavel', fn () => $this->responsavel ? [
                'id' => $this->responsavel->id,
                'name' => $this->responsavel->name,
            ] : null),
            'responsavel_nome' => $this->responsavel_nome,

            'participantes' => $this->participantes ?? [],
            'observacao' => $this->observacao,

            // Ações vinculadas (briefing do drawer). Só presente quando a
            // relação foi carregada (show); o `index` omite o campo.
            'acoes' => $this->whenLoaded('acoes', fn () => $this->acoes->map(fn ($acao) => [
                'id' => $acao->id,
                'titulo' => $acao->titulo,
                'numero_sei' => $acao->numero_sei,
                'status' => $acao->status?->nome,
                'valor' => (float) $acao->valor,
                'orgao' => $acao->orgao?->sigla,
                'categoria' => $acao->categoriaInvestimento?->nome,
                'ano' => $acao->ano,
                'observacao' => $acao->observacao,
            ])),

            'created_at' => $this->created_at?->format('d/m/Y H:i'),
        ];
    }
}
