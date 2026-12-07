<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Motor de busca universal (/me/search)
    |--------------------------------------------------------------------------
    |
    | `driver` escolhe COMO a coluna desnormalizada `busca` é consultada:
    |
    |   - `fulltext` (padrão): usa o índice FULLTEXT do MySQL/MariaDB com
    |     MATCH ... AGAINST (... IN BOOLEAN MODE). Ranking rico, tolera termos
    |     fora de ordem e prefixos.
    |   - `like`: usa `busca LIKE %token%` por token. Ranking mais pobre, mas não
    |     depende de índice FULLTEXT — rede de segurança para hospedagens onde o
    |     pré-check de FULLTEXT reprovar (BUSCA_DRIVER=like no .env).
    |
    | A coluna consultada é a MESMA (`busca`); só muda a cláusula WHERE/ORDER.
    |
    */

    'driver' => env('BUSCA_DRIVER', 'fulltext'),

    // Itens devolvidos por grupo (ação, liderança, município, compromisso).
    'limite_por_grupo' => 5,

    // Tamanho mínimo de token aceito pelo FULLTEXT (innodb_ft_min_token_size,
    // padrão 3 e NÃO configurável em hospedagem compartilhada). Tokens menores
    // são descartados no caminho fulltext para não virarem ruído silencioso.
    'min_token' => 3,

    // Stopwords PT-BR (já normalizadas: minúsculas + sem acento) — removidas da
    // query antes de montar o MATCH/LIKE para "de"/"da"/"para" não trazerem tudo.
    'stopwords' => [
        'de', 'da', 'do', 'das', 'dos', 'e', 'o', 'a', 'os', 'as',
        'em', 'no', 'na', 'nos', 'nas', 'um', 'uma', 'uns', 'umas',
        'ao', 'aos', 'com', 'por', 'para', 'que', 'se', 'ou', 'the',
    ],

];
