<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Motor de busca universal (/me/search): coluna desnormalizada `busca`
     * (texto já normalizado — minúsculo + sem acento) + índice FULLTEXT em cada
     * entidade pesquisável. A coluna é mantida por Observer (edição interativa)
     * e backfillada pelo comando `busca:reindex` (import e renomes de lookup).
     */
    private array $tabelas = ['acoes', 'liderancas', 'compromissos'];

    public function up(): void
    {
        foreach ($this->tabelas as $tabela) {
            Schema::table($tabela, function (Blueprint $table) {
                $table->mediumText('busca')->nullable();
                $table->fullText('busca');
            });
        }
    }

    public function down(): void
    {
        foreach ($this->tabelas as $tabela) {
            Schema::table($tabela, function (Blueprint $table) {
                $table->dropFullText(['busca']);
                $table->dropColumn('busca');
            });
        }
    }
};
