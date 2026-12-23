<?php

use App\Http\Controllers\AcaoController;
use App\Http\Controllers\AcaoFotoController;
use App\Http\Controllers\AgendaAniversarioController;
use App\Http\Controllers\AniversarioController;
use App\Http\Controllers\AniversarioMunicipioController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CampanhaMaterialController;
use App\Http\Controllers\CampanhaMaterialTipoController;
use App\Http\Controllers\CampanhaPoliticoController;
use App\Http\Controllers\CompromissoController;
use App\Http\Controllers\EstrategiaController;
use App\Http\Controllers\EstrategiaLiderancaController;
use App\Http\Controllers\EstrategiaMunicipioController;
use App\Http\Controllers\ExportAcaoController;
use App\Http\Controllers\FeedController;
use App\Http\Controllers\ImportAcaoController;
use App\Http\Controllers\InsightMunicipioController;
use App\Http\Controllers\LiderancaController;
use App\Http\Controllers\NotificacaoClienteController;
use App\Http\Controllers\Onboarding\AsaasWebhookController;
use App\Http\Controllers\Onboarding\AssinaturaController;
use App\Http\Controllers\Onboarding\DeputadoDisponivelController;
use App\Http\Controllers\Onboarding\EmailVerificationController;
use App\Http\Controllers\Onboarding\PasswordResetController;
use App\Http\Controllers\Onboarding\PlanoController;
use App\Http\Controllers\Onboarding\RegisterController;
use App\Http\Controllers\Onboarding\SolicitacaoAcessoController;
use App\Http\Controllers\Onboarding\TermoVigenteController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RadarController;
use App\Http\Controllers\ResumoHojeController;
use App\Http\Controllers\ReuniaoLiderancaController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SuperAdmin\AtividadeController;
use App\Http\Controllers\SuperAdmin\CargoController;
use App\Http\Controllers\SuperAdmin\CategoriaInvestimentoController;
use App\Http\Controllers\SuperAdmin\ClassificacaoController;
use App\Http\Controllers\SuperAdmin\DashboardController;
use App\Http\Controllers\SuperAdmin\DeputadoController;
use App\Http\Controllers\SuperAdmin\EsferaGovernoController;
use App\Http\Controllers\SuperAdmin\GabineteController;
use App\Http\Controllers\SuperAdmin\MunicipioController;
use App\Http\Controllers\SuperAdmin\NotificacaoController;
use App\Http\Controllers\SuperAdmin\OrgaoGovernoController;
use App\Http\Controllers\SuperAdmin\RadarFonteController;
use App\Http\Controllers\SuperAdmin\SolicitacaoAcessoController as SuperSolicitacaoAcessoController;
use App\Http\Controllers\SuperAdmin\StatusAcaoController;
use App\Http\Controllers\SuperAdmin\StatusController;
use App\Http\Controllers\SuperAdmin\TermoController;
use App\Http\Controllers\SuperAdmin\TipoAcaoController;
use App\Http\Controllers\SuperAdmin\TipoOrgaoController;
use App\Http\Controllers\UserManagementController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

/*
|--------------------------------------------------------------------------
| Onboarding / Assinatura — rotas PÚBLICAS
|--------------------------------------------------------------------------
*/
// Cadastro público (fluxo semi-automático).
Route::post('/register', [RegisterController::class, 'store'])->middleware('throttle:register');

// Busca de deputados reivindicáveis (não enumera quem já tem gabinete).
Route::get('/deputados/disponiveis', [DeputadoDisponivelController::class, 'index']);

// Solicitar acesso a um gabinete existente — PÚBLICO (visitante sem conta).
Route::post('/solicitar-acesso', [SolicitacaoAcessoController::class, 'storePublico'])
    ->middleware('throttle:register');

// Termo de uso vigente (para o cadastro exibir o que está sendo aceito).
Route::get('/termos/vigente', [TermoVigenteController::class, 'show']);

// Redefinição de senha (convite de acesso e "esqueci minha senha").
Route::post('/reset-password', [PasswordResetController::class, 'reset'])
    ->middleware('throttle:reset-password');
Route::post('/forgot-password', [PasswordResetController::class, 'forgot'])
    ->middleware('throttle:reset-password');

