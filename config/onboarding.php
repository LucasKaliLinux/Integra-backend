<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Onboarding / Assinatura
    |--------------------------------------------------------------------------
    |
    | Parâmetros de negócio do fluxo SaaS. Ajustáveis por .env sem tocar no código.
    |
    */

    // Duração do trial (dias) — contados a partir da aprovação do super_admin.
    'trial_dias' => (int) env('ONBOARDING_TRIAL_DIAS', 30),

    // Preço do plano PRO (tier único), em reais/mês.
    'pro_preco' => (float) env('ONBOARDING_PRO_PRECO', 497.00),

    // Descrição da assinatura enviada ao gateway.
    'pro_descricao' => env('ONBOARDING_PRO_DESCRICAO', 'Integra PRO — assinatura mensal'),

    // Validade do link assinado de verificação de e-mail (minutos).
    'verificacao_expira_minutos' => (int) env('ONBOARDING_VERIFICACAO_EXPIRA', 60),

    // Janela (horas) após a qual um pré-cadastro abandonado (User não verificado,
    // sem deputado) é removido em definitivo (forceDelete) para liberar o e-mail.
    'pre_cadastro_expira_horas' => (int) env('ONBOARDING_PRE_CADASTRO_EXPIRA_HORAS', 72),

    // URL base do frontend do gabinete (painel do cliente). Usada para montar
    // os links de e-mail (verificação de e-mail e convite de acesso) que abrem
    // uma página do frontend — nunca a API crua.
    'frontend_url' => rtrim((string) env('FRONTEND_URL', env('APP_URL', 'http://localhost:8080')), '/'),

];
