<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Radar de Notícias
    |--------------------------------------------------------------------------
    |
    | recencia_meses: janela de recência da ingestão. Notícias com data de
    | publicação mais antiga que esta janela (em meses) são IGNORADAS na coleta
    | (não gravam no banco) e também filtradas no endpoint /me/radar. Itens sem
    | data de publicação não são cortados (não há como provar que são antigos).
    | Valor <= 0 desliga o corte. Controle via RADAR_RECENCIA_MESES no .env.
    |
    */

    'recencia_meses' => (int) env('RADAR_RECENCIA_MESES', 12),

    /*
    |--------------------------------------------------------------------------
    | Política regional (Bahia)
    |--------------------------------------------------------------------------
    |
    | Além das notícias que citam o deputado, o Radar captura POLÍTICA REGIONAL
    | da Bahia (mesmo sem citar deputado) e a mistura no mesmo feed. Uma notícia
    | é política regional quando a fonte tem abrangência local/regional/estadual
    | (NUNCA nacional/NULL) E o texto contém ao menos uma destas palavras fortes.
    |
    | A detecção é acento-insensível e com fronteira de palavra (reusa a mesma
    | normalização do matching de deputado). Mantemos tokens FORTES/compostos e
    | EVITAMOS palavras curtas/ambíguas de sentido duplo ("câmara" sozinha,
    | "vice", "chapa", "secretário" sozinho) — elas só entram compostas.
    |
    */

    'palavras_politicas' => [
        // Cargos/instituições.
        'prefeito', 'prefeita', 'prefeitura', 'prefeituras',
        'vice-prefeito', 'vice-prefeita',
        'vereador', 'vereadora', 'vereadores', 'vereadoras',
        'câmara municipal', 'câmara de vereadores', 'câmara dos vereadores',
        'deputado', 'deputada', 'deputados', 'deputadas',
        'governador', 'governadora',
        'assembleia legislativa',
        'secretário municipal', 'secretária municipal',
        'governo do estado', 'governo estadual',
        'UPB', 'União dos Municípios da Bahia',
        // Pleito/mandato.
        'eleição', 'eleições', 'eleitoral', 'eleitorais',
        'coligação', 'coligações',
        'candidatura', 'candidaturas',
        'suplente',
        'mandato', 'legislatura',
        // Disputa/aliança partidária.
        'partido', 'partidos', 'oposição', 'base aliada', 'aliança política',
        'filiação', 'filiou',
        'candidato', 'candidata', 'candidatos',
        'pré-candidato', 'pré-candidata',
        'palanque', 'pleito',
        // Partidos por extenso (NUNCA siglas de 2 letras — "PL" colide com "projeto de lei").
        'União Brasil', 'Republicanos', 'Progressistas',
        // Processo/ato político.
        'nomeação', 'exoneração', 'cassação', 'renúncia', 'diplomação',
        'urna', 'urnas',
    ],

    /*
    |--------------------------------------------------------------------------
    | Recência da política regional (dias)
    |--------------------------------------------------------------------------
    |
    | Janela PRÓPRIA (em dias) para as notícias de política regional no feed,
    | separada dos `recencia_meses` das citações ao deputado. Regional envelhece
    | mais rápido: 45 dias por padrão. Controle via RADAR_REGIONAL_RECENCIA_DIAS.
    |
    */

    'politica_regional_recencia_dias' => (int) env('RADAR_REGIONAL_RECENCIA_DIAS', 45),

];
