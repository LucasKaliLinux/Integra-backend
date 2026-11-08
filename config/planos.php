<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Catálogo de planos (capabilities data-driven)
    |--------------------------------------------------------------------------
    |
    | Fonte da verdade das CAPABILITIES de cada plano. O Gate `recurso-pro` e o
    | array `gabinete.recursos` (exposto no /me) derivam DESTE catálogo — não de
    | checagens `plano ∈ {pro, cortesia}` espalhadas pelo código.
    |
    | `features` = capabilities liberadas pelo plano (respeitando o status do
    |              gabinete: só liberam quando o gabinete está ativo).
    | `preco`    = mensalidade em reais (tier único por enquanto).
    | `limites`  = tetos de uso do plano (placeholder p/ evolução futura; ainda
    |              não há enforcement de limite — mantido simples de propósito).
    |
    | Adicionar um plano novo = nova entrada aqui, sem tocar em UI/rotas.
    | Capabilities conhecidas hoje: 'insight' (IA/Insight) e 'export_pdf'.
    |
    */

    'trial' => [
        'preco' => 0,
        'features' => [],
        'limites' => [],
    ],

    'pro' => [
        'preco' => (float) env('ONBOARDING_PRO_PRECO', 497.00),
        'features' => ['insight', 'export_pdf'],
        'limites' => [],
    ],

    'cortesia' => [
        'preco' => 0,
        'features' => ['insight', 'export_pdf'],
        'limites' => [],
    ],

];
