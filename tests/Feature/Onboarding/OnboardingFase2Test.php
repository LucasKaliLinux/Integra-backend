<?php

namespace Tests\Feature\Onboarding;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Enums\RevisaoInterna;
use App\Models\Deputado;
use App\Models\Gabinete;
use App\Models\SolicitacaoAcesso;
use App\Models\Termo;
use App\Models\User;
use App\Notifications\ConviteAcessoGabinete;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OnboardingFase2Test extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super_admin', 'admin', 'manager', 'cabinet'] as $papel) {
            Role::firstOrCreate(['name' => $papel, 'guard_name' => 'web']);
        }

        // Evita consumir o rate limiter 'register' compartilhado por IP.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function titulo(): string
    {
        return (string) fake()->unique()->numerify('############');
    }

    private function criarGabinete(GabineteStatus $status, GabinetePlano $plano, RevisaoInterna $revisao = RevisaoInterna::NaoAplicavel): Gabinete
    {
        $deputado = Deputado::create([
            'titulo_eleitoral' => $this->titulo(),
            'nome' => 'Dep '.uniqid(),
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);

        // Gabinete criado EXPLICITAMENTE (Fase F: sem observer implícito).
        $gabinete = new Gabinete(['deputado_id' => $deputado->id]);
        $gabinete->status = $status;
        $gabinete->plano = $plano;
        $gabinete->revisao_interna = $revisao;
        $gabinete->save();

        return $gabinete;
    }

    private function usuario(Gabinete $gabinete, string $papel = 'admin'): User
    {
        $user = User::factory()->create(['deputado_id' => $gabinete->deputado_id, 'ativo' => true]);
        $user->assignRole($papel);

        return $user;
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create(['ativo' => true]);
        $user->assignRole('super_admin');

        return $user;
    }

    // 1) Link de verificação aponta para o frontend, preservando a assinatura.
    public function test_link_verificacao_aponta_para_frontend_com_assinatura(): void
    {
        config()->set('onboarding.frontend_url', 'https://painel.example');

        $user = User::factory()->create();
        $mail = (new VerifyEmail)->toMail($user);

        $this->assertStringStartsWith("https://painel.example/verificar-email/{$user->id}/", $mail->actionUrl);
        $this->assertStringContainsString('signature=', $mail->actionUrl);
        $this->assertStringContainsString('expires=', $mail->actionUrl);
    }

    // 1b) A validade do link respeita config('onboarding.verificacao_expira_minutos').
    public function test_validade_do_link_respeita_config_onboarding(): void
    {
        $this->travelTo(now()->startOfSecond());
        config()->set('onboarding.frontend_url', 'https://painel.example');
        // Knob RELIGADO: 5 min (não mais o fallback fixo de 60).
        config()->set('onboarding.verificacao_expira_minutos', 5);

        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);

        $dentro = User::factory()->unverified()->create(['deputado_id' => $gabinete->deputado_id, 'ativo' => true]);
        $fora = User::factory()->unverified()->create(['deputado_id' => $gabinete->deputado_id, 'ativo' => true]);

        $apiUrl = function (User $u): string {
            $action = (new VerifyEmail)->toMail($u)->actionUrl;
            parse_str((string) parse_url($action, PHP_URL_QUERY), $params);

            // Prova direta do fio: expira em 5 min (config), não 60 (fallback antigo).
            $this->assertEquals(now()->addMinutes(5)->timestamp, (int) $params['expires']);

            return "/api/email/verify/{$u->id}/".sha1($u->email).'?'.http_build_query($params);
        };

        $urlDentro = $apiUrl($dentro);
        $urlFora = $apiUrl($fora);

        // Dentro da janela (4 min < 5): assinatura válida → verifica (200).
        $this->travel(4)->minutes();
        $this->getJson($urlDentro)->assertOk();

        // Fora da janela (6 min > 5): assinatura expirada → rejeitado (403).
        $this->travel(2)->minutes();
        $this->getJson($urlFora)->assertStatus(403);
    }

    // 1c) Robustez a host: o link (assinatura RELATIVA) validado quando a
    // requisição chega por um host DIFERENTE do APP_URL — exatamente o cenário
    // real (API em 127.0.0.1:8000 vs APP_URL localhost:80) que a assinatura
    // absoluta quebrava com 403. Se alguém reverter para absoluto (geração ou
    // validação), este teste volta a falhar.
    public function test_link_relativo_valida_em_host_diferente_do_app_url(): void
    {
        config()->set('app.url', 'http://localhost'); // APP_URL "oficial" (porta 80)
        config()->set('onboarding.frontend_url', 'https://painel.example');

        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $user = User::factory()->unverified()->create(['deputado_id' => $gabinete->deputado_id, 'ativo' => true]);

        // Link gerado pelo MESMO caminho de produção (createUrlUsing → relativo).
        $action = (new VerifyEmail)->toMail($user)->actionUrl;
        parse_str((string) parse_url($action, PHP_URL_QUERY), $params);

        $path = "/api/email/verify/{$user->id}/".sha1($user->email).'?'.http_build_query($params);

        // Requisição chega por host distinto do APP_URL.
        $response = $this->withServerVariables([
            'HTTP_HOST' => '127.0.0.1:8000',
            'SERVER_PORT' => '8000',
        ])->getJson($path);

        $response->assertOk();
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    // 5) Termo vigente público.
    public function test_termo_vigente_publico_retorna_conteudo(): void
    {
        Termo::where('vigente', true)->update(['vigente' => false]);
        $termo = Termo::create(['versao' => 'pub'.uniqid(), 'conteudo' => 'Conteudo do termo', 'vigente' => true, 'publicado_em' => now()]);

        $response = $this->getJson('/api/termos/vigente');

        $response->assertOk();
        $response->assertJsonPath('versao', $termo->versao);
        $response->assertJsonPath('conteudo', 'Conteudo do termo');
    }

    public function test_termo_vigente_sem_termo_retorna_204(): void
    {
        Termo::where('vigente', true)->update(['vigente' => false]);

        $response = $this->getJson('/api/termos/vigente');

        $response->assertNoContent();
    }

    // 4) Termo completo (super admin).
    public function test_super_admin_ve_termo_completo(): void
    {
        $termo = Termo::create(['versao' => 'full'.uniqid(), 'conteudo' => 'Texto completo', 'vigente' => false]);

        $this->actingAs($this->superAdmin(), 'sanctum');
        $response = $this->getJson("/api/super-admin/termos/{$termo->id}");

        $response->assertOk();
        $response->assertJsonPath('conteudo', 'Texto completo');
        $response->assertJsonPath('versao', $termo->versao);
    }

    // 3) Fila de revisão interna do PRO.
    public function test_super_admin_lista_revisao_pendentes(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Pro, RevisaoInterna::Pendente);

        $this->actingAs($this->superAdmin(), 'sanctum');
        $response = $this->getJson('/api/super-admin/gabinetes/revisao-pendentes');

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($gabinete->id));
        // GabineteResource inclui o deputado quando eager-loaded.
        $item = collect($response->json('data'))->firstWhere('id', $gabinete->id);
        $this->assertSame('pendente', $item['revisao_interna']);
        $this->assertArrayHasKey('deputado', $item);
    }

    // 2) Solicitação pública — anti-enumeração + registro.
    public function test_solicitacao_publica_sem_gabinete_responde_generico(): void
    {
        $response = $this->postJson('/api/solicitar-acesso', [
            'nome' => 'Visitante',
            'email' => fake()->unique()->safeEmail(),
            'titulo_eleitoral' => $this->titulo(),
        ]);

        $response->assertStatus(202);
    }

    public function test_solicitacao_publica_registra_quando_ha_gabinete(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $email = fake()->unique()->safeEmail();

        $response = $this->postJson('/api/solicitar-acesso', [
            'nome' => 'Visitante Interessado',
            'email' => $email,
            'titulo_eleitoral' => $gabinete->deputado->titulo_eleitoral,
        ]);

        $response->assertStatus(202);
        $this->assertDatabaseHas('solicitacoes_acesso', [
            'gabinete_id' => $gabinete->id,
            'email' => $email,
            'user_id' => null,
            'status' => 'pendente',
        ]);
    }

    public function test_solicitacao_publica_anti_spam_por_email_e_gabinete(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $email = fake()->unique()->safeEmail();
        $titulo = $gabinete->deputado->titulo_eleitoral;

        $this->postJson('/api/solicitar-acesso', ['nome' => 'A', 'email' => $email, 'titulo_eleitoral' => $titulo])->assertStatus(202);
        $this->postJson('/api/solicitar-acesso', ['nome' => 'A', 'email' => $email, 'titulo_eleitoral' => $titulo])->assertStatus(202);

        $this->assertSame(1, SolicitacaoAcesso::where('gabinete_id', $gabinete->id)->where('email', $email)->count());
    }

    // 2) Aprovação da solicitação pública gera conta + envia convite.
    public function test_aprovacao_de_solicitacao_publica_gera_conta_e_envia_convite(): void
    {
        Notification::fake();

        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $admin = $this->usuario($gabinete, 'admin');
        $email = fake()->unique()->safeEmail();

        $solicitacao = SolicitacaoAcesso::create([
            'user_id' => null,
            'gabinete_id' => $gabinete->id,
            'nome' => 'Convidado Novo',
            'email' => $email,
            'mensagem' => 'Quero acesso',
        ]);

        $this->actingAs($admin, 'sanctum');
        $this->patchJson("/api/me/solicitacoes/{$solicitacao->id}/decidir", [
            'decisao' => 'aprovada',
            'papel' => 'cabinet',
        ])->assertOk();

        $novo = User::where('email', $email)->first();
        $this->assertNotNull($novo);
        $this->assertSame($gabinete->deputado_id, $novo->deputado_id);
        $this->assertTrue($novo->hasRole('cabinet'));
        $this->assertTrue((bool) $novo->ativo);

        Notification::assertSentTo($novo, ConviteAcessoGabinete::class);

        $this->assertDatabaseHas('solicitacoes_acesso', [
            'id' => $solicitacao->id,
            'user_id' => $novo->id,
            'status' => 'aprovada',
        ]);
    }

    public function test_admin_nao_decide_solicitacao_de_outro_gabinete(): void
    {
        $gabineteA = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $gabineteB = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $adminA = $this->usuario($gabineteA, 'admin');

        $solicitacaoB = SolicitacaoAcesso::create([
            'user_id' => null,
            'gabinete_id' => $gabineteB->id,
            'nome' => 'Alheio',
            'email' => fake()->unique()->safeEmail(),
        ]);

        $this->actingAs($adminA, 'sanctum');
        $this->patchJson("/api/me/solicitacoes/{$solicitacaoB->id}/decidir", ['decisao' => 'aprovada'])
            ->assertStatus(404);
    }
}
