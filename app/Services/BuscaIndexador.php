<?php

namespace App\Services;

use App\Models\Acao;
use App\Models\Compromisso;
use App\Models\Lideranca;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * (Re)computa a coluna desnormalizada `busca` das entidades pesquisáveis em
 * lote. Usado pelo comando `busca:reindex` (backfill / pós-renome de lookup) e
 * pelo import de planilha (que grava com query builder cru e não dispara o
 * Observer que mantém a coluna nas edições interativas).
 *
 * Grava com `DB::table(...)->update(...)` de propósito: NÃO re-dispara os
 * observers nem mexe em `updated_at`.
 */
class BuscaIndexador
{
    public function reindexarAcoes(?int $deputadoId = null): int
    {
        return $this->reindexar(
            Acao::query(),
            'acoes',
            ['orgao', 'categoriaInvestimento', 'tipoAcao', 'status', 'municipio', 'fotos', 'fotos.participantes'],
            $deputadoId,
        );
    }

    public function reindexarLiderancas(?int $deputadoId = null): int
    {
        return $this->reindexar(
            Lideranca::query(),
            'liderancas',
            ['municipio', 'classificacao', 'funcao'],
            $deputadoId,
        );
    }

    public function reindexarCompromissos(?int $deputadoId = null): int
    {
        return $this->reindexar(
            Compromisso::query(),
            'compromissos',
            ['municipio'],
            $deputadoId,
        );
    }

    /**
     * @param  array<int, string>  $relacoes
     */
    private function reindexar(Builder $query, string $tabela, array $relacoes, ?int $deputadoId): int
    {
        if ($deputadoId !== null) {
            $query->where('deputado_id', $deputadoId);
        }

        $total = 0;

        $query->with($relacoes)->chunkById(500, function ($modelos) use (&$total, $tabela) {
            foreach ($modelos as $modelo) {
                DB::table($tabela)
                    ->where('id', $modelo->getKey())
                    ->update(['busca' => $modelo->montarTextoBusca()]);

                $total++;
            }
        });

        return $total;
    }
}
