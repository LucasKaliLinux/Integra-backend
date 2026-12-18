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
        Schema::table('liderancas', function (Blueprint $table) {
            $table->decimal('pontuacao', 3, 2)->nullable()->after('observacao');
            $table->tinyInteger('nivel_atividade')->nullable()->min(0)->max(3)->after('pontuacao');
            $table->json('subnotas_json')->nullable()->after('nivel_atividade');
            $table->timestamp('updated_engajamento_at')->nullable()->after('subnotas_json');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('liderancas', function (Blueprint $table) {
            $table->dropColumn(['pontuacao', 'nivel_atividade', 'subnotas_json', 'updated_engajamento_at']);
        });
    }
};
