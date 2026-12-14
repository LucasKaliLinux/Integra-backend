<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Política regional da Bahia: notícia de fonte local/regional/estadual que
     * contém palavra política forte, MESMO sem citar um deputado. Propriedade do
     * artigo GLOBAL (não gera relevância por gabinete) — a flag entra no feed de
     * todos os gabinetes da BA, misturada às citações.
     */
    public function up(): void
    {
        Schema::table('noticias', function (Blueprint $table) {
            $table->boolean('eh_politica_regional')->default(false)->after('categoria');
            // Feed regional: filtra por flag e ordena/corta por data.
            $table->index(['eh_politica_regional', 'publicado_em'], 'noticias_regional_publicado_idx');
        });
    }

    public function down(): void
    {
        Schema::table('noticias', function (Blueprint $table) {
            $table->dropIndex('noticias_regional_publicado_idx');
            $table->dropColumn('eh_politica_regional');
        });
    }
};
