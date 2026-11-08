<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Idempotência de webhooks do Asaas. O event_id (`id` do evento no Asaas)
     * é UNIQUE: se o Asaas reentregar o mesmo evento, o insert falha e nós
     * ignoramos com segurança em vez de processar duas vezes.
     */
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('gateway')->default('asaas')->index();
            $table->string('event_id')->unique();
            $table->string('tipo')->nullable();
            $table->enum('status', ['recebido', 'processado', 'ignorado', 'falhou'])
                ->default('recebido')
                ->index();
            $table->json('payload')->nullable();
            $table->text('erro')->nullable();
            $table->timestamp('processado_em')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
