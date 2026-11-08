<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gabinetes', function (Blueprint $table) {
            $table->id();

            // 1:1 com deputado. UNIQUE garante que dois "claims" concorrentes ao
            // mesmo título não criem dois gabinetes (o segundo cai em "solicitar
            // acesso" em vez de estourar 500).
            $table->foreignId('deputado_id')
                ->unique()
                ->constrained('deputados')
                ->cascadeOnDelete();

            $table->enum('status', [
                'pendente_verificacao_email',
                'email_verificado',
                'pendente_aprovacao_trial',
                'reprovado_trial',
                'trial',
                'trial_expirado',
                'assinatura_pendente',
                'ativo',
                'inadimplente',
                'suspenso',
                'suspenso_revisao',
                'cancelado',
            ])->index();

            $table->enum('plano', ['trial', 'pro', 'cortesia'])->index();

            $table->timestamp('trial_ends_at')->nullable();

            // Revisão administrativa (antifraude), ortogonal ao status.
            $table->enum('revisao_interna', [
                'nao_aplicavel',
                'pendente',
                'aprovada',
                'reprovada',
            ])->default('nao_aplicavel')->index();

            // Espelho do Asaas (fonte da verdade do pagamento é o gateway).
            $table->string('gateway_customer_id')->nullable();
            $table->string('gateway_subscription_id')->nullable();

            // Quem (super_admin) aprovou o trial e quando.
            $table->foreignId('aprovado_por')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('aprovado_em')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gabinetes');
    }
};
