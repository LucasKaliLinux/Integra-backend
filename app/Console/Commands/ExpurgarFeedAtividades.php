<?php

namespace App\Console\Commands;

use App\Models\FeedAtividade;
use Illuminate\Console\Command;

class ExpurgarFeedAtividades extends Command
{
    protected $signature = 'feed:expurgar {--dias=90 : Idade máxima (em dias) das atividades mantidas}';

    protected $description = 'Remove atividades do feed da equipe mais antigas que N dias (padrão 90).';

    public function handle(): int
    {
        $dias = max((int) $this->option('dias'), 1);
        $limite = now()->subDays($dias);

        $total = FeedAtividade::where('created_at', '<', $limite)->delete();

        $this->info("Feed expurgado: {$total} registro(s) anteriores a {$limite->format('d/m/Y H:i')} removidos.");

        return self::SUCCESS;
    }
}
