<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('municipios', function (Blueprint $table) {
            $table->unsignedTinyInteger('emancipacao_dia')->nullable()->after('populacao');
            $table->unsignedTinyInteger('emancipacao_mes')->nullable()->after('emancipacao_dia');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('municipios', function (Blueprint $table) {
            $table->dropColumn(['emancipacao_dia', 'emancipacao_mes']);
        });
    }
};
