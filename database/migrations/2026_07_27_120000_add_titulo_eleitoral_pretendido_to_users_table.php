<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pré-cadastro do onboarding: um usuário não verificado (deputado_id null)
     * guarda AQUI o título que pretende reivindicar. O Deputado + Gabinete só
     * são materializados na verificação do e-mail (invariante 1:1). Imutável
     * após o cadastro — nenhum caminho de escrita expõe esta coluna.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('titulo_eleitoral_pretendido')->nullable()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('titulo_eleitoral_pretendido');
        });
    }
};
