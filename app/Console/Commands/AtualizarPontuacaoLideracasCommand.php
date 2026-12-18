<?php

namespace App\Console\Commands;

use App\Models\Deputado;
use App\Services\RankingLideranacaService;
use Illuminate\Console\Command;

class AtualizarPontuacaoLideracasCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'liderancas:atualizar-pontuacao';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Recalcula e cacheia a pontuação de lideranças para todos os deputados ativos.';

    /**
     * Execute the console command.
     */
    public function handle(RankingLideranacaService $rankingService): int
    {
        $deputados = Deputado::where('ativo', true)->get();
        $totalDeputados = $deputados->count();

        if ($totalDeputados === 0) {
            $this->info('Nenhum deputado ativo encontrado.');

            return self::SUCCESS;
        }

        $this->info("Recalculando e persistindo pontuação para {$totalDeputados} deputado(s)...");

        $totalLinhas = 0;
        foreach ($deputados as $deputado) {
            $scoring = $rankingService->calcularScores($deputado);

            foreach ($scoring as $item) {
                $lideranca = $deputado->liderancas()->find($item['lideranca_id']);

                if ($lideranca) {
                    $lideranca->update([
                        'pontuacao' => $item['pontuacao'],
                        'nivel_atividade' => $item['nivel_atividade'],
                        'subnotas_json' => [
                            'recencia' => $item['pontos_recencia'],
                            'frequencia' => $item['pontos_frequencia'],
                            'sucesso' => $item['pontos_sucesso'],
                            'acoes' => $item['pontos_acoes'],
                        ],
                        'updated_engajamento_at' => now(),
                    ]);

                    $totalLinhas++;
                }
            }
        }

        $this->info("Pontuação de {$totalLinhas} lideranças atualizada com sucesso.");

        return self::SUCCESS;
    }
}
