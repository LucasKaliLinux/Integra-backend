<?php

namespace App\Console\Commands;

use App\Services\NoticiaIngestService;
use Illuminate\Console\Command;

class RadarColetar extends Command
{
    protected $signature = 'radar:coletar
        {--fonte= : coletar apenas a fonte de id informado (para teste)}';

    protected $description = 'Radar de Notícias: lê os feeds RSS cadastrados, casa com os termos dos deputados e persiste notícias/relevâncias.';

    public function handle(NoticiaIngestService $service): int
    {
        $fonteId = $this->option('fonte');
        if ($fonteId !== null && ! ctype_digit((string) $fonteId)) {
            $this->error('A opção --fonte deve ser um id numérico.');

            return self::FAILURE;
        }
        $fonteId = $fonteId !== null ? (int) $fonteId : null;

        $this->info('Iniciando coleta do Radar'.($fonteId ? " (apenas fonte #{$fonteId})" : '').'...');
        $inicio = microtime(true);

        $onProgress = fn (string $msg) => $this->line('  '.$msg);

        try {
            $stats = $service->coletar($fonteId, $onProgress);
        } catch (\Throwable $e) {
            $this->error('Falha na coleta: '.$e->getMessage());

            return self::FAILURE;
        }

        $segundos = round(microtime(true) - $inicio, 1);

        $this->newLine();
        $this->info("Coleta concluída em {$segundos}s.");
        $linhas = [];
        foreach ($stats as $chave => $valor) {
            $linhas[] = [$chave, number_format((int) $valor, 0, ',', '.')];
        }
        $this->table(['métrica', 'valor'], $linhas);

        return self::SUCCESS;
    }
}
