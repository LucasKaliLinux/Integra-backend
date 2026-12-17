<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// IMPORTANTE: na hospedagem compartilhada (Hostinger) a função proc_open está
// desabilitada. Schedule::command() roda o comando num SUBPROCESSO via
// Symfony Process::fromShellCommandline() (Event::execute()), que depende de
// proc_open — então schedule:run falha no servidor ("The Process class relies
// on proc_open..."). Schedule::call() com um closure roda o comando NO MESMO
// processo (CallbackEvent::execute() usa $container->call), sem proc_open.
// Em closure, withoutOverlapping() SÓ funciona com um ->name() (o mutex usa a
// descrição; sem name vira no-op).

// Log de Atividades: encerra por inferência sessões inativas há +30 min.
Schedule::call(fn () => Artisan::call('atividades:fechar-sessoes-inativas'))
    ->name('atividades-fechar-sessoes-inativas')->everyTenMinutes()->withoutOverlapping();

// Onboarding: expira diariamente os trials vencidos.
Schedule::call(fn () => Artisan::call('trials:expirar'))
    ->name('trials-expirar')->dailyAt('03:00');

// Onboarding: remove diariamente os pré-cadastros abandonados (libera o e-mail).
Schedule::call(fn () => Artisan::call('onboarding:limpar-pre-cadastros'))
    ->name('onboarding-limpar-pre-cadastros')->dailyAt('03:30');

// Radar de Notícias: coleta síncrona dos feeds RSS (cron do Hostinger).
Schedule::call(fn () => Artisan::call('radar:coletar'))
    ->name('radar-coletar')->hourly()->withoutOverlapping();

// Feed de atividade da equipe: expurga diariamente registros com +90 dias.
Schedule::call(fn () => Artisan::call('feed:expurgar'))
    ->name('feed-expurgar')->dailyAt('04:00');

// Ranking de lideranças: recalcula e cacheia a pontuação diariamente (após feed:expurgar).
Schedule::call(fn () => Artisan::call('liderancas:atualizar-pontuacao'))
    ->name('liderancas-atualizar-pontuacao')->dailyAt('04:15');

// Radar de Notícias: deleta diariamente notícias com +30 dias (created_at).
Schedule::call(fn () => Artisan::call('noticias:limpar'))
    ->name('noticias-limpar')->dailyAt('04:30');
