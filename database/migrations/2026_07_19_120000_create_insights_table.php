<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('insights', function (Blueprint $table) {
            $table->id();

            // Alvo polimórfico — pensado para escalar (municipal, regional,
            // deputado, comparativo). Hoje aponta para Municipio.
            $table->string('subject_type');
            $table->unsignedBigInteger('subject_id');

            // Dono lógico do insight: SEMPRE o deputado (gabinete inteiro),
            // NUNCA o usuário que gerou.
            $table->unsignedBigInteger('deputado_id');

            $table->string('escopo')->default('municipal');

            // Chave de cache/idempotência: sha256 do dossiê + observação.
            $table->string('hash_dossie', 64);

            $table->text('observacao_usuario')->nullable();

            // { dossie: {...}, ia: {...} } — dossiê determinístico enviado
            // à IA + saída estruturada retornada por ela.
            $table->json('payload');

            $table->enum('confiabilidade', ['alta', 'media', 'baixa'])->nullable();

            // Auditoria / reprodutibilidade.
            $table->string('modelo');
            $table->string('versao_prompt');
            $table->unsignedInteger('tokens_in')->nullable();
            $table->unsignedInteger('tokens_out')->nullable();
            $table->decimal('custo_usd', 10, 6)->nullable();

            $table->timestamp('generated_at');

            $table->timestamps();

            $table->foreign('deputado_id')
                ->references('id')
                ->on('deputados')
                ->onDelete('cascade');

            // Chave lógica de cache: (subject, deputado, hash).
            $table->index(
                ['subject_type', 'subject_id', 'deputado_id', 'hash_dossie'],
                'insights_cache_key_index'
            );
            $table->index(['deputado_id', 'subject_type', 'subject_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('insights');
    }
};
