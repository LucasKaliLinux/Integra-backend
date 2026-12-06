<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agenda do gabinete — compromissos pertencem ao DEPUTADO (como ações e
     * lideranças), nunca ao usuário. Modelo flexível tipo Google Calendar:
     * só o título é obrigatório, o resto é opcional.
     */
    public function up(): void
    {
        Schema::create('compromissos', function (Blueprint $table) {
            $table->id();

            // Dono do dado (tenant) + quem criou (audit).
            $table->foreignId('deputado_id')->constrained('deputados')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->string('titulo');
            // Tipo de reunião — texto livre com sugestões no front (flexível).
            $table->string('tipo')->nullable();

            // Agendamento: data obrigatória; hora de início opcional (só início,
            // sem fim). Sem hora = compromisso "dia inteiro".
            $table->date('data');
            $table->time('hora_inicio')->nullable();

            $table->enum('status', ['confirmado', 'aguardando', 'concluido', 'cancelado'])
                ->default('confirmado');

            // Município pode ficar fora da BA (ex.: Brasília) — sem restrição ao
            // portfólio do deputado. PK de municipios é INT simples; segue a
            // convenção de acoes/liderancas (sem FK no banco, validado na app).
            $table->integer('id_municipio')->nullable();

            $table->string('local')->nullable();

            // Responsável: OU um usuário do gabinete, OU um nome em texto livre.
            $table->foreignId('responsavel_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('responsavel_nome')->nullable();

            // Lista de participantes (nomes livres).
            $table->json('participantes')->nullable();

            // Observações / pauta — base para briefing por IA depois.
            $table->text('observacao')->nullable();

            $table->timestamps();

            // Consultas da agenda são por deputado + janela de datas.
            $table->index(['deputado_id', 'data']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compromissos');
    }
};
