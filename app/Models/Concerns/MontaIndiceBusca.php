<?php

namespace App\Models\Concerns;

use App\Support\BuscaNormalizador;

/**
 * Centraliza a montagem da coluna desnormalizada `busca` das entidades
 * pesquisáveis (Ação, Liderança, Compromisso). Cada model só precisa declarar
 * `camposParaBusca()` — a concatenação e a normalização (minúsculo + sem
 * acento) ficam aqui, iguais para todas e iguais à normalização da query.
 */
trait MontaIndiceBusca
{
    /**
     * Texto final gravado em `busca` (já normalizado). Campos vazios/null são
     * descartados; o campo-título é repetido pelo model em `camposParaBusca()`
     * para pesar mais no ranking do FULLTEXT.
     */
    public function montarTextoBusca(): string
    {
        $partes = array_filter(
            array_map(fn ($valor) => trim((string) $valor), $this->camposParaBusca()),
            fn ($valor) => $valor !== '',
        );

        return BuscaNormalizador::normalizar(implode(' ', $partes));
    }

    /**
     * Lista de valores (strings) que compõem o índice de busca deste model.
     * Deve carregar as relações necessárias (loadMissing) antes de lê-las.
     *
     * @return array<int, string|null>
     */
    abstract protected function camposParaBusca(): array;
}
