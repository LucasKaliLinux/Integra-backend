<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ponte artigo <-> deputado: por que esta notícia é relevante para este
     * gabinete. Escopo SEMPRE por deputado_id (nunca por user).
     */
    public function up(): void
    {
        Schema::create('noticia_relevancias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('noticia_id')->constrained('noticias')->cascadeOnDelete();
            $table->foreignId('deputado_id')->constrained('deputados')->cascadeOnDelete();
            $table->enum('tipo_match', ['nome', 'municipio', 'palavra_chave']);
            $table->string('termo');
            $table->unsignedInteger('score')->default(0);
            $table->enum('status', ['auto', 'confirmada', 'descartada'])->default('auto');
            // Denormalizado da notícia para listagem/contagem barata por deputado.
            $table->timestamp('publicado_em')->nullable();
            $table->timestamps();

            // Uma relevância por (notícia, deputado, tipo de match).
            $table->unique(['noticia_id', 'deputado_id', 'tipo_match']);
            // Listagem do painel: notícias do deputado por data.
            $table->index(['deputado_id', 'publicado_em']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('noticia_relevancias');
    }
};
