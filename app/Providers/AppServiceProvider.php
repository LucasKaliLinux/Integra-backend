<?php

namespace App\Providers;

use App\Listeners\RegistrarLogin;
use App\Listeners\RegistrarLoginFalha;
use App\Listeners\RegistrarLogout;
use App\Models\Acao;
use App\Models\Compromisso;
use App\Models\Lideranca;
use App\Models\User;
use App\Observers\AcaoObserver;
use App\Observers\CompromissoObserver;
use App\Observers\LiderancaObserver;
use App\Services\Gabinete\PlanoCatalogo;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Date::setLocale('pt_BR');
        Acao::observe(AcaoObserver::class); // ⬅️ ADICIONA AQUI
        Lideranca::observe(LiderancaObserver::class);
        Compromisso::observe(CompromissoObserver::class);

        // Rate limiting do login: 5 tentativas/min por combinação e-mail + IP.
        // Evita força bruta sem que um atacante consiga bloquear um usuário
        // legítimo batendo só no IP dele (ou contornar o limite trocando de IP).
        RateLimiter::for('login', function (Request $request) {
            $email = Str::lower((string) $request->input('email'));

            return Limit::perMinute(5)->by($email.'|'.$request->ip());
        });

        // Log de Atividades: eventos de auth do gabinete (fora do grupo client).
        Event::listen(Login::class, RegistrarLogin::class);
        Event::listen(Logout::class, RegistrarLogout::class);
        Event::listen(Failed::class, RegistrarLoginFalha::class);

        $this->configurarRateLimitersOnboarding();
        $this->configurarGatesPlano();
        $this->configurarLinkVerificacaoEmail();
    }

    /**
     * Faz o link de verificação de e-mail apontar para o FRONTEND (não para a
     * API, que devolveria JSON cru). Preservamos os query params de assinatura
     * (expires + signature) EXATAMENTE como o Laravel os gera para a rota da
     * API — o frontend só repassa esses params ao GET /api/email/verify/....,
     * que continua sendo quem valida a assinatura.
     */
    private function configurarLinkVerificacaoEmail(): void
    {
        VerifyEmail::createUrlUsing(function ($notifiable) {
            $id = $notifiable->getKey();
            $hash = sha1($notifiable->getEmailForVerification());

            // Assinatura RELATIVA (absolute: false): ignora host/porta/scheme.
            // A API é servida em 127.0.0.1:8000 mas o APP_URL pode ser outro
            // host, e o frontend (host distinto) repassa a assinatura à API —
            // uma assinatura absoluta recalcularia o HMAC sobre o host errado e
            // daria 403 em todo link real. Relativa vale em qualquer host.
            $urlApi = URL::temporarySignedRoute(
                'verification.verify',
                Carbon::now()->addMinutes((int) config('onboarding.verificacao_expira_minutos', 60)),
                ['id' => $id, 'hash' => $hash],
                absolute: false,
            );

            // Reaproveita expires+signature intactos; troca só o host/base pela
            // página intermediária do frontend.
            $query = parse_url($urlApi, PHP_URL_QUERY);
            $base = rtrim((string) config('onboarding.frontend_url'), '/');

            return "{$base}/verificar-email/{$id}/{$hash}".($query ? "?{$query}" : '');
        });

        // "Esqueci minha senha" e convite compartilham a mesma página do frontend
        // (/definir-senha/{token}). Mantém o link do e-mail longe da API crua.
        ResetPassword::createUrlUsing(function ($notifiable, string $token) {
            $base = rtrim((string) config('onboarding.frontend_url'), '/');

            return "{$base}/definir-senha/{$token}?email=".urlencode($notifiable->getEmailForPasswordReset());
        });
    }

    /**
     * Rate limiters do onboarding/assinatura. Todos dependem do TrustProxies
     * (C1) já configurado para que $request->ip() seja o IP real do cliente.
     */
    private function configurarRateLimitersOnboarding(): void
    {
        // Cadastro público: no máximo 5 tentativas por hora por IP.
        RateLimiter::for('register', function (Request $request) {
            return Limit::perHour(5)->by($request->ip());
        });

        // Reenvio de verificação de e-mail: 1/min E 5/h, por usuário+IP.
        RateLimiter::for('verify-resend', function (Request $request) {
            $chave = ($request->user()?->id ?? 'guest').'|'.$request->ip();

            return [
                Limit::perMinute(1)->by($chave),
                Limit::perHour(5)->by($chave),
            ];
        });

        // Checkout (criação de assinatura no Asaas): por usuário autenticado.
        RateLimiter::for('checkout', function (Request $request) {
            return Limit::perMinute(3)->by((string) ($request->user()?->id ?? $request->ip()));
        });

        // Webhook do Asaas: throttle generoso por IP para absorver rajadas
        // legítimas de reentrega, mas conter flood.
        RateLimiter::for('asaas-webhook', function (Request $request) {
            return Limit::perMinute(120)->by($request->ip());
        });

        // Redefinição/solicitação de senha: por e-mail+IP para conter abuso.
        RateLimiter::for('reset-password', function (Request $request) {
            $chave = Str::lower((string) $request->input('email')).'|'.$request->ip();

            return [
                Limit::perMinute(5)->by($chave),
                Limit::perHour(20)->by($chave),
            ];
        });
    }

    /**
     * Gates de plano. FALHAM FECHADO.
     *
     * `recurso-pro`: acesso às features PRO-only (IA/Insight e export PDF).
     * Agora decidido por CAPABILITY (o gabinete tem alguma feature liberada?),
     * derivada do catálogo em config/planos.php — não por `plano ∈ {pro,cortesia}`
     * hardcoded. A regra de status (precisa estar ativo) segue embutida na
     * resolução de capabilities (PlanoCatalogo::recursos).
     *
     * `acessar-billing`: a aba Cobrança é do chefe de gabinete — só o papel
     * `admin` (super_admin também, por conveniência operacional).
     */
    private function configurarGatesPlano(): void
    {
        Gate::define('recurso-pro', function (User $user) {
            if ($user->hasRole('super_admin')) {
                return true;
            }

            $gabinete = $user->deputado?->gabinete;

            if (! $gabinete) {
                return false;
            }

            // Tem PELO MENOS uma capability liberada = tem acesso PRO. Hoje todas
            // as features do catálogo são PRO-only, então não-vazio == acesso PRO.
            // PlanoCatalogo::recursos já considera suspensão (nunca libera com
            // suspensao !== null, mesmo status=ativo).
            return PlanoCatalogo::recursos($gabinete) !== [];
        });

        Gate::define('acessar-billing', function (User $user) {
            return $user->hasAnyRole(['admin', 'super_admin']);
        });
    }

    public function register(): void
    {
        //
    }
}
