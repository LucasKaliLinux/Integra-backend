<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Asaas — Gateway de assinatura (módulo Onboarding/Assinatura)
    |--------------------------------------------------------------------------
    |
    | Fonte da verdade do pagamento é o Asaas; o status local é apenas espelho
    | por webhook. TODAS as credenciais vivem no .env — nunca no código:
    |   ASAAS_ENV=sandbox|prod
    |   ASAAS_API_KEY=...            (chave de API da conta Asaas)
    |   ASAAS_WEBHOOK_TOKEN=...      (token do header asaas-access-token)
    |   ASAAS_BASE_URL=...           (opcional; default derivado de ASAAS_ENV)
    |
    */
    'asaas' => [
        'env' => env('ASAAS_ENV', 'sandbox'),
        'api_key' => env('ASAAS_API_KEY'),
        'webhook_token' => env('ASAAS_WEBHOOK_TOKEN'),
        'base_url' => env('ASAAS_BASE_URL', env('ASAAS_ENV', 'sandbox') === 'prod'
            ? 'https://api.asaas.com/v3'
            : 'https://api-sandbox.asaas.com/v3'),
        'timeout' => (int) env('ASAAS_TIMEOUT', 20),
    ],

    /*
    |--------------------------------------------------------------------------
    | OpenAI — Módulo Insight IA
    |--------------------------------------------------------------------------
    |
    | Configuração da geração de insights estratégicos por município.
    | A chave já vive no .env como CHATGPT_KEY (histórico do projeto).
    | Modelo/params são configuráveis porque famílias diferentes de modelo
    | tratam response_format / temperature / max_tokens de formas distintas.
    |
    */
    'openai' => [
        'key' => env('CHATGPT_KEY'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        'model' => env('OPENAI_MODEL', 'gpt-5.4-mini'),
        'temperature' => (float) env('OPENAI_TEMPERATURE', 0.3),
        'max_tokens' => (int) env('OPENAI_MAX_TOKENS', 3000),
        'timeout' => (int) env('OPENAI_TIMEOUT', 30),

        // Modelos da família gpt-5 (Chat Completions) rejeitam "temperature" e
        // exigem "max_completion_tokens" em vez de "max_tokens" — controlam o
        // esforço de raciocínio por este parâmetro (baixo/médio/alto).
        'reasoning_effort' => env('OPENAI_REASONING_EFFORT', 'low'),

        // Versão lógica do prompt/schema — usada para auditoria e cache.
        'versao_prompt' => env('OPENAI_VERSAO_PROMPT', 'insight-municipio-v2'),

        // LGPD: quando true, substitui nomes próprios por rótulos no dossiê
        // enviado à OpenAI (ex.: "Prefeito aliado"). Default: nomes reais.
        'pseudonimizar' => (bool) env('OPENAI_PSEUDONIMIZAR', false),

        // Coeficiente de transferência do "potencial de votos" (parâmetro de
        // negócio, ajustável pelo gabinete). NÃO hardcoded no service.
        'transferencia_min' => (float) env('OPENAI_TRANSFERENCIA_MIN', 0.10),
        'transferencia_max' => (float) env('OPENAI_TRANSFERENCIA_MAX', 0.25),

        // Cache do insight (horas) + cooldown do botão "Regenerar" (segundos).
        'cache_horas' => (int) env('OPENAI_CACHE_HORAS', 24),
        'cooldown_segundos' => (int) env('OPENAI_COOLDOWN_SEGUNDOS', 60),
    ],

];
