<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marca DEFINITIVAMENTE que este gabinete já consumiu o período de
     * demonstração (trial). Trial é one-shot por gabinete (= por deputado, 1:1):
     * uma vez setado (na aprovação do trial), NUNCA é limpo. Campo dedicado e
     * inequívoco — não reutilizamos trial_ends_at como sinal (que pode ser
     * ambíguo/limpável). Mais tempo grátis só via plano `cortesia` manual.
     */
    public function up(): void
    {
        Schema::table('gabinetes', function (Blueprint $table) {
            $table->timestamp('trial_concedido_em')->nullable()->after('trial_ends_at');
        });
    }

    public function down(): void
    {
        Schema::table('gabinetes', function (Blueprint $table) {
            $table->dropColumn('trial_concedido_em');
        });
    }
};
