<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Enriquece lideranças com o bloco eleitoral (`eleicao`) usado na ficha.
 *
 * Para lideranças POLÍTICAS (que têm vínculo em `liderancas_politicas`), junta
 * `candidaturas` (partido, nome de urna) e `votacao` (votos) pela chave natural
 * `sequencial_candidato` + `ano`. Para lideranças MANUAIS, `eleicao` = null.
 *
 * Opera em LOTE sobre uma coleção (2 queries no total, independente do tamanho)
 * — evita N+1 tanto no `show` quanto no `index` paginado.
 *
 * Pré-requisito: a relação `politica` já deve estar eager-loaded nas lideranças.
 */
class EleicaoLiderancaService
{
    public function anexar(Collection $liderancas): void
    {
        if ($liderancas->isEmpty()) {
            return;
        }

        $politicas = $liderancas->filter(
            fn ($l) => $l->relationLoaded('politica') && $l->politica !== null
        );

        // Lideranças manuais (ou sem vínculo): eleicao explicitamente null.
        if ($politicas->isEmpty()) {
            $liderancas->each(fn ($l) => $l->eleicao = null);

            return;
        }

        $sequenciais = $politicas
            ->map(fn ($l) => (string) $l->politica->sequencial_candidato)
            ->unique()
            ->values()
            ->all();

        $anos = $politicas
            ->map(fn ($l) => (int) $l->politica->ano)
            ->unique()
            ->values()
            ->all();

        // candidaturas: partido + nome de urna (chave natural ano+sequencial).
        $candidaturas = DB::table('candidaturas')
            ->whereIn('ano', $anos)
            ->whereIn('sequencial', $sequenciais)
            ->get(['ano', 'sequencial', 'sigla_partido', 'nome_urna'])
            ->keyBy(fn ($r) => ((int) $r->ano).':'.$r->sequencial);

        // votacao: votos do candidato (MAX cobre o 2º turno de prefeito).
        $votacao = DB::table('votacao')
            ->whereIn('ano', $anos)
            ->whereIn('sequencial_candidato', $sequenciais)
            ->groupBy('ano', 'sequencial_candidato')
            ->get([
                'ano',
                'sequencial_candidato',
                DB::raw('MAX(votos) as votos'),
            ])
            ->keyBy(fn ($r) => ((int) $r->ano).':'.$r->sequencial_candidato);

        foreach ($liderancas as $lideranca) {
            if (! $lideranca->relationLoaded('politica') || $lideranca->politica === null) {
                $lideranca->eleicao = null;

                continue;
            }

            $ano = (int) $lideranca->politica->ano;
            $sequencial = (string) $lideranca->politica->sequencial_candidato;
            $chave = $ano.':'.$sequencial;

            $candidatura = $candidaturas->get($chave);
            $votos = $votacao->get($chave);

            $lideranca->eleicao = [
                'ano' => $ano,
                'partido' => $candidatura->sigla_partido ?? null,
                'nome_urna' => $candidatura->nome_urna ?? null,
                'votos' => $votos !== null ? (int) $votos->votos : null,
                // `resultado` já vem normalizado em liderancas_politicas ('eleito'/'nao_eleito').
                'resultado' => $lideranca->politica->resultado ?? null,
            ];
        }
    }
}
