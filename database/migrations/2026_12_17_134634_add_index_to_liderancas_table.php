<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fase 0 — Agenda: índice para autocomplete de lideranças
     * por município. Melhora performance de queries tipo:
     * Lideranca::where('id_municipio', $x)->get()
     */
    public function up(): void
    {
        Schema::table('liderancas', function (Blueprint $table) {
            $table->index(['id_municipio'], 'idx_liderancas_municipio');
        });
    }

    public function down(): void
    {
        Schema::table('liderancas', function (Blueprint $table) {
            $table->dropIndex('idx_liderancas_municipio');
        });
    }
};
