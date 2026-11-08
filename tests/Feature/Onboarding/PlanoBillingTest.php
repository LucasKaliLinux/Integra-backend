<?php

namespace Tests\Feature\Onboarding;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Enums\RevisaoInterna;
use App\Models\Deputado;
use App\Models\Gabinete;
use App\Models\User;
use App\Services\Gabinete\ConflitoDeEstadoException;
use App\Services\Gabinete\GabineteStateMachine;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PlanoBillingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super_admin', 'admin', 'manager', 'cabinet'] as $papel) {
            Role::firstOrCreate(['name' => $papel, 'guard_name' => 'web']);
        }
    }

    private function gabineteAssinaturaPendente(?string $subscriptionId = null): Gabinete
    {
        $deputado = Deputado::create([
            'titulo_eleitoral' => (string) fake()->unique()->numerify('############'),
            'nome' => 'Dep '.uniqid(),
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);

        // Invariante "plano=pro ⟺ pagou": um gabinete em assinatura_pendente
        // AINDA não é Pro nem entrou em revisão (isso só ocorre na ativação).
        // Gabinete criado EXPLICITAMENTE (Fase F: sem observer implícito).
        $gabinete = new Gabinete(['deputado_id' => $deputado->id]);
        $gabinete->status = GabineteStatus::AssinaturaPendente;
        $gabinete->plano = GabinetePlano::Trial;
        $gabinete->revisao_interna = RevisaoInterna::NaoAplicavel;
        $gabinete->assinatura_pendente_em = now();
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

    // ---- Bloco 1: concorrência / compare-and-set ----

    public function test_compare_and_set_impede_downgrade_sobrescrever_pagamento(): void
    {
        $gabinete = $this->gabineteAssinaturaPendente();

        // Dois escritores carregam o MESMO estado (assinatura_pendente).
        $escritorPagamento = Gabinete::find($gabinete->id);
        $escritorVoltar = Gabinete::find($gabinete->id);

        $sm = app(GabineteStateMachine::class);

        // Pagamento confirma primeiro.
        $sm->ativarPorPagamento($escritorPagamento);
        $this->assertSame(GabineteStatus::Ativo, $gabinete->fresh()->status);

        // "Voltar" corre com estado defasado → CAS afeta 0 linhas → conflito.
        $conflitou = false;
        try {
            $sm->voltarParaEscolhaDePlano($escritorVoltar);
        } catch (ConflitoDeEstadoException $e) {
            $conflitou = true;
        }

        $this->assertTrue($conflitou, 'Esperava ConflitoDeEstadoException.');
        // Pagamento preservado: NUNCA foi sobrescrito.
        $this->assertSame(GabineteStatus::Ativo, $gabinete->fresh()->status);
    }

    // ---- Bloco 2: voltar / trocar de plano ----

    public function test_voltar_sem_cobranca_faz_downgrade_e_reseta(): void
    {
        $gabinete = $this->gabineteAssinaturaPendente(subscriptionId: null);
        $admin = $this->admin($gabinete);

        $this->actingAs($admin, 'sanctum');
        $response = $this->postJson('/api/me/plano/voltar');

        $response->assertOk();
        $response->assertJsonPath('ja_pago', false);
        $response->assertJsonPath('gabinete.status', GabineteStatus::EmailVerificado->value);

        $fresh = $gabinete->fresh();
        $this->assertSame(GabineteStatus::EmailVerificado, $fresh->status);
        $this->assertSame(RevisaoInterna::NaoAplicavel, $fresh->revisao_interna);
        $this->assertNull($fresh->assinatura_pendente_em);
        $this->assertNull($fresh->gateway_subscription_id);

        $this->assertDatabaseHas('claim_auditorias', [
            'gabinete_id' => $gabinete->id,
            'decisao' => 'downgrade_voltar',
        ]);
    }

    public function test_voltar_com_pagamento_confirmado_aborta_e_ativa(): void
    {
        config()->set('services.asaas.api_key', 'test-key');

        Http::fake(function ($request) {
            // Reconsulta das COBRANÇAS da assinatura: existe pagamento confirmado.
            return Http::response(['data' => [['id' => 'p1', 'status' => 'CONFIRMED']]], 200);
        });

        $gabinete = $this->gabineteAssinaturaPendente(subscriptionId: 'sub_paga');
        $admin = $this->admin($gabinete);

        $this->actingAs($admin, 'sanctum');
        $response = $this->postJson('/api/me/plano/voltar');

        $response->assertOk();
        $response->assertJsonPath('ja_pago', true);
        $response->assertJsonPath('gabinete.status', GabineteStatus::Ativo->value);

        $this->assertSame(GabineteStatus::Ativo, $gabinete->fresh()->status);
        // Pagamento ativo NUNCA é cancelado.
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    public function test_voltar_com_assinatura_nao_paga_faz_downgrade_e_cancela(): void
    {
        config()->set('services.asaas.api_key', 'test-key');

        Http::fake(function ($request) {
            if ($request->method() === 'DELETE') {
                return Http::response(['deleted' => true], 200);
            }

            // Assinatura ACTIVE mas SEM cobrança confirmada (só pendente).
            return Http::response(['data' => [['id' => 'p1', 'status' => 'PENDING']]], 200);
        });

        $gabinete = $this->gabineteAssinaturaPendente(subscriptionId: 'sub_naopaga');
        $admin = $this->admin($gabinete);

        $this->actingAs($admin, 'sanctum');
        $response = $this->postJson('/api/me/plano/voltar');

        $response->assertOk();
        $response->assertJsonPath('ja_pago', false);
        $this->assertSame(GabineteStatus::EmailVerificado, $gabinete->fresh()->status);

        // Cancelou a assinatura abandonada no gateway.
        Http::assertSent(fn ($request) => $request->method() === 'DELETE');
    }
}
