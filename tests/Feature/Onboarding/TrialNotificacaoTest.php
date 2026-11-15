<?php

namespace Tests\Feature\Onboarding;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Enums\RevisaoInterna;
use App\Models\Deputado;
use App\Models\Gabinete;
use App\Models\User;
use App\Notifications\TrialAprovado;
use App\Notifications\TrialReprovado;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Aprovar/reprovar o pedido de trial notifica APENAS os administradores do
 * gabinete, exatamente uma vez, com a guarda de idempotência no controller
 * segurando o reenvio no 2º clique (NO-OP da state machine).
 */
class TrialNotificacaoTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super_admin', 'admin', 'manager', 'cabinet'] as $papel) {
            Role::firstOrCreate(['name' => $papel, 'guard_name' => 'web']);
        }
    }

    private function criarGabinete(GabineteStatus $status): Gabinete
    {
        $deputado = Deputado::create([
            'titulo_eleitoral' => (string) fake()->unique()->numerify('############'),
            'nome' => 'Dep '.uniqid(),
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);

        $gabinete = new Gabinete(['deputado_id' => $deputado->id]);
        $gabinete->status = $status;
        $gabinete->plano = GabinetePlano::Trial;
        $gabinete->revisao_interna = RevisaoInterna::NaoAplicavel;
        $gabinete->save();

        return $gabinete;
    }

    private function usuario(Gabinete $gabinete, string $papel): User
    {
        $user = User::factory()->create([
            'deputado_id' => $gabinete->deputado_id,
            'ativo' => true,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($papel);

        return $user;
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create(['deputado_id' => null, 'ativo' => true]);
        $user->assignRole('super_admin');

        return $user;
    }

    public function test_aprovar_pendente_notifica_admin_uma_vez(): void
    {
        Notification::fake();

        $gabinete = $this->criarGabinete(GabineteStatus::PendenteAprovacaoTrial);
        $admin = $this->usuario($gabinete, 'admin');

        $this->actingAs($this->superAdmin(), 'sanctum');
        $this->patchJson("/api/super-admin/gabinetes/{$gabinete->id}/aprovar-trial")->assertOk();

        Notification::assertSentToTimes($admin, TrialAprovado::class, 1);
    }

    public function test_reprovar_pendente_notifica_admin_uma_vez(): void
    {
        Notification::fake();

        $gabinete = $this->criarGabinete(GabineteStatus::PendenteAprovacaoTrial);
        $admin = $this->usuario($gabinete, 'admin');

        $this->actingAs($this->superAdmin(), 'sanctum');
        $this->patchJson("/api/super-admin/gabinetes/{$gabinete->id}/reprovar-trial")->assertOk();

        Notification::assertSentToTimes($admin, TrialReprovado::class, 1);
    }

    public function test_segundo_reprovar_nao_reenvia(): void
    {
        Notification::fake();

        $gabinete = $this->criarGabinete(GabineteStatus::PendenteAprovacaoTrial);
        $admin = $this->usuario($gabinete, 'admin');

        $this->actingAs($this->superAdmin(), 'sanctum');
        $this->patchJson("/api/super-admin/gabinetes/{$gabinete->id}/reprovar-trial")->assertOk();
        // 2º clique: NO-OP da state machine (mesmo status) — não reenvia.
        $this->patchJson("/api/super-admin/gabinetes/{$gabinete->id}/reprovar-trial")->assertOk();

        Notification::assertSentToTimes($admin, TrialReprovado::class, 1);
    }

    public function test_destinatario_e_o_admin_nao_a_equipe(): void
    {
        Notification::fake();

        $gabinete = $this->criarGabinete(GabineteStatus::PendenteAprovacaoTrial);
        $admin = $this->usuario($gabinete, 'admin');
        $manager = $this->usuario($gabinete, 'manager');
        $cabinet = $this->usuario($gabinete, 'cabinet');

        $this->actingAs($this->superAdmin(), 'sanctum');
        $this->patchJson("/api/super-admin/gabinetes/{$gabinete->id}/aprovar-trial")->assertOk();

        Notification::assertSentTo($admin, TrialAprovado::class);
        Notification::assertNotSentTo($manager, TrialAprovado::class);
        Notification::assertNotSentTo($cabinet, TrialAprovado::class);
    }
}
