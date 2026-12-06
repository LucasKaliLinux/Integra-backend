<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Feed de atividade da equipe (Sala de Situação).
     *
     * Fonte DEDICADA e append-only, escrita EXPLICITAMENTE pelos controllers no
     * momento da ação (captura o ator honesto via auth()->id()). NÃO se confunde
     * com `atividade_logs` (telemetria despersonalizada do super_admin) nem com
     * Model Observers (o `AcaoObserver` roda dentro do job de import e inundaria
     * o feed). Por ser append-only, a tabela NÃO tem `updated_at`.
     */
    public function up(): void
    {
        Schema::create('feed_atividades', function (Blueprint $table) {
            $table->id();

            // Dono do dado (tenant) + ator (quem fez a ação). Ator pode ser
            // removido depois (nullOnDelete) sem apagar o histórico do feed.
            $table->foreignId('deputado_id')->constrained('deputados')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->enum('verbo', ['criar', 'editar', 'status', 'excluir']);
            $table->enum('alvo_tipo', ['acao', 'lideranca', 'compromisso']);
            $table->unsignedBigInteger('alvo_id')->nullable();

            // Snapshot do título/nome no momento — o alvo pode ser excluído depois.
            $table->string('alvo_rotulo');

            // Contexto extra (ex.: {"status_nome":"Concluído"}, {"municipio_nome":...}).
            $table->json('contexto')->nullable();

            // Append-only: SÓ created_at (sem updated_at — ver Model::UPDATED_AT).
            $table->timestamp('created_at')->nullable();

            // Leitura do feed é sempre por deputado, ordenada por data desc.
            $table->index(['deputado_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feed_atividades');
    }
};
