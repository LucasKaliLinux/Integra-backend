<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ajusta a precisão de `pontuacao` de decimal(3,2) (máx. 9.99) para
     * decimal(4,2) (máx. 99.99), pois o score pode atingir 10.00.
     *
     * `nullable()` é preservado de propósito: o change nativo do Laravel 12
     * reverteria o atributo se omitido, tornando a coluna NOT NULL.
     */
    public function up(): void
    {
        Schema::table('liderancas', function (Blueprint $table) {
            $table->decimal('pontuacao', 4, 2)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('liderancas', function (Blueprint $table) {
            $table->decimal('pontuacao', 3, 2)->nullable()->change();
        });
    }
};
