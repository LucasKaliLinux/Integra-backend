<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Suspensão administrativa: novo estado `suspenso_admin` (distinto de
     * `suspenso` de billing e `suspenso_revisao` de fraude) + `status_anterior`
     * para restaurar o estado exato ao reativar.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE gabinetes MODIFY status ENUM(
            'pendente_verificacao_email','email_verificado','pendente_aprovacao_trial',
            'reprovado_trial','trial','trial_expirado','assinatura_pendente','ativo',
            'inadimplente','suspenso','suspenso_admin','suspenso_revisao','cancelado'
        ) NOT NULL");

        Schema::table('gabinetes', function (Blueprint $table) {
            // Guarda o estado anterior no momento de uma suspensão administrativa,
            // para restaurar ao reativar (trial→trial, inadimplente→inadimplente).
            $table->string('status_anterior')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('gabinetes', function (Blueprint $table) {
            $table->dropColumn('status_anterior');
        });

        DB::statement("ALTER TABLE gabinetes MODIFY status ENUM(
            'pendente_verificacao_email','email_verificado','pendente_aprovacao_trial',
            'reprovado_trial','trial','trial_expirado','assinatura_pendente','ativo',
            'inadimplente','suspenso','suspenso_revisao','cancelado'
        ) NOT NULL");
    }
};
