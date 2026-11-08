<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // C1: confia SOMENTE nos proxies declarados em TRUSTED_PROXIES (lista de
        // IPs/CIDR separados por vírgula). NUNCA '*': confiar em qualquer proxy
        // deixaria um atacante forjar o X-Forwarded-For e falsear o IP gravado
        // nos aceites/auditorias. Sem a variável definida => confia em ninguém
        // (comportamento fail-closed: $request->ip() = IP direto da conexão).
        $proxies = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('TRUSTED_PROXIES', ''))
        )));

        $middleware->trustProxies(
            at: $proxies !== [] ? $proxies : null,
            headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_HOST
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_PORT
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO
        );

        $middleware->alias([
            'active' => \App\Http\Middleware\EnsureUserIsActive::class,
            'client' => \App\Http\Middleware\EnsureIsClient::class,
            'super_admin' => \App\Http\Middleware\EnsureIsSuperAdmin::class,
            'registrar.atividade' => \App\Http\Middleware\RegistrarAtividade::class,
            'plano' => \App\Http\Middleware\EnsurePlanoAtivo::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
