<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Normalização e tokenização compartilhadas pela busca universal.
 *
 * A MESMA função normaliza o texto na INDEXAÇÃO (coluna `busca`, via
 * MontaIndiceBusca) e na CONSULTA (BuscaService) — essa simetria é o que faz a
 * busca ser insensível a acento/caixa SEM depender só da collation do banco.
 */
class BuscaNormalizador
{
    /**
     * Minúsculo + sem acento + espaços colapsados. `Str::ascii` translitera
     * (ação → acao, José → jose), `squish` remove espaços duplicados/pontas.
     */
    public static function normalizar(?string $texto): string
    {
        if ($texto === null || $texto === '') {
            return '';
        }

        return Str::of($texto)->ascii()->lower()->squish()->value();
    }

    /**
     * Quebra a query em tokens normalizados, remove stopwords PT-BR e descarta
     * tokens curtos quando o alvo é o FULLTEXT (min_token_size não é
     * configurável em hospedagem compartilhada). Tokens duplicados são unidos.
     *
     * @return array<int, string>
     */
    public static function tokenizar(string $q, bool $paraFulltext = true): array
    {
        $normalizado = self::normalizar($q);

        $tokens = preg_split('/[^a-z0-9]+/', $normalizado, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $stopwords = (array) config('busca.stopwords', []);
        $minimo = $paraFulltext ? (int) config('busca.min_token', 3) : 1;

        $filtrados = [];
        foreach ($tokens as $token) {
            if (in_array($token, $stopwords, true)) {
                continue;
            }

            if (mb_strlen($token) < $minimo) {
                continue;
            }

            $filtrados[] = $token;
        }

        return array_values(array_unique($filtrados));
    }
}
