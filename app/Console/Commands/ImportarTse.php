<?php

namespace App\Console\Commands;

use App\Services\Tse\TseImportService;
use Illuminate\Console\Command;

class ImportarTse extends Command
{
    protected $signature = 'tse:importar
        {tipo : votacao|candidaturas|eleitores}
        {arquivo : caminho do CSV (absoluto ou relativo a database/seeders/data/TSE/)}
        {--ano= : ano eleitoral a importar (obrigatório)}';

    protected $description = 'Importa datasets eleitorais do TSE (Base dos Dados) para votacao/candidaturas/eleitores.';

    private const TIPOS = ['votacao', 'candidaturas', 'eleitores'];

    public function handle(TseImportService $service): int
    {
        $tipo = (string) $this->argument('tipo');

        if (! in_array($tipo, self::TIPOS, true)) {
            $this->error("Tipo inválido '{$tipo}'. Use um de: ".implode(', ', self::TIPOS).'.');

            return self::FAILURE;
        }

        $ano = $this->option('ano');
        if ($ano === null || ! ctype_digit((string) $ano)) {
            $this->error('A opção --ano é obrigatória e deve ser um ano numérico (ex.: --ano=2026).');

            return self::FAILURE;
        }
        $ano = (int) $ano;

        $arquivo = $this->resolverCaminho((string) $this->argument('arquivo'));
        if (! is_file($arquivo)) {
            $this->error("Arquivo não encontrado: {$arquivo}");

            return self::FAILURE;
        }

        $this->info("Importando '{$tipo}' do ano {$ano}");
        $this->line("Arquivo: {$arquivo}");

        $onProgress = fn (string $msg) => $this->line('  '.$msg);
        $inicio = microtime(true);

        try {
            $resumo = match ($tipo) {
                'votacao' => $service->importVotacao($arquivo, $ano, $onProgress),
                'candidaturas' => $service->importCandidaturas($arquivo, $ano, $onProgress),
                'eleitores' => $service->importEleitores($arquivo, $ano, $onProgress),
            };
        } catch (\Throwable $e) {
            $this->error('Falha na importação: '.$e->getMessage());

            return self::FAILURE;
        }

        $segundos = round(microtime(true) - $inicio, 1);

        $this->newLine();
        $this->info("Concluído em {$segundos}s. Resumo:");
        $linhas = [];
        foreach ($resumo as $chave => $valor) {
            $linhas[] = [$chave, number_format((int) $valor, 0, ',', '.')];
        }
        $this->table(['métrica', 'valor'], $linhas);

        return self::SUCCESS;
    }

    private function resolverCaminho(string $arquivo): string
    {
        if (is_file($arquivo)) {
            return $arquivo;
        }

        return database_path('seeders/data/TSE/'.ltrim($arquivo, '/\\'));
    }
}
