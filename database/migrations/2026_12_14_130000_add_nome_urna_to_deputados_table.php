<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deputados', function (Blueprint $table) {
            // Nome de urna do TSE (ex.: "Rogério Andrade"). Nullable: deputado sem
            // candidatura casada fica NULL e o matching do Radar cai no fallback
            // por `nome` (nome de cartório). 150 espelha o tamanho gravado em
            // candidaturas.nome_urna pelo TseImportService.
            $table->string('nome_urna', 150)->nullable()->after('nome');
        });
    }

    public function down(): void
    {
        Schema::table('deputados', function (Blueprint $table) {
            $table->dropColumn('nome_urna');
        });
    }
};
