<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Suporte a solicitante PÚBLICO (sem conta): user_id passa a ser nullable e
     * guardamos nome/email do solicitante. Ao aprovar, a conta é gerada e o
     * user_id é preenchido.
     */
    public function up(): void
    {
        Schema::table('solicitacoes_acesso', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });

        Schema::table('solicitacoes_acesso', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->string('nome')->nullable()->after('user_id');
            $table->string('email')->nullable()->after('nome');

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();

            // Anti-spam do fluxo público: (email, gabinete).
            $table->index(['email', 'gabinete_id']);
        });
    }

    public function down(): void
    {
        Schema::table('solicitacoes_acesso', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropIndex(['email', 'gabinete_id']);
        });

        Schema::table('solicitacoes_acesso', function (Blueprint $table) {
            $table->dropColumn(['nome', 'email']);
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
