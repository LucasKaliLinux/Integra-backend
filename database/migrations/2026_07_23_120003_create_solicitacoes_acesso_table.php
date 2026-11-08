<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('solicitacoes_acesso', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('gabinete_id')->constrained('gabinetes')->cascadeOnDelete();

            $table->enum('status', ['pendente', 'aprovada', 'recusada'])
                ->default('pendente')
                ->index();

            $table->foreignId('decidido_por')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('decidido_em')->nullable();

            $table->text('mensagem')->nullable();

            $table->timestamps();

            // Anti-spam: no máximo 1 pedido PENDENTE por (user, gabinete) é
            // garantido no app; o índice acelera a checagem.
            $table->index(['gabinete_id', 'status']);
            $table->index(['user_id', 'gabinete_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitacoes_acesso');
    }
};
