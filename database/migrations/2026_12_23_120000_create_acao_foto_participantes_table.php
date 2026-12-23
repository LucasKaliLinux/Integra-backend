<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Participantes de uma foto da seção "Trabalho" (quem aparece na foto).
 *
 * Um participante pode estar VINCULADO a uma liderança do gabinete
 * (`lideranca_id`) ou ser "desconhecido pelo sistema" (`lideranca_id = null`).
 * Em ambos os casos `nome` é gravado como SNAPSHOT/rótulo: o card e a busca não
 * precisam de join só pelo rótulo, e o registro sobrevive a rename/exclusão da
 * liderança (nullOnDelete preserva a linha, zerando só o vínculo).
 *
 * `deputado_id` é DESNORMALIZADO (copiado da foto no insert), como em
 * acao_fotos — a agregação por tenant (cards de álbum, busca) não exige join.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('acao_foto_participantes', function (Blueprint $table) {
            $table->id();

            // Foto dona do participante (NOT NULL). Cascade apaga os participantes
            // junto com a foto.
            $table->foreignId('acao_foto_id')->constrained('acao_fotos')->cascadeOnDelete();

            // Tenant desnormalizado (copiado de acao_fotos.deputado_id no insert).
            $table->foreignId('deputado_id')->constrained('deputados')->cascadeOnDelete();

            // Vínculo opcional com a liderança do gabinete. null = participante
            // desconhecido pelo sistema (só o rótulo). nullOnDelete: se a liderança
            // sair, a foto mantém o participante (snapshot em `nome`).
            $table->foreignId('lideranca_id')->nullable()->constrained('liderancas')->nullOnDelete();

            // Rótulo/snapshot (NOT NULL). Mesmo com `lideranca_id` presente, guarda
            // o nome exibido na época — não depende de join nem some com rename.
            $table->string('nome');

            $table->timestamps();

            // Listagem dos participantes de uma foto.
            $table->index('acao_foto_id');
            // Agregação por tenant / "fotos em que esta liderança aparece".
            $table->index(['deputado_id', 'lideranca_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acao_foto_participantes');
    }
};
