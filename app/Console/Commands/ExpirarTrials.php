<?php

namespace App\Console\Commands;

use App\Enums\GabineteStatus;
use App\Models\Gabinete;
use App\Services\Gabinete\GabineteStateMachine;
use App\Services\Gabinete\TransicaoInvalidaException;
use Illuminate\Console\Command;

class ExpirarTrials extends Command
{
    protected $signature = 'trials:expirar';

    protected $description = 'Expira gabinetes em trial cujo prazo (trial_ends_at) já passou.';

    public function handle(GabineteStateMachine $stateMachine): int
    {
        $expirados = 0;

        Gabinete::where('status', GabineteStatus::Trial->value)
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '<', now())
            ->chunkById(200, function ($gabinetes) use ($stateMachine, &$expirados) {
                foreach ($gabinetes as $gabinete) {
                    try {
                        $stateMachine->transicionar($gabinete, GabineteStatus::TrialExpirado);
                        $expirados++;
                    } catch (TransicaoInvalidaException $e) {
                        $this->warn("Gabinete {$gabinete->id}: {$e->getMessage()}");
                    }
                }
            });

        $this->info("Trials expirados: {$expirados}.");

        return self::SUCCESS;
    }
}
