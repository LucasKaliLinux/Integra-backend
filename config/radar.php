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

];
