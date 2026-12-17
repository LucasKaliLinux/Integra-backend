<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cria a tabela de municipios com o schema básico. Esta tabela normalmente é
     * populada pela importação TSE em produção; para testes, é criada vazia.
     */
    public function up(): void
    {
        Schema::create('municipios', function (Blueprint $table) {
            $table->integer('id_municipio')->primary(); // Código IBGE
            $table->string('nome');
            $table->integer('populacao')->nullable();
            $table->unsignedTinyInteger('emancipacao_dia')->nullable();
            $table->unsignedTinyInteger('emancipacao_mes')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('municipios');
    }
};
