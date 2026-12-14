<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Distingue o tipo do termo do Radar: 'nome' (apelido/nome de urna do
     * deputado → casa como citação ao NOME, conta na linha-resumo) de 'tema'
     * (bandeira/projeto → casa como "Tema de interesse"). Padrão 'tema' preserva
     * o comportamento anterior dos termos já cadastrados.
     */
    public function up(): void
    {
        Schema::table('deputado_termos_radar', function (Blueprint $table) {
            $table->string('tipo', 20)->default('tema')->after('termo');
        });
    }

    public function down(): void
    {
        Schema::table('deputado_termos_radar', function (Blueprint $table) {
            $table->dropColumn('tipo');
        });
    }
};
