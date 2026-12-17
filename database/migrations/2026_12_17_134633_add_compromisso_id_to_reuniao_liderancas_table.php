<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fase 0 — Agenda: vincula reunião com liderança a um compromisso agendado.
     * Permite rastreabilidade: qual compromisso gerou qual reunião registrada.
     * Inicialmente nullable; será preenchido pelo Observer ao criar reuniões.
     * Índice único evita registrar a mesma reunião 2x para o mesmo compromisso.
     */
    public function up(): void
    {
        Schema::table('reuniao_liderancas', function (Blueprint $table) {
            $table->foreignId('compromisso_id')
                ->nullable()
                ->constrained('compromissos')
                ->cascadeOnDelete()
                ->after('lideranca_id');

            // Evita duplicata: um compromisso + uma liderança = no máximo 1 reunião
            $table->unique(['deputado_id', 'compromisso_id', 'lideranca_id']);
        });
    }

    public function down(): void
    {
        Schema::table('reuniao_liderancas', function (Blueprint $table) {
            $table->dropUnique(['deputado_id', 'compromisso_id', 'lideranca_id']);
            $table->dropForeign(['compromisso_id']);
            $table->dropColumn('compromisso_id');
        });
    }
};
