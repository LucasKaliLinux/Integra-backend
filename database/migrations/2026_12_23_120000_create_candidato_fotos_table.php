<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Store GLOBAL de fotos de candidatos do TSE, por candidato (não por gabinete).
 *
 * A foto é um dado PÚBLICO da base eleitoral: vale para todos os deputados. A
 * chave natural é a candidatura — `sequencial_candidato` + `ano` (= SQ_CANDIDATO
 * da urna). A `Lideranca` política herda a foto por REFERÊNCIA (resolve em
 * cascata no Resource), nunca por cópia.
 *
 * `sequencial_candidato` é BIGINT para casar com o INT que `votacao` emite (o
 * import normaliza o número do nome do arquivo via ltrim de zeros à esquerda).
 * O arquivo vive em disco PRIVADO ('local', dir `candidatos/fotos/{ano}`);
 * `foto_path` nunca sai cru — a entrega é via endpoint de streaming autorizado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('candidato_fotos', function (Blueprint $table) {
            $table->unsignedSmallInteger('ano');
            $table->unsignedBigInteger('sequencial_candidato');
            $table->string('foto_path');
            $table->timestamps();

            // Chave natural da candidatura — garante uma foto por (ano, candidato)
            // e serve de PK composta (sem auto-increment).
            $table->primary(['ano', 'sequencial_candidato']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('candidato_fotos');
    }
};
