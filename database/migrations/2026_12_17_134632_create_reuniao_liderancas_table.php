<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Histórico de reuniões com lideranças — validação de alinhamento (Item 3).
     * Registra cada encontro com data, tipo, resultado e observações.
     * Dados de negócio pertencem ao DEPUTADO (tenant).
     */
    public function up(): void
    {
        Schema::create('reuniao_liderancas', function (Blueprint $table) {
            $table->id();

            // Dono do dado (tenant) + quem criou (audit)
            $table->foreignId('deputado_id')->constrained('deputados')->cascadeOnDelete();
            $table->foreignId('lideranca_id')->constrained('liderancas')->cascadeOnDelete();

            // Data da reunião (retroativa, não futura)
            $table->date('data');

            // Tipo de contato
            $table->enum('tipo', ['reunião', 'ligação', 'encontro_informal', 'evento']);

            // Resultado do contato
            $table->enum('resultado', ['sucesso', 'aguardando', 'sem_resposta', 'neutro'])
                ->default('sucesso');

            // Observações livres
            $table->text('observacao')->nullable();

            $table->timestamps();

            // Índices para query rápida de ranking e histórico
            $table->index(['deputado_id', 'lideranca_id']);
            $table->index(['lideranca_id', 'data']);
            $table->index(['deputado_id', 'data']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reuniao_liderancas');
    }
};
