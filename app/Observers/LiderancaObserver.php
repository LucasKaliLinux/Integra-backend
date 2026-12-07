<?php

namespace App\Observers;

use App\Models\Lideranca;

class LiderancaObserver
{
    /**
     * Mantém a coluna desnormalizada `busca` atualizada em toda gravação
     * (create/update). Renomes de classificação/função em lookups são cobertos
     * pelo backfill `busca:reindex` (dívida conhecida).
     */
    public function saving(Lideranca $lideranca): void
    {
        $lideranca->busca = $lideranca->montarTextoBusca();
    }
}
