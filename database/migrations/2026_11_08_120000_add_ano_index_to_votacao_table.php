<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adiciona um índice simples em `votacao.ano`.
 *
 * A tabela `votacao` é uma tabela de referência externa (TSE), criada à mão,
 * sem migration de criação. Os índices existentes só têm `ano` como coluna
 * NÃO-líder de índices compostos, então um `DELETE FROM votacao WHERE ano = ?`
 * (usado pelo importador para idempotência por escopo de ano) não consegue
 * aproveitá-los. Este índice serve exatamente esse DELETE por ano.
 */
return new class extends Migration
{
    private const TABLE = 'votacao';

    private const INDEX = 'idx_votacao_ano';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || $this->indexExists(self::INDEX)) {
            return;
        }

        DB::statement('CREATE INDEX '.self::INDEX.' ON '.self::TABLE.' (ano)');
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
