<?php

namespace App\Console\Commands;

use App\Models\Noticia;
use Carbon\Carbon;
use Illuminate\Console\Command;

class LimparNoticias extends Command
{
    protected $signature = 'noticias:limpar {--dias=30 : Dias de retenção (padrão: 30)}';

    protected $description = 'Deleta notícias com mais de N dias (baseado em created_at)';

    public function handle(): int
    {
        $dias = (int) $this->option('dias');
        $data_limite = Carbon::now()->subDays($dias);

        $deletadas = Noticia::where('created_at', '<', $data_limite)->delete();

        $this->info("✓ Deletadas {$deletadas} notícias com mais de {$dias} dias.");

        return Command::SUCCESS;
    }
}
