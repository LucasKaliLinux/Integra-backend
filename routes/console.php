<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Log de Atividades: encerra por inferência sessões inativas há +30 min.
Schedule::command('atividades:fechar-sessoes-inativas')->everyTenMinutes();

// Onboarding: expira diariamente os trials vencidos.
Schedule::command('trials:expirar')->dailyAt('03:00');

// Onboarding: remove diariamente os pré-cadastros abandonados (libera o e-mail).
Schedule::command('onboarding:limpar-pre-cadastros')->dailyAt('03:30');

// Radar de Notícias: coleta síncrona dos feeds RSS (cron do Hostinger).
Schedule::command('radar:coletar')->hourly()->withoutOverlapping();

// Feed de atividade da equipe: expurga diariamente registros com +90 dias.
Schedule::command('feed:expurgar')->dailyAt('04:00');
