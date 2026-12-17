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

        $this->info("Recalculando pontuação para {$totalDeputados} deputado(s)...");

        $atualizados = 0;
        foreach ($deputados as $deputado) {
            $rankingService->calcularScores($deputado);
            $atualizados++;
        }

        $this->info("Pontuação de lideranças atualizada para {$atualizados} deputado(s).");

        return self::SUCCESS;
    }
}
