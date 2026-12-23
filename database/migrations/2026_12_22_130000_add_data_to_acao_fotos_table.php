<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Módulo "Trabalho": a foto da ação ganha a DATA DO EVENTO (distinta do
 * created_at, que é a data do UPLOAD). A galeria passa a ordenar/filtrar por
 * essa data.
 *
 * Índice: migra de ['deputado_id','created_at'] para ['deputado_id','data'] —
 * depois desta feature NENHUM consumidor ordena acao_fotos por created_at (a
 * galeria agregada e a relação Acao::fotos() passam a ordenar por `data`),
 * então o índice antigo é dropado sem perdas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('acao_fotos', function (Blueprint $table) {
            $table->date('data')->nullable()->after('legenda');
        });

        // Backfill: feature recente, volume baixo. A data do evento das fotos já
        // existentes assume a data do upload (DATE(created_at)).
        DB::statement('UPDATE acao_fotos SET data = DATE(created_at)');

        Schema::table('acao_fotos', function (Blueprint $table) {
            $table->index(['deputado_id', 'data']);
            $table->dropIndex(['deputado_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('acao_fotos', function (Blueprint $table) {
            $table->index(['deputado_id', 'created_at']);
            $table->dropIndex(['deputado_id', 'data']);
            $table->dropColumn('data');
        });
    }
};
