<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Seed único de importação de lideranças políticas consolidadas (planilha
 * "Lideranças Consolidado") — 21 municípios da Bahia, 42 linhas de origem.
 * 3 linhas têm cargo composto ("X / Y") e geram 2 registros cada (mesma
 * pessoa, uma linha em `liderancas` por função) — total final: 45 registros.
 *
 * NÃO é registrado em DatabaseSeeder::run(). Roda manualmente uma única vez
 * em produção via:
 *
 *   php artisan db:seed --class=LiderancasConsolidadoSeeder
 *
 * Idempotência: todo registro criado por este seeder carrega o marcador
 * MARCADOR concatenado em `observacao`. Se já existir algum registro com
 * esse marcador para deputado_id = 1, o seeder aborta sem inserir nada —
 * não há upsert silencioso.
 *
 * O LiderancaSeeder (que popula classificacoes_lideranca/cargos_lideranca)
 * não roda automaticamente (chamada comentada em DatabaseSeeder), então
 * este seeder garante sozinho, via updateOrInsert, que todos os cargos
 * exigidos pelo dataset existam na classificação "Política" antes de
 * inserir os registros.
 */
class LiderancasConsolidadoSeeder extends Seeder
{
    private const MARCADOR = '[SEED:LIDERANCAS_CONSOLIDADO_28-07-2026]';

    private const DEPUTADO_ID = 1;

    private const TOTAL_ESPERADO = 45;

    /**
     * Cargos exigidos pelo dataset, na classificação "Política".
     * Nomenclatura em sentence case, igual ao padrão de LiderancaSeeder
     * (Vice-prefeito, Ex-prefeito, Ex-vereador, ...). Os dois últimos são
     * novos e podem não existir ainda no ambiente de destino.
     */
    private const CARGOS = [
        'Prefeito',
        'Vice-prefeito',
        'Ex-prefeito',
        'Vereador',
        'Ex-vereador',
        'Candidato a vice-prefeito',
        'Ex-vice-prefeito',
    ];

    public function run(): void
    {
        $jaExecutado = DB::table('liderancas')
            ->where('deputado_id', self::DEPUTADO_ID)
            ->where('observacao', 'like', '%'.self::MARCADOR.'%')
            ->exists();

        if ($jaExecutado) {
            throw new \RuntimeException(
                'LiderancasConsolidadoSeeder já foi executado para deputado_id='.self::DEPUTADO_ID.
                ' (marcador '.self::MARCADOR.' encontrado em liderancas.observacao). Abortando para evitar duplicação.'
            );
        }

        $dados = require database_path('seeders/data/liderancas_consolidado.php');

        DB::transaction(function () use ($dados) {
            $classificacao = DB::table('classificacoes_lideranca')
                ->where('slug', 'politica')
                ->first();

            if (! $classificacao) {
                throw new \RuntimeException(
                    'Classificação "Política" (slug: politica) não encontrada em classificacoes_lideranca. '.
                    'Rode o LiderancaSeeder (ou crie a classificação) antes deste seeder.'
                );
            }

            $funcaoIds = $this->garantirCargos($classificacao->id);

            $agora = now();
            $linhas = [];

            foreach ($dados as $linha) {
                $observacao = $linha['observacao']
                    ? $linha['observacao']."\n\n".self::MARCADOR
                    : self::MARCADOR;

                $instagram = $linha['instagram'] !== null
                    ? ltrim($linha['instagram'], '@')
                    : null;

                foreach ($linha['cargos'] as $cargo) {
                    if (! isset($funcaoIds[$cargo])) {
                        throw new \RuntimeException("Cargo \"{$cargo}\" não resolvido para \"{$linha['nome']}\".");
                    }

                    $linhas[] = [
                        'deputado_id' => self::DEPUTADO_ID,
                        'user_id' => null,
                        'id_municipio' => $linha['id_municipio'],
                        'classificacao_id' => $classificacao->id,
                        'funcao_id' => $funcaoIds[$cargo],
                        'nome' => $linha['nome'],
                        'telefone' => $linha['telefone'],
                        'instagram' => $instagram,
                        'data_nascimento' => $linha['data_nascimento'],
                        'alinhamento' => 'aliado',
                        'observacao' => $observacao,
                        'created_at' => $agora,
                        'updated_at' => $agora,
                    ];
                }
            }

            DB::table('liderancas')->insert($linhas);
        });

        $totalInserido = DB::table('liderancas')
            ->where('deputado_id', self::DEPUTADO_ID)
            ->where('observacao', 'like', '%'.self::MARCADOR.'%')
            ->count();

        if ($totalInserido !== self::TOTAL_ESPERADO) {
            throw new \RuntimeException(
                'Esperava inserir '.self::TOTAL_ESPERADO." lideranças, foram inseridas {$totalInserido}."
            );
        }

        $this->command?->info("LiderancasConsolidadoSeeder: {$totalInserido}/".self::TOTAL_ESPERADO.' lideranças inseridas.');
    }

    /**
     * Garante (updateOrInsert, mesma chave classificacao_id+slug usada por
     * LiderancaSeeder) que todos os cargos de self::CARGOS existam na
     * classificação informada e devolve o mapa nome do cargo => id.
     *
     * @return array<string, int>
     */
    private function garantirCargos(int $classificacaoId): array
    {
        foreach (self::CARGOS as $cargo) {
            DB::table('cargos_lideranca')->updateOrInsert(
                [
                    'classificacao_id' => $classificacaoId,
                    'slug' => Str::slug($cargo, '_'),
                ],
                ['nome' => $cargo]
            );
        }

        return DB::table('cargos_lideranca')
            ->where('classificacao_id', $classificacaoId)
            ->whereIn('nome', self::CARGOS)
            ->pluck('id', 'nome')
            ->all();
    }
}
