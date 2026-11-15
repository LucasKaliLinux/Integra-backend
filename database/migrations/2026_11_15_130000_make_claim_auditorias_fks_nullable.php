<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Preserva o tombstone antifraude ao HARD-deletar um Deputado.
 *
 * `claim_auditorias` é APPEND-ONLY de propósito (investiga apropriação
 * fraudulenta de mandato). Com `user_id`/`gabinete_id` NOT NULL +
 * cascadeOnDelete, o hard delete do deputado (que cascateia users e gabinete)
 * APAGARIA a auditoria. Tornando ambas as FKs nullable + nullOnDelete, as
 * colunas planas (titulo_reivindicado, ip, user_agent, sinais, decisao,
 * decidido_em) sobrevivem como tombstone, com os ids zerados.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claim_auditorias', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropForeign(['gabinete_id']);
        });

        Schema::table('claim_auditorias', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->change();
            $table->foreignId('gabinete_id')->nullable()->change();
        });

        Schema::table('claim_auditorias', function (Blueprint $table) {
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('gabinete_id')->references('id')->on('gabinetes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        // Coerente com o estado original (NOT NULL + cascade). Falha se já
        // houver tombstones com ids nulos — esperado, pois o rollback só é
        // seguro antes de qualquer exclusão de deputado.
        Schema::table('claim_auditorias', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropForeign(['gabinete_id']);
        });

        Schema::table('claim_auditorias', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable(false)->change();
            $table->foreignId('gabinete_id')->nullable(false)->change();
        });

        Schema::table('claim_auditorias', function (Blueprint $table) {
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('gabinete_id')->references('id')->on('gabinetes')->cascadeOnDelete();
        });
    }
};
