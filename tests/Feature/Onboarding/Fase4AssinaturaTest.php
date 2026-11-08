<?php

namespace Tests\Feature\Onboarding;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Enums\RevisaoInterna;
use App\Models\Deputado;
use App\Models\Gabinete;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Fase4AssinaturaTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super_admin', 'admin', 'manager', 'cabinet'] as $papel) {
            Role::firstOrCreate(['name' => $papel, 'guard_name' => 'web']);
        }
    }

    private function criarGabinete(
        GabineteStatus $status,
        GabinetePlano $plano,
        ?\DateTimeInterface $trialEndsAt = null,
        ?string $subscriptionId = null,
    ): Gabinete {
        $deputado = Deputado::create([
            'titulo_eleitoral' => (string) fake()->unique()->numerify('############'),
            'nome' => 'Dep '.uniqid(),
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);

        // Gabinete criado EXPLICITAMENTE (Fase F: sem observer implícito).
        $gabinete = new Gabinete(['deputado_id' => $deputado->id]);
        $gabinete->status = $status;
        $gabinete->plano = $plano;
        $gabinete->revisao_interna = RevisaoInterna::NaoAplicavel;
        $gabinete->trial_ends_at = $trialEndsAt;
        $gabinete->gateway_customer_id = $subscriptionId ? 'cus_x' : null;
        $gabinete->gateway_subscription_id = $subscriptionId;
        $gabinete->save();

        return $gabinete;
    }

    private function usuario(Gabinete $gabinete, string $papel = 'admin'): User
    {
        $user = User::factory()->create([
            'deputado_id' => $gabinete->deputado_id,
            'ativo' => true,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($papel);

        return $user;
    }

    // ---------- Item 1: trial_dias_restantes ----------

    public function test_trial_dias_restantes_arredonda_para_cima(): void
    {
        // Faltando 9d12h → 10 dias.
        $gabinete = $this->criarGabinete(
            GabineteStatus::Trial,
            GabinetePlano::Trial,
            now()->addDays(9)->addHours(12),
        );
        $user = $this->usuario($gabinete);

        $this->actingAs($user, 'sanctum');
        $response = $this->getJson('/api/me');

        $response->assertOk();
        $response->assertJsonPath('gabinete.trial_dias_restantes', 10);
    }

    public function test_trial_dias_restantes_null_fora_do_trial(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $user = $this->usuario($gabinete);

        $this->actingAs($user, 'sanctum');
        $response = $this->getJson('/api/me');

        $response->assertOk();
        $this->assertNull($response->json('gabinete.trial_dias_restantes'));
    }

    public function test_trial_dias_restantes_nunca_negativo(): void
    {
        $gabinete = $this->criarGabinete(
            GabineteStatus::Trial,
            GabinetePlano::Trial,
            now()->subDays(3),
        );

        $this->assertSame(0, $gabinete->trialDiasRestantes());
    }

    // ---------- Item 6: recursos (capabilities) ----------

    public function test_recursos_vazio_para_trial(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Trial, GabinetePlano::Trial, now()->addDays(20));
        $user = $this->usuario($gabinete);

        $this->actingAs($user, 'sanctum');
        $response = $this->getJson('/api/me');

        $response->assertOk();
        $this->assertSame([], $response->json('gabinete.recursos'));
    }

    public function test_recursos_pro_para_cortesia_e_pro_ativo(): void
    {
        foreach ([GabinetePlano::Cortesia, GabinetePlano::Pro] as $plano) {
            $gabinete = $this->criarGabinete(GabineteStatus::Ativo, $plano);
            $user = $this->usuario($gabinete);

            $this->actingAs($user, 'sanctum');
            $response = $this->getJson('/api/me');

            $response->assertOk();
            $this->assertEqualsCanonicalizing(
                ['insight', 'export_pdf'],
                $response->json('gabinete.recursos'),
            );
        }
    }

    public function test_recursos_vazio_para_pro_ainda_nao_pago(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::AssinaturaPendente, GabinetePlano::Pro);
        $user = $this->usuario($gabinete);

        $this->actingAs($user, 'sanctum');
        $response = $this->getJson('/api/me');

        $this->assertSame([], $response->json('gabinete.recursos'));
    }

    public function test_gate_recurso_pro_liberado_para_pro_ativo_e_negado_para_trial(): void
    {
        $proAtivo = $this->usuario($this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Pro));
        $trial = $this->usuario($this->criarGabinete(GabineteStatus::Trial, GabinetePlano::Trial, now()->addDays(10)));

        $this->assertTrue(Gate::forUser($proAtivo)->allows('recurso-pro'));
        $this->assertFalse(Gate::forUser($trial)->allows('recurso-pro'));
    }

    // ---------- Item 2 + 3: expiração em tempo real / bloqueio ----------

    public function test_trial_expirado_em_tempo_real_bloqueia_acoes_e_materializa_status(): void
    {
        $gabinete = $this->criarGabinete(
            GabineteStatus::Trial,
            GabinetePlano::Trial,
            now()->subMinute(),
        );
        $user = $this->usuario($gabinete);

        $this->actingAs($user, 'sanctum');
        $response = $this->getJson('/api/acoes');

        $response->assertStatus(403);
        $response->assertJsonPath('motivo', 'plano_inativo');

        // Lazy: status materializado para trial_expirado.
        $this->assertSame(GabineteStatus::TrialExpirado, $gabinete->fresh()->status);
    }

    public function test_trial_expirado_bloqueia_users_e_notificacoes(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::TrialExpirado, GabinetePlano::Trial, now()->subDay());
        $user = $this->usuario($gabinete);

        $this->actingAs($user, 'sanctum');

        $this->getJson('/api/users')->assertStatus(403)->assertJsonPath('motivo', 'plano_inativo');
        $this->getJson('/api/notificacoes')->assertStatus(403)->assertJsonPath('motivo', 'plano_inativo');
    }

    public function test_cortesia_continua_acessando_users_e_notificacoes(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $user = $this->usuario($gabinete);

        $this->actingAs($user, 'sanctum');

        $this->getJson('/api/users')->assertOk();
        $this->getJson('/api/notificacoes')->assertOk();
    }

    // ---------- Item 3 + 4: rotas de conversão acessíveis ----------

    public function test_trial_expirado_acessa_rotas_de_conversao(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::TrialExpirado, GabinetePlano::Trial, now()->subDay());
        $user = $this->usuario($gabinete);

        $this->actingAs($user, 'sanctum');

        // /me/assinatura acessível.
        $this->getJson('/api/me/assinatura')->assertOk();

        // Consegue escolher PRO (trial_expirado → assinatura_pendente).
        $response = $this->postJson('/api/me/plano', ['plano' => 'pro']);
        $response->assertOk();
        $this->assertSame(GabineteStatus::AssinaturaPendente, $gabinete->fresh()->status);
    }

    public function test_reprovado_trial_pode_assinar_pro(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::ReprovadoTrial, GabinetePlano::Trial);
        $user = $this->usuario($gabinete);

        $this->actingAs($user, 'sanctum');
        $response = $this->postJson('/api/me/plano', ['plano' => 'pro']);

        $response->assertOk();
        $fresh = $gabinete->fresh();
        // reprovado_trial alcança assinatura_pendente (pode assinar PRO). O plano
        // só vira Pro no pagamento — aqui ainda não é Pro (invariante).
        $this->assertSame(GabineteStatus::AssinaturaPendente, $fresh->status);
        $this->assertNotSame(GabinetePlano::Pro, $fresh->plano);
    }

    // ---------- Item 5: GET /me/assinatura ----------

    public function test_assinatura_negada_para_papel_nao_admin(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $manager = $this->usuario($gabinete, 'manager');

        $this->actingAs($manager, 'sanctum');
        $this->getJson('/api/me/assinatura')->assertStatus(403);
    }

    public function test_assinatura_cortesia_imune_billing(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $admin = $this->usuario($gabinete, 'admin');

        $this->actingAs($admin, 'sanctum');
        $response = $this->getJson('/api/me/assinatura');

        $response->assertOk();
        $response->assertJsonPath('plano', 'cortesia');
        $response->assertJsonPath('imune_billing', true);
        $response->assertJsonPath('pode_assinar_pro', false);
        $response->assertJsonPath('assinatura', null);
        $response->assertJsonPath('preco_pro', 497);
    }

    public function test_assinatura_trial_mostra_cta_e_dias(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Trial, GabinetePlano::Trial, now()->addDays(4)->addHours(6));
        $admin = $this->usuario($gabinete, 'admin');

        $this->actingAs($admin, 'sanctum');
        $response = $this->getJson('/api/me/assinatura');

        $response->assertOk();
        $response->assertJsonPath('plano', 'trial');
        $response->assertJsonPath('pode_assinar_pro', true);
        $response->assertJsonPath('imune_billing', false);
        $response->assertJsonPath('trial_dias_restantes', 5);
        $response->assertJsonPath('assinatura', null);
    }

    public function test_assinatura_pro_ativo_com_asaas_configurado(): void
    {
        config()->set('services.asaas.api_key', 'test-key');

        Http::fake([
            '*/subscriptions/sub_1' => Http::response([
                'id' => 'sub_1',
                'value' => 497.0,
                'nextDueDate' => '2026-09-01',
                'billingType' => 'CREDIT_CARD',
            ], 200),
        ]);

        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Pro, subscriptionId: 'sub_1');
        $admin = $this->usuario($gabinete, 'admin');

        $this->actingAs($admin, 'sanctum');
        $response = $this->getJson('/api/me/assinatura');

        $response->assertOk();
        $response->assertJsonPath('plano', 'pro');
        $response->assertJsonPath('pode_assinar_pro', false);
        $response->assertJsonPath('assinatura.valor', 497);
        $response->assertJsonPath('assinatura.proxima_cobranca', '01/09/2026');
        $response->assertJsonPath('assinatura.forma_pagamento', 'CREDIT_CARD');
        $response->assertJsonPath('assinatura.portal_url', null);
    }

    public function test_assinatura_degrada_para_null_sem_asaas_configurado(): void
    {
        config()->set('services.asaas.api_key', null);

        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Pro, subscriptionId: 'sub_1');
        $admin = $this->usuario($gabinete, 'admin');

        $this->actingAs($admin, 'sanctum');
        $response = $this->getJson('/api/me/assinatura');

        $response->assertOk();
        $response->assertJsonPath('assinatura', null);
    }
}
