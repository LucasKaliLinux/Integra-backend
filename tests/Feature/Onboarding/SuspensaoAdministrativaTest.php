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

class SuspensaoAdministrativaTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super_admin', 'admin', 'manager', 'cabinet'] as $papel) {
            Role::firstOrCreate(['name' => $papel, 'guard_name' => 'web']);
        }
    }

    private function criarGabinete(GabineteStatus $status, GabinetePlano $plano): Gabinete
    {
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
        $gabinete->save();

        return $gabinete;
    }

    private function admin(Gabinete $gabinete): User
    {
        $user = User::factory()->create(['deputado_id' => $gabinete->deputado_id, 'ativo' => true]);
        $user->assignRole('admin');

        return $user;
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create(['ativo' => true]);
        $user->assignRole('super_admin');

        return $user;
    }

    public function test_desativar_suspende_gabinete_revoga_tokens_e_bloqueia_rota_client(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $deputado = $gabinete->deputado;
        $admin = $this->admin($gabinete);

        // Token real do usuário do gabinete (deve ser revogado).
        $admin->createToken('api_token');
        $this->assertSame(1, $admin->tokens()->count());

        $this->actingAs($this->superAdmin(), 'sanctum');
        $this->patchJson("/api/super-admin/deputados/{$deputado->id}/toggle-status")
            ->assertOk()
            ->assertJsonPath('ativo', false);

        // Gabinete suspenso administrativamente: overlay `suspensao`, o
        // `status` NUNCA é mutado (Fase B da refatoração da máquina de estados).
        $gabinete->refresh();
        $this->assertSame('admin', $gabinete->suspensao);
        $this->assertSame(GabineteStatus::Ativo, $gabinete->status);
        $this->assertFalse((bool) $deputado->fresh()->ativo);

        // Tokens revogados.
        $this->assertSame(0, $admin->tokens()->count());

        // Rota de cliente comum bloqueada (mesmo cortesia, imune ao `plano`).
        $this->actingAs($admin, 'sanctum');
        $this->getJson('/api/notificacoes')
            ->assertStatus(403)
            ->assertJsonPath('motivo', 'gabinete_suspenso');
    }

    public function test_reativar_limpa_suspensao_sem_mexer_no_status(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Trial, GabinetePlano::Trial);
        $deputado = $gabinete->deputado;
        $super = $this->superAdmin();

        // Desativa (overlay suspensao=admin; o status `trial` NUNCA é mutado).
        $this->actingAs($super, 'sanctum');
        $this->patchJson("/api/super-admin/deputados/{$deputado->id}/toggle-status")->assertOk();

        $gabinete->refresh();
        $this->assertSame('admin', $gabinete->suspensao);
        $this->assertSame(GabineteStatus::Trial, $gabinete->status);

        // Reativa: limpa a suspensão. Não há "estado anterior" a restaurar —
        // o status permaneceu `trial` o tempo todo.
        $this->patchJson("/api/super-admin/deputados/{$deputado->id}/toggle-status")->assertOk();

        $gabinete->refresh();
        $this->assertNull($gabinete->suspensao);
        $this->assertSame(GabineteStatus::Trial, $gabinete->status);
        $this->assertTrue((bool) $deputado->fresh()->ativo);
    }

    public function test_update_com_ativo_false_suspende_o_gabinete(): void
    {
        $gabinete = $this->criarGabinete(GabineteStatus::Ativo, GabinetePlano::Cortesia);
        $deputado = $gabinete->deputado;

        $this->actingAs($this->superAdmin(), 'sanctum');
        $this->putJson("/api/super-admin/deputados/{$deputado->id}", ['ativo' => false])
            ->assertOk();

        $fresh = $gabinete->fresh();
        $this->assertSame('admin', $fresh->suspensao);
        $this->assertSame(GabineteStatus::Ativo, $fresh->status);
    }
}
