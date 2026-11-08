<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Encolhe o enum `status`: remove os cases materializados só como
     * suspensão (`suspenso`, `suspenso_admin`, `suspenso_revisao` — agora
     * representados pelo overlay `suspensao`, migrado na Fase A) e
     * `pendente_verificacao_email` (nunca chegou a ser persistido — o
     * Gabinete só é criado a partir de `email_verificado` no fluxo de
     * onboarding; ver ContaFactory). A Fase A já confirmou (via query) que
     * não há linhas residuais nesses estados antes desta migration rodar.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE gabinetes MODIFY status ENUM(
            'email_verificado','pendente_aprovacao_trial','reprovado_trial',
            'trial','trial_expirado','assinatura_pendente','ativo',
            'inadimplente','cancelado'
        ) NOT NULL");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE gabinetes MODIFY status ENUM(
            'pendente_verificacao_email','email_verificado','pendente_aprovacao_trial',
            'reprovado_trial','trial','trial_expirado','assinatura_pendente','ativo',
            'inadimplente','suspenso','suspenso_admin','suspenso_revisao','cancelado'
        ) NOT NULL");
    }
};
