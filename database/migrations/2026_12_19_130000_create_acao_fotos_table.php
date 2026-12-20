<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Galeria de fotos da seção "Trabalho" — fotos vinculadas a ações.
 *
 * Dados de negócio pertencem ao DEPUTADO (tenant): `deputado_id` é
 * DESNORMALIZADO (copiado de acao->deputado_id no insert) para que a galeria
 * agregada (/me/trabalho/fotos) filtre por tenant sem join obrigatório.
 *
 * Os arquivos ficam em disco PRIVADO ('local', dir `acoes/fotos`); `foto_path`
 * nunca é exposto cru — a entrega é via URL assinada temporária.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('acao_fotos', function (Blueprint $table) {
            $table->id();

            // Ação dona da foto (NOT NULL). Cascade apaga as linhas junto com a
            // ação — a limpeza dos ARQUIVOS é tratada no evento deleting (model).
            $table->foreignId('acao_id')->constrained('acoes')->cascadeOnDelete();

            // Tenant desnormalizado (copiado de acao->deputado_id no insert).
            $table->foreignId('deputado_id')->constrained('deputados')->cascadeOnDelete();

            // Caminho no disco privado ('local'): acoes/fotos/{uuid}.jpg
            $table->string('foto_path');

            // Legenda opcional (salva no blur pelo front).
            $table->string('legenda')->nullable();

            // Reservado para ordenação manual futura — NÃO usado ainda
            // (a ordenação atual é cronológica por created_at).
            $table->unsignedInteger('ordem')->nullable();

            // Autoria (quem subiu). nullOnDelete: preserva a foto se o user sair.
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            // Listagem por ação (/acoes/{id}/fotos).
            $table->index('acao_id');
            // Galeria agregada paginada por tenant, ordenada por data.
            $table->index(['deputado_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acao_fotos');
    }
};
