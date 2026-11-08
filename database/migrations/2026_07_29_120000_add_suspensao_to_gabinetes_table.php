<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Introduz `suspensao` (overlay ortogonal ao status: null|admin|billing|fraude)
     * e migra os dados hoje materializados como estados de `status`
     * (`suspenso`, `suspenso_admin`, `suspenso_revisao`) para o novo campo,
     * restaurando o `status` subjacente para o estado "real" por trás da
     * suspensão. Isso prepara a Fase C para encolher o enum de `status`.
     */
    public function up(): void
    {
        Schema::table('gabinetes', function (Blueprint $table) {
            $table->string('suspensao')->nullable()->after('status');
        });

        // suspenso_admin: guarda o status_anterior (se existir e tiver valor) —
        // é o estado real por trás da suspensão administrativa.
        DB::table('gabinetes')
            ->where('status', 'suspenso_admin')
            ->orderBy('id')
            ->chunkById(500, function ($linhas) {
                foreach ($linhas as $linha) {
                    $statusReal = $linha->status_anterior ?? 'ativo';

                    DB::table('gabinetes')
                        ->where('id', $linha->id)
                        ->update([
                            'suspensao' => 'admin',
                            'status' => $statusReal,
                            'status_anterior' => null,
                        ]);
                }
            });

        // suspenso_revisao: suspensão por fraude. Sempre veio de `ativo` (única
        // transição de origem em TRANSICOES), então o estado real é `ativo`.
        DB::table('gabinetes')
            ->where('status', 'suspenso_revisao')
            ->update([
                'suspensao' => 'fraude',
                'status' => 'ativo',
            ]);

        // suspenso: suspensão de billing "pura" (distinta de admin/revisao). Só
        // era alcançada a partir de `inadimplente` (única origem em TRANSICOES).
        DB::table('gabinetes')
            ->where('status', 'suspenso')
            ->update([
                'suspensao' => 'billing',
                'status' => 'inadimplente',
            ]);
    }

    public function down(): void
    {
        // Reverte o overlay para os estados antigos (best-effort: perde a
        // distinção de status_anterior específico para suspenso_admin, que
        // volta genericamente como `ativo` antes de suspender de novo).
        DB::table('gabinetes')->where('suspensao', 'admin')->update([
            'status_anterior' => DB::raw('status'),
            'status' => 'suspenso_admin',
        ]);

        DB::table('gabinetes')->where('suspensao', 'fraude')->update([
            'status' => 'suspenso_revisao',
        ]);

        DB::table('gabinetes')->where('suspensao', 'billing')->update([
            'status' => 'suspenso',
        ]);

        Schema::table('gabinetes', function (Blueprint $table) {
            $table->dropColumn('suspensao');
        });
    }
};
