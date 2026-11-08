<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('termos', function (Blueprint $table) {
            $table->id();
            $table->string('versao')->unique();
            $table->longText('conteudo')->nullable();
            $table->string('arquivo_url')->nullable();
            $table->timestamp('publicado_em')->nullable();

            // Apenas um termo vigente por vez (garantido no app, não no schema,
            // porque um índice único parcial não é portável no MySQL).
            $table->boolean('vigente')->default(false)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('termos');
    }
};
