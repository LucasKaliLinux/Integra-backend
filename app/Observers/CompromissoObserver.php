<?php

namespace App\Observers;

use App\Models\Compromisso;

class CompromissoObserver
{
    /**
     * Mantém a coluna desnormalizada `busca` atualizada em toda gravação
     * (create/update). O nome do município é embutido; renome de município é
     * raríssimo e coberto pelo backfill `busca:reindex`.
     */
    public function saving(Compromisso $compromisso): void
    {
        $compromisso->busca = $compromisso->montarTextoBusca();
    }
}
