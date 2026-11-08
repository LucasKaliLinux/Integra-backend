<?php

namespace Tests\Feature\Onboarding;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Enums\RevisaoInterna;
use App\Models\Deputado;
use App\Models\Gabinete;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Trial é ONE-SHOT por gabinete (= por deputado, 1:1). Fecha o "furo de trial
 * infinito": trial_expirado → pro → voltar → email_verificado → trial de novo.
 * Mais tempo grátis só via plano cortesia manual.
 */
class TrialOneShotTest extends TestCase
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
        ?\DateTimeInterface $trialConcedidoEm = null,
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
        $gabinete->trial_concedido_em = $trialConcedidoEm;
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

    private function superAdmin(): User
    {
        $user = User::factory()->create(['deputado_id' => null, 'ativo' => true]);
        $user->assignRole('super_admin');

        return $user;
    }

    // (a) ----------------------------------------------------------------

    public function test_gabinete_sem_trial_previo_consegue_escolher_trial(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::EmailVerificado, GabinetePlano::Trial);
        $user = $this->admin($gabinete);

        $this->actingAs($user, 'sanctum');
        $response = $this->postJson('/api/me/plano', ['plano' => 'trial']);

        $response->assertOk();
        $this->assertSame(GabineteStatus::PendenteAprovacaoTrial, $gabinete->fresh()->status);
    }

    // (b) ----------------------------------------------------------------

    public function test_gabinete_que_ja_teve_trial_recebe_422_ao_escolher_trial(): void
    {
        $gabinete = $this->criarGabinete(
            GabineteStatus::EmailVerificado,
            GabinetePlano::Trial,
            trialConcedidoEm: now()->subDays(40),
        );
        $user = $this->admin($gabinete);

        $this->actingAs($user, 'sanctum');
        $response = $this->postJson('/api/me/plano', ['plano' => 'trial']);

        $response->assertStatus(422);
        $response->assertJsonPath('motivo', 'trial_ja_utilizado');
        // Estado não avança para a fila de aprovação.
        $this->assertSame(GabineteStatus::EmailVerificado, $gabinete->fresh()->status);
    }

    // (c) O loop completo é bloqueado -------------------------------------

    public function test_loop_trial_expirado_pro_voltar_trial_e_bloqueado(): void
    {
        // Gabinete que JÁ consumiu um trial e o deixou expirar.
        $gabinete = $this->criarGabinete(
            GabineteStatus::TrialExpirado,
            GabinetePlano::Trial,
            trialConcedidoEm: now()->subDays(40),
        );
        $user = $this->admin($gabinete);
        $this->actingAs($user, 'sanctum');

        // trial_expirado → escolher PRO → assinatura_pendente.
        $this->postJson('/api/me/plano', ['plano' => 'pro'])->assertOk();
        $this->assertSame(GabineteStatus::AssinaturaPendente, $gabinete->fresh()->status);

        // voltar (sem cobrança gerada) → email_verificado.
        $this->postJson('/api/me/plano/voltar')->assertOk();
        $this->assertSame(GabineteStatus::EmailVerificado, $gabinete->fresh()->status);
        // O consumo do trial PERMANECE registrado após voltar.
        $this->assertNotNull($gabinete->fresh()->trial_concedido_em);

        // Tentar reciclar o trial → BLOQUEADO.
        $response = $this->postJson('/api/me/plano', ['plano' => 'trial']);
        $response->assertStatus(422);
        $response->assertJsonPath('motivo', 'trial_ja_utilizado');
        $this->assertSame(GabineteStatus::EmailVerificado, $gabinete->fresh()->status);
    }

    // (d) aprovarTrial rejeita reconceção ---------------------------------

    public function test_aprovar_trial_rejeita_reconcessao(): void
    {
        // Registro antigo lingering em pendente_aprovacao_trial, mas o gabinete
        // já consumiu um trial antes.
        $gabinete = $this->criarGabinete(
            GabineteStatus::PendenteAprovacaoTrial,
            GabinetePlano::Trial,
            trialConcedidoEm: now()->subDays(60),
        );

        $this->actingAs($this->superAdmin(), 'sanctum');
        $response = $this->patchJson("/api/super-admin/gabinetes/{$gabinete->id}/aprovar-trial");

        $response->assertStatus(422);
        // Não reconcede: continua na fila, sem novo trial_ends_at.
        $fresh = $gabinete->fresh();
        $this->assertSame(GabineteStatus::PendenteAprovacaoTrial, $fresh->status);
        $this->assertNull($fresh->trial_ends_at);
    }

    public function test_aprovar_trial_marca_consumo_na_primeira_vez(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::PendenteAprovacaoTrial, GabinetePlano::Trial);

        $this->actingAs($this->superAdmin(), 'sanctum');
        $this->patchJson("/api/super-admin/gabinetes/{$gabinete->id}/aprovar-trial")->assertOk();

        $fresh = $gabinete->fresh();
        $this->assertSame(GabineteStatus::Trial, $fresh->status);
        $this->assertNotNull($fresh->trial_concedido_em);
        $this->assertNotNull($fresh->trial_ends_at);
    }

    public function test_fila_trial_sinaliza_ja_teve_trial(): void
    {
        $novo = $this->criarGabinete(GabineteStatus::PendenteAprovacaoTrial, GabinetePlano::Trial);
        $repetido = $this->criarGabinete(
            GabineteStatus::PendenteAprovacaoTrial,
            GabinetePlano::Trial,
            trialConcedidoEm: now()->subDays(50),
        );

        $this->actingAs($this->superAdmin(), 'sanctum');
        $response = $this->getJson('/api/super-admin/gabinetes/trial-pendentes');

        $response->assertOk();
        $itens = collect($response->json())->keyBy('id');
        $this->assertFalse($itens[$novo->id]['ja_teve_trial']);
        $this->assertTrue($itens[$repetido->id]['ja_teve_trial']);
    }

    // (e) trial_disponivel no /me -----------------------------------------

    public function test_trial_disponivel_reflete_no_me(): void
    {
        $disponivel = $this->criarGabinete(GabineteStatus::EmailVerificado, GabinetePlano::Trial);
        $this->actingAs($this->admin($disponivel), 'sanctum');
        $this->getJson('/api/me')->assertOk()->assertJsonPath('gabinete.trial_disponivel', true);

        $usado = $this->criarGabinete(
            GabineteStatus::TrialExpirado,
            GabinetePlano::Trial,
            trialConcedidoEm: now()->subDays(40),
        );
        $this->actingAs($this->admin($usado), 'sanctum');
        $this->getJson('/api/me')->assertOk()->assertJsonPath('gabinete.trial_disponivel', false);
    }
}
