<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Registro de aceite de termos. APPEND-ONLY: o app nunca faz update/delete;
     * cada nova versão de termo gera um novo aceite. É prova jurídica do consentimento.
     */
    public function up(): void
    {
        Schema::create('aceites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('termo_id')->constrained('termos')->cascadeOnDelete();
            $table->timestamp('aceito_em');

            // IP real capturado APÓS o TrustProxies estar configurado (C1).
            $table->string('ip', 45)->nullable();
            $table->text('user_agent')->nullable();

            $table->timestamps();

            $table->index(['user_id', 'termo_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aceites');
    }
};
