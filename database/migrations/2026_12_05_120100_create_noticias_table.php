<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Artigos GLOBAIS. Uma notícia é armazenada UMA vez (não duplica por
     * gabinete); a relevância por deputado vive em `noticia_relevancias`.
     */
    public function up(): void
    {
        Schema::create('noticias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('radar_fonte_id')->constrained('radar_fontes')->cascadeOnDelete();
            $table->string('titulo');
            $table->text('resumo')->nullable();
            // Chave de dedupe. 600 chars cabe no limite de índice do InnoDB/utf8mb4.
            $table->string('url_canonica', 600)->unique();
            $table->string('fonte_nome');
            $table->string('fonte_dominio');
            // Hotlink da imagem do veículo (nunca re-hospedada). NULL => front usa
            // imagem genérica por `categoria`.
            $table->string('imagem_url', 600)->nullable();
            $table->string('categoria')->nullable();
            $table->timestamp('publicado_em')->nullable();
            $table->timestamps();

            $table->index('publicado_em');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('noticias');
    }
};
