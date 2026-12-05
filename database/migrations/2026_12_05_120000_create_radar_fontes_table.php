<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Catálogo GLOBAL de veículos/feeds RSS do Radar de Notícias.
     * Não pertence a nenhum deputado — é compartilhado entre todos os gabinetes.
     */
    public function up(): void
    {
        Schema::create('radar_fontes', function (Blueprint $table) {
            $table->id();
            $table->string('nome');
            $table->string('url_site');
            // url_feed pode ser auto-descoberto na primeira coleta; por isso nullable.
            $table->string('url_feed', 600)->nullable();
            $table->string('dominio');
            $table->string('categoria')->nullable();
            $table->enum('abrangencia', ['municipal', 'regional', 'estadual', 'nacional'])->nullable();
            $table->boolean('ativo')->default(true);
            // block-list: fonte conhecida por ser ruim/abusiva, nunca é coletada.
            $table->boolean('bloqueada')->default(false);
            // Saúde da fonte: última coleta bem-sucedida e último erro observado.
            $table->timestamp('ultimo_sucesso_em')->nullable();
            $table->text('ultimo_erro')->nullable();
            $table->timestamps();

            $table->index(['ativo', 'bloqueada']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('radar_fontes');
    }
};
