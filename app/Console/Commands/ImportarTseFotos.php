<?php

namespace App\Console\Commands;

use App\Services\Tse\TseFotoImportService;
use Illuminate\Console\Command;

class ImportarTseFotos extends Command
{
    protected $signature = 'tse:importar-fotos
        {zip : caminho do ZIP de fotos de candidatos do TSE (Dados Abertos)}
        {--ano= : ano eleitoral a casar (obrigatório, ex.: --ano=2024)}
        {--uf=BA : UF (informativo)}
        {--force : sobrescreve fotos já existentes, inclusive as enviadas manualmente}';

    protected $description = 'Importa fotos de candidatos do TSE (ZIP) e vincula às lideranças políticas por sequencial_candidato + ano.';

    public function handle(TseFotoImportService $service): int
    {
        $ano = $this->option('ano');
        if ($ano === null || ! ctype_digit((string) $ano)) {
            $this->error('A opção --ano é obrigatória e deve ser numérica (ex.: --ano=2024).');

            return self::FAILURE;
        }
        $ano = (int) $ano;

        $zip = (string) $this->argument('zip');
        if (! is_file($zip)) {
            $this->error("ZIP não encontrado: {$zip}");

            return self::FAILURE;
        }

        $force = (bool) $this->option('force');
        $uf = strtoupper((string) $this->option('uf'));

        $this->info("Importando fotos TSE — ano {$ano}, UF {$uf}".($force ? ' (--force)' : ''));
        $this->line("ZIP: {$zip}");

        $bar = null;
        $inicio = microtime(true);

        try {
            $resumo = $service->importar(
                $zip,
                $ano,
                $force,
                function (int $total) use (&$bar) {
                    $bar = $this->output->createProgressBar($total);
                    $bar->start();
                },
                function () use (&$bar) {
                    $bar?->advance();
                },
            );
        } catch (\Throwable $e) {
            $this->newLine();
            $this->error('Falha na importação: '.$e->getMessage());

            return self::FAILURE;
        }

        $bar?->finish();
        $this->newLine(2);

        $segundos = round(microtime(true) - $inicio, 1);
        $this->info("Concluído em {$segundos}s. Resumo:");

        $linhas = [];
        foreach ($resumo as $chave => $valor) {
            $linhas[] = [$chave, number_format((int) $valor, 0, ',', '.')];
        }
        $this->table(['métrica', 'valor'], $linhas);

        return self::SUCCESS;
    }
}
