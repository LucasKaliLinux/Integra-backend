<?php

namespace Tests\Feature\Onboarding;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Enums\RevisaoInterna;
use App\Models\Deputado;
use App\Models\Gabinete;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Opção A: um trial ATIVO que assina PRO NÃO perde acesso durante o checkout.
 * Ele permanece em `trial` (com contagem regressiva) até o webhook confirmar o
 * pagamento; só então vira `ativo` + plano Pro. Nunca perder acesso por tentar
 * assinar; se não pagar, o trial segue normal até expirar.
 */
class TrialUpgradeProTest extends TestCase
{
    use DatabaseTransactions;

    private const CPF_VALIDO = '11144477735';

    private const TOKEN = 'segredo-webhook';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super_admin', 'admin', 'manager', 'cabinet'] as $papel) {
            Role::firstOrCreate(['name' => $papel, 'guard_name' => 'web']);
        }

        config()->set('services.asaas.api_key', 'test-key');
        config()->set('services.asaas.webhook_token', self::TOKEN);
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

    private function admin(Gabinete $gabinete): User
    {
        $user = User::factory()->create([
            'deputado_id' => $gabinete->deputado_id,
            'ativo' => true,
            'email_verified_at' => now(),
        ]);
        $user->assignRole('admin');

        return $user;
    }

    private function enviarWebhook(string $subscriptionId, string $paymentId, string $status = 'CONFIRMED')
    {
        Http::fake(function ($request) use ($status, $subscriptionId) {
            return Http::response(['id' => 'pay', 'status' => $status, 'subscription' => $subscriptionId], 200);
        });

        return $this->postJson('/api/webhooks/asaas', [
            'id' => 'evt_'.uniqid(),
            'event' => 'PAYMENT_CONFIRMED',
            'payment' => ['id' => $paymentId, 'subscription' => $subscriptionId],
        ], ['asaas-access-token' => self::TOKEN]);
    }

    // ---------- Checkout a partir do trial preserva o trial ----------

    public function test_trial_mantem_acesso_e_estado_apos_iniciar_checkout(): void
    {
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/customers')) {
                return Http::response(['id' => 'cus_ok'], 200);
            }

            return Http::response(['id' => 'sub_ok', 'status' => 'PENDING'], 200);
        });

        $fim = now()->addDays(12);
        $gabinete = $this->criarGabinete(GabineteStatus::Trial, GabinetePlano::Trial, $fim);
        $admin = $this->admin($gabinete);

        $this->actingAs($admin, 'sanctum');
        $response = $this->postJson('/api/me/checkout', [
            'forma_pagamento' => 'PIX',
            'cpf_cnpj' => self::CPF_VALIDO,
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('assinatura.id', 'sub_ok');

        $fresh = $gabinete->fresh();
        // NÃO troca status nem plano; NÃO mexe em trial_ends_at.
        $this->assertSame(GabineteStatus::Trial, $fresh->status);
        $this->assertSame(GabinetePlano::Trial, $fresh->plano);
        $this->assertSame($fim->format('Y-m-d H:i'), $fresh->trial_ends_at->format('Y-m-d H:i'));
        // "Upgrade pendente" sinalizado pelos gateway ids.
        $this->assertSame('sub_ok', $fresh->gateway_subscription_id);

        // Continua acessando o produto normalmente.
        $this->getJson('/api/acoes')->assertOk();
    }

    // ---------- Webhook confirmado: trial → ativo + Pro ----------

    public function test_webhook_confirmado_leva_trial_para_ativo_pro(): void
    {
        $gabinete = $this->criarGabinete(
            GabineteStatus::Trial,
            GabinetePlano::Trial,
            now()->addDays(5),
            subscriptionId: 'sub_trial',
        );

        // Antes do pagamento: NÃO é Pro (mantém o trial).
        $this->assertNotSame(GabinetePlano::Pro, $gabinete->plano);

        $this->enviarWebhook('sub_trial', 'pay_ok')->assertOk();

        $fresh = $gabinete->fresh();
        $this->assertSame(GabineteStatus::Ativo, $fresh->status);
        $this->assertSame(GabinetePlano::Pro, $fresh->plano);
        $this->assertSame(RevisaoInterna::Pendente, $fresh->revisao_interna);
    }

    /**
     * Espelho do teste acima para o ONBOARDING-PRO direto: fecha o invariante
     * "plano=pro ⟺ pagou" também nesse caminho — escolher PRO deixa o gabinete
     * em assinatura_pendente SEM flipar o plano; só o webhook confirmado o vira Pro.
     */
    public function test_plano_so_vira_pro_apos_webhook_no_onboarding_pro(): void
    {
        $gabinete = $this->criarGabinete(
            GabineteStatus::AssinaturaPendente,
            GabinetePlano::Trial,
            subscriptionId: 'sub_onb',
        );

        // Em assinatura_pendente, ANTES do pagamento: plano ainda não é Pro.
        $this->assertNotSame(GabinetePlano::Pro, $gabinete->plano);

        $this->enviarWebhook('sub_onb', 'pay_onb')->assertOk();

        $fresh = $gabinete->fresh();
        $this->assertSame(GabineteStatus::Ativo, $fresh->status);
        $this->assertSame(GabinetePlano::Pro, $fresh->plano);
        $this->assertSame(RevisaoInterna::Pendente, $fresh->revisao_interna);
    }

    // ---------- Trial expira sem pagar: segue o fluxo normal ----------

    public function test_trial_com_upgrade_pendente_expira_sem_pagar_vira_trial_expirado(): void
    {
        // Trial já vencido com subscription pendente, mas nunca pago.
        $gabinete = $this->criarGabinete(
            GabineteStatus::Trial,
            GabinetePlano::Trial,
            now()->subMinute(),
            subscriptionId: 'sub_naopaga',
        );
        $admin = $this->admin($gabinete);

        $this->actingAs($admin, 'sanctum');
        $response = $this->getJson('/api/acoes');

        $response->assertStatus(403);
        $response->assertJsonPath('motivo', 'plano_inativo');

        // Expira normalmente (real-time), sem virar Pro.
        $fresh = $gabinete->fresh();
        $this->assertSame(GabineteStatus::TrialExpirado, $fresh->status);
        $this->assertSame(GabinetePlano::Trial, $fresh->plano);
    }

    // ---------- Pagamento tardio: trial_expirado → ativo + Pro ----------

    public function test_pagamento_tardio_leva_trial_expirado_para_ativo_pro(): void
    {
        $gabinete = $this->criarGabinete(
            GabineteStatus::TrialExpirado,
            GabinetePlano::Trial,
            now()->subDay(),
            subscriptionId: 'sub_tardia',
        );

        $this->enviarWebhook('sub_tardia', 'pay_tardio')->assertOk();

        $fresh = $gabinete->fresh();
        $this->assertSame(GabineteStatus::Ativo, $fresh->status);
        $this->assertSame(GabinetePlano::Pro, $fresh->plano);
        $this->assertSame(RevisaoInterna::Pendente, $fresh->revisao_interna);
    }

    // ---------- Guard do webhook: cobrança não confirmada não ativa ----------

    public function test_webhook_nao_ativa_trial_se_cobranca_nao_confirmada(): void
    {
        $gabinete = $this->criarGabinete(
            GabineteStatus::Trial,
            GabinetePlano::Trial,
            now()->addDays(5),
            subscriptionId: 'sub_pendente',
        );

        // Cobrança ainda PENDING → não ativa.
        $this->enviarWebhook('sub_pendente', 'pay_pendente', status: 'PENDING')->assertOk();

        $this->assertSame(GabineteStatus::Trial, $gabinete->fresh()->status);
    }
}
