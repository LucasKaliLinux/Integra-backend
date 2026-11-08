<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Backfill idempotente: todo deputado já existente ganha um gabinete
     * status=ativo, plano=cortesia, revisao_interna=nao_aplicavel.
     *
     * NÃO toca em acoes/liderancas/user_municipios — ownership de negócio
     * continua em deputado_id.
     */
    public function up(): void
    {
        $agora = now();

        DB::table('deputados')
            ->select('id')
            ->orderBy('id')
            ->chunk(500, function ($deputados) use ($agora) {
                foreach ($deputados as $deputado) {
                    // Idempotente: só cria se ainda não existir gabinete para o deputado.
                    $existe = DB::table('gabinetes')
                        ->where('deputado_id', $deputado->id)
                        ->exists();

                    if ($existe) {
                        continue;
                    }

                    DB::table('gabinetes')->insert([
                        'deputado_id' => $deputado->id,
                        'status' => 'ativo',
                        'plano' => 'cortesia',
                        'revisao_interna' => 'nao_aplicavel',
                        'created_at' => $agora,
                        'updated_at' => $agora,
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Remove apenas os gabinetes de cortesia criados pelo backfill.
        DB::table('gabinetes')->where('plano', 'cortesia')->delete();
    }
};
