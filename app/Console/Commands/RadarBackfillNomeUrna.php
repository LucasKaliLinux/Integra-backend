<?php

namespace App\Console\Commands;

use App\Models\Deputado;
use App\Services\Onboarding\OnboardingService;
use Illuminate\Console\Command;

class RadarBackfillNomeUrna extends Command
{
    protected $signature = 'radar:backfill-nome-urna';

    protected $description = 'Radar: preenche deputados.nome_urna (NULL) a partir da última candidatura do TSE. Idempotente — só toca quem está NULL e tem candidatura. Rode DEPOIS do tse:importar do ambiente.';

    public function handle(OnboardingService $onboarding): int
    {
        $jaPreenchidos = Deputado::query()->whereNotNull('nome_urna')->count();

        $atualizados = 0;
        $semCandidatura = 0;

        $this->info('Backfill de nome_urna nos deputados sem nome de urna...');

        Deputado::query()
            ->whereNull('nome_urna')
            ->orderBy('id')
            ->chunkById(200, function ($deputados) use ($onboarding, &$atualizados, &$semCandidatura) {
                foreach ($deputados as $deputado) {
                    // Reusa a MESMA busca de candidatura do onboarding/store
                    // (última estadual/federal por título, orderByDesc('ano')).
                    $candidatura = $onboarding->buscarCandidatura($deputado->titulo_eleitoral);
                    $nomeUrna = $candidatura->nome_urna ?? null;

                    if ($nomeUrna === null || trim($nomeUrna) === '') {
                        $semCandidatura++;
                        $this->line("  #{$deputado->id} {$deputado->nome}: sem candidatura — permanece NULL");

                        continue;
                    }

                    $deputado->nome_urna = $nomeUrna;
                    $deputado->save();
                    $atualizados++;
                    $this->line("  #{$deputado->id} {$deputado->nome}: nome_urna = \"{$nomeUrna}\"");
                }
            });

        $this->newLine();
        $this->info('Backfill concluído.');
        $this->table(
            ['métrica', 'valor'],
            [
                ['atualizados', number_format($atualizados, 0, ',', '.')],
                ['sem candidatura (ficam NULL)', number_format($semCandidatura, 0, ',', '.')],
                ['já preenchidos (ignorados)', number_format($jaPreenchidos, 0, ',', '.')],
            ]
        );

        return self::SUCCESS;
    }
}
