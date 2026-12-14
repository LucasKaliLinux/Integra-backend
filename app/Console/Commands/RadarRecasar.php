<?php

namespace App\Console\Commands;

use App\Services\NoticiaIngestService;
use Illuminate\Console\Command;

class RadarRecasar extends Command
{
    protected $signature = 'noticias:recasar
        {--no-prune : não apagar notícias órfãs (mantém mesmo sem relevância/regional)}';

    protected $description = 'Radar: re-avalia as notícias já gravadas contra as regras atuais de matching (sincroniza relevâncias auto e poda órfãs). Use após mudar a régua de matching ou os termos dos deputados.';

    public function handle(NoticiaIngestService $service): int
    {
        $podar = ! $this->option('no-prune');

        $this->info('Re-casando notícias do Radar'.($podar ? '' : ' (sem poda de órfãs)').'...');
        $inicio = microtime(true);

        $onProgress = fn (string $msg) => $this->line($msg);

        try {
            $stats = $service->recasar($podar, $onProgress);
        } catch (\Throwable $e) {
            $this->error('Falha no recasamento: '.$e->getMessage());

            return self::FAILURE;
        }

        $segundos = round(microtime(true) - $inicio, 1);

        $this->newLine();
        $this->info("Concluído em {$segundos}s.");
        $linhas = [];
        foreach ($stats as $chave => $valor) {
            $linhas[] = [$chave, number_format((int) $valor, 0, ',', '.')];
        }
        $this->table(['métrica', 'valor'], $linhas);

        return self::SUCCESS;
    }
}
