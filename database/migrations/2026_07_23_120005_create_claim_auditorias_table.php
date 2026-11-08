<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Auditoria APPEND-ONLY de reivindicações de titularidade (claim) de um
     * gabinete/deputado. Guarda quem reivindicou, com qual IP/UA real, qual
     * título, qual plano, id da transação no Asaas e a decisão da revisão.
     * Serve para investigar apropriação fraudulenta de mandato.
     */
    public function up(): void
    {
        Schema::create('claim_auditorias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('gabinete_id')->constrained('gabinetes')->cascadeOnDelete();

            $table->string('titulo_reivindicado')->nullable();
            $table->string('plano');
            $table->string('ip', 45)->nullable();
            $table->text('user_agent')->nullable();

            $table->string('gateway_transaction_id')->nullable();

            // Sinais suspeitos que elevaram a revisão (ex.: múltiplos claims,
            // IP repetido). JSON livre para não travar o schema.
            $table->json('sinais')->nullable();

            $table->string('decisao')->nullable();
            $table->foreignId('revisor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decidido_em')->nullable();

            $table->timestamps();

            $table->index(['gabinete_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('claim_auditorias');
    }
};
