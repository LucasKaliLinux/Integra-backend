<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `status_anterior` deixou de ser usado: a suspensão administrativa agora
     * é o overlay `suspensao` (Fase B/A da refatoração da máquina de estados),
     * que nunca muta o `status` — não há mais "estado anterior" a guardar.
     */
    public function up(): void
    {
        Schema::table('gabinetes', function (Blueprint $table) {
            $table->dropColumn('status_anterior');
        });
    }

    public function down(): void
    {
        Schema::table('gabinetes', function (Blueprint $table) {
            $table->string('status_anterior')->nullable()->after('status');
        });
    }
};
