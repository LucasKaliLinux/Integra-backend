<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Local do compromisso: OU um órgão de governo (FK para a base GLOBAL
     * `orgaos_governo`, a mesma que as ações referenciam) OU a coluna `local`
     * em texto livre. Espelha o padrão responsavel_user_id/responsavel_nome.
     * A coluna `local` é mantida como fallback — sem backfill.
     */
    public function up(): void
    {
        Schema::table('compromissos', function (Blueprint $table) {
            $table->foreignId('orgao_governo_id')
                ->nullable()
                ->after('local')
                ->constrained('orgaos_governo')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('compromissos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('orgao_governo_id');
        });
    }
};
