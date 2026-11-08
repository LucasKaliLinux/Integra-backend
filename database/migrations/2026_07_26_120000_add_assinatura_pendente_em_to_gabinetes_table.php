<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marca quando o gabinete ENTROU em assinatura_pendente. Preenchido no
     * branch PRO do escolherPlano; limpo ao sair (voltar/ativar). Base para o
     * job de limpeza de assinaturas abandonadas (escopo posterior).
     */
    public function up(): void
    {
        Schema::table('gabinetes', function (Blueprint $table) {
            $table->timestamp('assinatura_pendente_em')->nullable()->after('trial_ends_at');
        });
    }

    public function down(): void
    {
        Schema::table('gabinetes', function (Blueprint $table) {
            $table->dropColumn('assinatura_pendente_em');
        });
    }
};
