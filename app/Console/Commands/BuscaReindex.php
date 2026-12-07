<?php

namespace App\Console\Commands;

use App\Services\BuscaIndexador;
use Illuminate\Console\Command;

class BuscaReindex extends Command
{
    protected $signature = 'busca:reindex
        {--entidade= : Limita a uma entidade: acoes|liderancas|compromissos (padrão: todas)}
        {--deputado= : Limita a um deputado_id (padrão: todos)}';

    protected $description = 'Recompõe a coluna desnormalizada `busca` (ações, lideranças, compromissos) em lote — backfill e pós-import/renome de lookup.';

    public function handle(BuscaIndexador $indexador): int
    {
        $entidade = $this->option('entidade');
        $deputadoId = $this->option('deputado') !== null ? (int) $this->option('deputado') : null;

        $permitidas = ['acoes', 'liderancas', 'compromissos'];

        if ($entidade !== null && ! in_array($entidade, $permitidas, true)) {
            $this->error("Entidade inválida: {$entidade}. Use uma de: ".implode(', ', $permitidas).'.');

            return self::FAILURE;
        }

        $alvos = $entidade !== null ? [$entidade] : $permitidas;

        foreach ($alvos as $alvo) {
            $metodo = 'reindexar'.ucfirst($alvo);
            $total = $indexador->{$metodo}($deputadoId);
            $this->info("{$alvo}: {$total} registro(s) reindexado(s).");
        }

        return self::SUCCESS;
    }
}
