<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Palavras-chave do deputado para o Radar (ex.: apelido, projeto, bandeira).
     * Pode ficar vazia no MVP — matching por nome + município já funciona.
     */
    public function up(): void
    {
        Schema::create('deputado_termos_radar', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deputado_id')->constrained('deputados')->cascadeOnDelete();
            $table->string('termo');
            $table->timestamps();

            $table->unique(['deputado_id', 'termo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deputado_termos_radar');
    }
};
