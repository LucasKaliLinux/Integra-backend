<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Caminho da foto da liderança no disco PRIVADO ('local'). Nunca é exposto cru:
 * a ficha recebe apenas `foto_url` (endpoint autorizado de streaming). Fica FORA
 * do $fillable de Lideranca de propósito — é gravado explicitamente pelo
 * controller/serviço de importação, nunca por mass assignment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('liderancas', function (Blueprint $table) {
            if (! Schema::hasColumn('liderancas', 'foto_path')) {
                $table->string('foto_path')->nullable()->after('observacao');
            }
        });
    }

    public function down(): void
    {
        Schema::table('liderancas', function (Blueprint $table) {
            if (Schema::hasColumn('liderancas', 'foto_path')) {
                $table->dropColumn('foto_path');
            }
        });
    }
};
