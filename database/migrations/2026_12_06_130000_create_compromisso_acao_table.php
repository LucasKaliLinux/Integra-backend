<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pivô que vincula ações a um compromisso da agenda (base do briefing /
     * drawer). Espelha o padrão de `acao_lideranca`. O escopo por deputado é
     * garantido na aplicação (FormRequest valida que a ação pertence ao mesmo
     * deputado — mitigação de IDOR), não por FK no banco.
     */
    public function up(): void
    {
        Schema::create('compromisso_acao', function (Blueprint $table) {
            $table->id();
            $table->foreignId('compromisso_id')->constrained('compromissos')->cascadeOnDelete();
            $table->foreignId('acao_id')->constrained('acoes')->cascadeOnDelete();
            $table->timestamps();

            // Previne duplicatas
            $table->unique(['compromisso_id', 'acao_id']);

            // Índices de performance
            $table->index('compromisso_id');
            $table->index('acao_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compromisso_acao');
    }
};