// Verificação de e-mail por link assinado nativo (expira ~60min). Assinatura
// RELATIVA (`signed:relative`): a SPA e a API vivem em hosts distintos e o
// frontend repassa a assinatura à API — validar absoluto daria 403 por
// divergência de host/porta. O hash sha1(email) checado no controller é defesa
// adicional sobre id+hash e permanece.
Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
    ->middleware(['signed:relative', 'throttle:6,1'])
    ->name('verification.verify');

// Webhook do Asaas (autenticado por header asaas-access-token, não por sanctum).
Route::post('/webhooks/asaas', [AsaasWebhookController::class, 'handle'])
    ->middleware('throttle:asaas-webhook');

// Streaming da foto da seção "Trabalho" (disco privado). PÚBLICA de propósito:
// a URL vai num <img src>, que não trafega bearer. Protegida por assinatura
// temporária (`signed`) gerada SÓ em queries escopadas do dono; o controller
// ainda revalida o deputado_id embutido (defesa em profundidade).
Route::get('/trabalho/fotos/{foto}/arquivo', [AcaoFotoController::class, 'arquivo'])
    ->middleware('signed')
    ->name('trabalho.foto.arquivo');

Route::middleware(['auth:sanctum', 'active'])->group(function () {
    // Reenvio do link de verificação (throttle por usuário+IP).
    Route::post('/email/verify/resend', [EmailVerificationController::class, 'resend'])
        ->middleware('throttle:verify-resend');

    // Solicitar acesso a um gabinete existente — fora do middleware `client`
    // porque o solicitante pode ainda não ter gabinete próprio. Exige e-mail
    // verificado: o fluxo legítimo (perdedor da corrida / deputado já com
    // gabinete) já verificou; barra pré-cadastros não verificados (anti-spam).
    Route::post('/me/solicitar-acesso', [SolicitacaoAcessoController::class, 'store'])
        ->middleware('verified');

    // Solicitar acesso ao gabinete do PRÓPRIO título pretendido — para o
    // perdedor da corrida de materialização (autenticado, verificado, sem
    // gabinete). Título vem do usuário logado, nunca do body (sem IDOR).
    Route::post('/me/solicitar-acesso-pretendido', [SolicitacaoAcessoController::class, 'storePretendido'])
        ->middleware('verified');

    // Rotas de perfil amplo
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::put('/profile', [ProfileController::class, 'updateProfile'])->middleware('registrar.atividade');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->middleware('registrar.atividade');

    Route::get('/municipios', [MunicipioController::class, 'index']);

    Route::get('/classificacoes', [ClassificacaoController::class, 'index']);
    Route::get('/classificacoes/{classificacao}/cargos', [CargoController::class, 'porClassificacao']);

    Route::get('/esferas-governo', [EsferaGovernoController::class, 'index']);
    Route::get('/tipos-orgao', [TipoOrgaoController::class, 'index']);

    Route::get('/orgaos-governo', [OrgaoGovernoController::class, 'index']);
    Route::get('/orgaos-governo/{id}', [OrgaoGovernoController::class, 'show']);

    Route::get('/categorias-investimento', [CategoriaInvestimentoController::class, 'index']);
    Route::get('/tipos-acao', [TipoAcaoController::class, 'index']);
    Route::get('/status-acao', [StatusAcaoController::class, 'index']);
    Route::get('/cargos', [CargoController::class, 'index']);

    Route::middleware(['client', 'registrar.atividade'])->group(function () {
        // --- Onboarding / conversão (NÃO passa pelo gate `plano`) ---
        // Estas rotas PRECISAM continuar acessíveis a quem está trial_expirado /
        // reprovado_trial / assinatura_pendente para poder assinar o PRO. Por isso
        // ficam FORA do middleware `plano` (só `client`).
        Route::post('/me/plano', [PlanoController::class, 'escolher'])->middleware('can:acessar-billing');
        Route::post('/me/plano/voltar', [PlanoController::class, 'voltar'])->middleware('can:acessar-billing');
        Route::post('/me/checkout', [PlanoController::class, 'checkout'])->middleware(['throttle:checkout', 'can:acessar-billing']);
        // Aba Cobrança (snapshot de assinatura) — só o admin do gabinete (billing).
        Route::get('/me/assinatura', [AssinaturaController::class, 'show'])->middleware('can:acessar-billing');
        Route::get('/me/solicitacoes', [SolicitacaoAcessoController::class, 'pendentes']);
        Route::patch('/me/solicitacoes/{id}/decidir', [SolicitacaoAcessoController::class, 'decidir']);

        Route::get('/me/metadata', [AuthController::class, 'metadata']);

        // --- Recursos de negócio: exigem gabinete com acesso liberado ---
        Route::middleware('plano')->group(function () {
            Route::get('/me/dashboard', [AuthController::class, 'dashboard']);
            Route::get('/me/aniversarios', [AniversarioController::class, 'index']);
            Route::get('/me/aniversarios/municipios', [AniversarioMunicipioController::class, 'index']);

            // Aniversários (lideranças + municípios) achatados para o calendário
            // da Agenda — janela [de, ate], recorrência expandida em PHP.
            Route::get('/me/agenda/aniversarios', [AgendaAniversarioController::class, 'index']);

            // Radar de Notícias: feed escopado pelo deputado do usuário.
            Route::get('/me/radar', [RadarController::class, 'index']);
            // Catálogo (global) de fontes monitoradas — transparência no painel.
            Route::get('/me/radar/fontes', [RadarController::class, 'fontes']);

            // Feed de atividade da equipe (Sala de Situação) — escopado pelo
            // deputado do usuário. Visível a todos os papéis client.
            Route::get('/me/feed', [FeedController::class, 'index']);

            // Resumo do dia (hero da Sala de Situação): contadores achatados de
            // compromissos, aniversários, citações do nome e ações movimentadas
            // HOJE. Escopo estrito por deputado_id do usuário autenticado.
            Route::get('/me/resumo-hoje', [ResumoHojeController::class, 'index']);

            // Busca universal (dropdown da Sala de Situação): ações, lideranças,
            // municípios e compromissos. Escopo estrito por deputado_id.
            Route::get('/me/search', [SearchController::class, 'index']);

            // Seção "Trabalho": galeria agregada de fotos (todas as ações do
            // deputado), paginada e filtrável. Escopo estrito por deputado_id.
            Route::get('/me/trabalho/fotos', [AcaoFotoController::class, 'galeria']);

            // Seção "Trabalho": álbuns (agregado POR AÇÃO) — capa, total de fotos
            // e participantes distintos. Mesmos filtros/escopo da galeria.
            Route::get('/me/trabalho/albuns', [AcaoFotoController::class, 'albuns']);
        });

        // Gestão de equipe é OPERACIONAL: exige gabinete com acesso liberado
        // (trial_expirado e demais estados não-liberados ficam de fora).
        Route::prefix('users')->middleware('plano')->group(function () {
            Route::get('/', [UserManagementController::class, 'index']);
            Route::post('/', [UserManagementController::class, 'store']);
            Route::put('/{id}', [UserManagementController::class, 'update']);
            Route::patch('/{id}/toggle-status', [UserManagementController::class, 'toggleStatus']);
            Route::delete('/{id}', [UserManagementController::class, 'destroy']);
        });

        Route::prefix('/me/estrategia')->middleware('plano')->group(function () {

            Route::prefix('/lideranca')->group(function () {
                // Foto global do candidato (store candidato_fotos). Antes de `/{id}`
                // para o segmento literal `foto` não ser capturado como municipio.
                Route::get('/foto/{sequencial}', [EstrategiaLiderancaController::class, 'foto']);
                Route::get('/{id}', [EstrategiaLiderancaController::class, 'index']);
                Route::get('/{id}/selecionados', [EstrategiaLiderancaController::class, 'selecionados']);
                Route::post('/', [EstrategiaLiderancaController::class, 'store']);
            });

            Route::prefix('/municipios')->group(function () {

                Route::get('/', [EstrategiaController::class, 'index']);
                Route::get('/portifolio', [EstrategiaController::class, 'portifolio']);
                Route::get('/selecionados', [EstrategiaController::class, 'selecionados']);
                Route::get('/auto', [EstrategiaController::class, 'autoSelect']);
                Route::get('/mapa', [EstrategiaController::class, 'mapa']);
                Route::post('/', [EstrategiaController::class, 'update']);

                Route::prefix('/{municipio}')->group(function () {
                    Route::get('/', [EstrategiaMunicipioController::class, 'show']);
                    Route::get('/overview', [EstrategiaMunicipioController::class, 'overview']);
                    Route::get('/eleitoral', [EstrategiaMunicipioController::class, 'eleitoral']);
                    Route::get('/estrutura', [EstrategiaMunicipioController::class, 'estrutura']);
                    Route::get('/acoes', [EstrategiaMunicipioController::class, 'acoes']);
                    Route::get('/historico', [EstrategiaMunicipioController::class, 'historico']);
                    Route::get('/resumo-mapa', [EstrategiaMunicipioController::class, 'resumoMapa']);

                    // Insight IA — kill switch global (INSIGHT_ATIVO no .env) e,
                    // quando ligado, ainda sujeito ao gate de plano PRO-only
                    // (Gate recurso-pro). Os dois controles coexistem.
                    if (config('insight.ativo')) {
                        Route::get('/insight', [InsightMunicipioController::class, 'show'])
                            ->middleware('can:recurso-pro');
                        Route::post('/insight', [InsightMunicipioController::class, 'store'])
                            ->middleware('can:recurso-pro');
                    }
                });
            });
        });

        Route::prefix('/acoes')->middleware('plano')->group(function () {
            // Upload de instrumento
            Route::post('/{id}/upload-instrumento', [AcaoController::class, 'uploadInstrumento']);
            Route::delete('/{id}/instrumento', [AcaoController::class, 'deleteInstrumento']);
            Route::get('/{id}/instrumento', [AcaoController::class, 'downloadInstrumento']);

            // Fotos da ação (seção "Trabalho") — escopo por deputado + authorize.
            Route::get('/{id}/fotos', [AcaoFotoController::class, 'index']);
            Route::post('/{id}/fotos', [AcaoFotoController::class, 'store']);
            Route::patch('/{id}/fotos/{foto}', [AcaoFotoController::class, 'update']);
            Route::delete('/{id}/fotos/{foto}', [AcaoFotoController::class, 'destroy']);

            // upload de ações
            Route::post('/import', [ImportAcaoController::class, 'store']);
            Route::get('/import/{id}', [ImportAcaoController::class, 'show']);
            Route::get('/imports', [ImportAcaoController::class, 'index']);

            // Exportação PDF — feature PRO-only (Gate recurso-pro).
            Route::post('/exportar-pdf', [ExportAcaoController::class, 'store'])
                ->middleware('can:recurso-pro');
            Route::get('/exports/{id}', [ExportAcaoController::class, 'show']);
            Route::get('/exports/{id}/download', [ExportAcaoController::class, 'download']);
            Route::get('/exports', [ExportAcaoController::class, 'index']);
        });

        // Notificações também são operacionais (trial_expirado não lê/gerencia).
        Route::prefix('notificacoes')->middleware('plano')->group(function () {
            Route::get('/', [NotificacaoClienteController::class, 'index']);
            Route::post('/mark-all-read', [NotificacaoClienteController::class, 'markAllAsRead']);
            Route::get('/unread-count', [NotificacaoClienteController::class, 'unreadCount']);
        });

        Route::middleware('plano')->group(function () {
            Route::apiResource('acoes', AcaoController::class);

            // Lideranças com autocomplete por município (para participantes de compromissos)
            Route::get('/liderancas/por-municipio', [LiderancaController::class, 'porMunicipio']);

            // Mapa de calor de lideranças (agregação por município). Antes do
            // apiResource para não colidir com /liderancas/{lideranca}.
            Route::get('/liderancas/mapa', [LiderancaController::class, 'mapa']);

            // Foto da liderança (disco privado, serving autorizado). Antes do
            // apiResource para precedência explícita das rotas customizadas.
            Route::post('/liderancas/{id}/foto', [LiderancaController::class, 'uploadFoto']);
            Route::delete('/liderancas/{id}/foto', [LiderancaController::class, 'deleteFoto']);
            Route::get('/liderancas/{id}/foto', [LiderancaController::class, 'fotoShow']);

            Route::apiResource('liderancas', LiderancaController::class);

            // Histórico de reuniões com lideranças (Item 3 — validação).
            Route::apiResource('reunioes-liderancas', ReuniaoLiderancaController::class)
                ->only(['index', 'store', 'destroy']);

            // Agenda do gabinete (calendário / compromissos).
            // Atualização rápida só do status (toggle) — antes do apiResource.
            Route::patch('/compromissos/{id}/status', [CompromissoController::class, 'atualizarStatus']);
            Route::apiResource('compromissos', CompromissoController::class)
                ->only(['index', 'store', 'show', 'update', 'destroy']);
        });

        // Módulo temporário de campanha eleitoral — só registrado com a
        // feature flag ligada (CAMPANHA_ATIVA no .env).
        if (config('campanha.ativo')) {
            Route::prefix('campanha')->middleware('plano')->group(function () {
                Route::apiResource('politicos', CampanhaPoliticoController::class);
                Route::apiResource('tipos-material', CampanhaMaterialTipoController::class);
                Route::apiResource('materiais', CampanhaMaterialController::class);
            });
        }
    });

    Route::prefix('super-admin')->middleware('super_admin')->group(function () {
        // Route::middleware('super_admin')->group(function () {
        // Dashboard
        Route::get('/dashboard', [DashboardController::class, 'index']);

        // Status dos serviços
        Route::get('/status', [StatusController::class, 'index']);

        // Gabinetes — fila/aprovação de trial e revisão interna (antifraude).
        Route::prefix('gabinetes')->group(function () {
            Route::get('/trial-pendentes', [GabineteController::class, 'filaTrial']);
            Route::get('/revisao-pendentes', [GabineteController::class, 'revisaoPendentes']);
            Route::patch('/{id}/aprovar-trial', [GabineteController::class, 'aprovarTrial']);
            Route::patch('/{id}/reprovar-trial', [GabineteController::class, 'reprovarTrial']);
            Route::patch('/{id}/revisao', [GabineteController::class, 'revisao']);
        });

        // Termos de uso (CRUD).
        Route::prefix('termos')->group(function () {
            Route::get('/', [TermoController::class, 'index']);
            Route::get('/{id}', [TermoController::class, 'show']);
            Route::post('/', [TermoController::class, 'store']);
            Route::put('/{id}', [TermoController::class, 'update']);
            Route::delete('/{id}', [TermoController::class, 'destroy']);
        });

        // Solicitações de acesso — fallback do super_admin.
        Route::prefix('solicitacoes-acesso')->group(function () {
            Route::get('/', [SuperSolicitacaoAcessoController::class, 'index']);
            Route::patch('/{id}/decidir', [SuperSolicitacaoAcessoController::class, 'decidir']);
        });

        // Categorias
        Route::prefix('categorias')->group(function () {
            Route::post('/', [CategoriaInvestimentoController::class, 'store']);
            Route::put('/{id}', [CategoriaInvestimentoController::class, 'update']);
            Route::delete('/{id}', [CategoriaInvestimentoController::class, 'destroy']);
        });

        // Órgãos
        Route::prefix('orgaos-governo')->group(function () {
            Route::post('/', [OrgaoGovernoController::class, 'store']);
            Route::put('/{id}', [OrgaoGovernoController::class, 'update']);
            Route::delete('/{id}', [OrgaoGovernoController::class, 'destroy']);
        });

        // Deputados
        Route::prefix('deputados')->group(function () {
            Route::get('/search/name', [DeputadoController::class, 'searchByName']);
            Route::get('/search/titulo', [DeputadoController::class, 'searchByTitulo']);
            Route::get('/', [DeputadoController::class, 'index']);
            Route::post('/', [DeputadoController::class, 'store']);
            Route::get('/{id}', [DeputadoController::class, 'show']);
            Route::put('/{id}', [DeputadoController::class, 'update']);
            Route::patch('/{id}/toggle-status', [DeputadoController::class, 'toggleStatus']);
            Route::delete('/{id}', [DeputadoController::class, 'destroy']);
            Route::post('/{id}/create-admin', [DeputadoController::class, 'createAdminUser']);

            // Log de Atividades (inteligência de uso do gabinete)
            Route::get('/{id}/atividades', [AtividadeController::class, 'index']);
            Route::get('/{id}/atividades/timeline', [AtividadeController::class, 'timeline']);
        });

        // Radar de Notícias — catálogo GLOBAL de fontes/feeds RSS.
        Route::prefix('radar/fontes')->group(function () {
            Route::get('/', [RadarFonteController::class, 'index']);
            Route::post('/', [RadarFonteController::class, 'store']);
            Route::post('/preview', [RadarFonteController::class, 'preview']);
            Route::get('/{id}', [RadarFonteController::class, 'show']);
            Route::put('/{id}', [RadarFonteController::class, 'update']);
            Route::patch('/{id}/toggle', [RadarFonteController::class, 'toggle']);
            Route::delete('/{id}', [RadarFonteController::class, 'destroy']);
        });

        // Notificações
        Route::prefix('notificacoes')->group(function () {
            Route::get('/', [NotificacaoController::class, 'index']);
            Route::post('/', [NotificacaoController::class, 'store']);
            Route::get('/{id}', [NotificacaoController::class, 'show']);
            Route::delete('/{id}', [NotificacaoController::class, 'destroy']);
        });
    });
});
