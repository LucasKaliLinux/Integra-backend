<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adiciona índice UNIQUE natural em `candidaturas`.
 *
 * A chave (ano, id_eleicao, sequencial) identifica uma candidatura de forma única
 * (0 duplicatas confirmadas no histórico de 41.522 linhas) e, crucialmente, suas
 * três colunas são SEMPRE preenchidas. NÃO incluímos `id_municipio` na chave
 * porque para deputado federal/estadual ele é NULL (unidade eleitoral estadual,
 * não é município IBGE — convenção histórica + FK fk_candidatura_municipio), e
 * NULLs em índice UNIQUE do MySQL são tratados como distintos, o que quebraria o
 * upsert idempotente. Serve para o `upsert` do importador TSE.
 */
return new class extends Migration
{
    private const TABLE = 'candidaturas';

    private const INDEX = 'uq_candidaturas_natural';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || $this->indexExists(self::INDEX)) {
            return;
        }

        DB::statement(
            'CREATE UNIQUE INDEX '.self::INDEX
            .' ON '.self::TABLE.' (ano, id_eleicao, sequencial)'
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! $this->indexExists(self::INDEX)) {
            return;
        }

        DB::statement('DROP INDEX '.self::INDEX.' ON '.self::TABLE);
    }

    private function indexExists(string $index): bool
    {
        $rows = DB::select(
            'SHOW INDEX FROM '.self::TABLE.' WHERE Key_name = ?',
            [$index]
        );

        return count($rows) > 0;
    }
};
