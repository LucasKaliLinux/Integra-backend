<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Módulo Insight (IA)
    |--------------------------------------------------------------------------
    |
    | Feature flag mestra do módulo Insight (análise política via IA por
    | município). Independente do gate de plano `can:recurso-pro` (que decide
    | se UM gabinete específico tem acesso) — esta flag decide se o recurso
    | existe no sistema para QUALQUER gabinete. Quando desligada, as rotas
    | /insight nem são registradas (404). Controle via variável de ambiente
    | INSIGHT_ATIVO no .env — desligada por padrão (recurso pronto, mas ainda
    | não liberado para clientes).
    |
    */

    'ativo' => env('INSIGHT_ATIVO', false),

];
