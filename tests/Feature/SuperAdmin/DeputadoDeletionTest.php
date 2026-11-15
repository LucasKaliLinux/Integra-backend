<?php

namespace Tests\Feature\SuperAdmin;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Enums\RevisaoInterna;
use App\Models\ClaimAuditoria;
use App\Models\Deputado;
use App\Models\Gabinete;
use App\Models\User;
use App\Services\Asaas\AsaasService;
use App\Services\Gabinete\ContaFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * HARD delete do agregado Deputado (super_admin). Cobre o invariante central:
 * o título volta a ser reivindicável porque o registro SOME de verdade (soft
 * delete reprovaria o teste de re-claim por violar o UNIQUE de titulo_eleitoral).
 */
class DeputadoDeletionTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super_admin', 'admin', 'manager', 'cabinet'] as $papel) {
            Role::firstOrCreate(['name' => $papel, 'guard_name' => 'web']);
        }
    }

    private function titulo(): string
    {
        return (string) fake()->unique()->numerify('############');
    }

    private function criarDeputadoComGabinete(?string $subscriptionId = null): Gabinete
    {
        $deputado = Deputado::create([
            'titulo_eleitoral' => $this->titulo(),
            'nome' => 'Dep '.uniqid(),
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);

        $gabinete = new Gabinete(['deputado_id' => $deputado->id]);
        $gabinete->status = GabineteStatus::Ativo;
        $gabinete->plano = GabinetePlano::Pro;
        $gabinete->revisao_interna = RevisaoInterna::NaoAplicavel;
        $gabinete->gateway_subscription_id = $subscriptionId;
        $gabinete->save();

        return $gabinete;
    }

    private function adminDoGabinete(Gabinete $gabinete): User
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

    private function criarCandidatura(string $titulo, string $nome): void
    {
        DB::table('candidaturas')->insert([
            'ano' => 2022,
            'titulo_eleitoral' => $titulo,
            'nome' => $nome,
            'nome_urna' => $nome,
            'sigla_partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'situacao' => 'deferido',
        ]);
    }

    public function test_delete_remove_deputado_e_cascata_e_libera_a_vaga(): void
    {
        $marca = 'Zdel'.substr(uniqid(), -4);
        $gabinete = $this->criarDeputadoComGabinete();
        $deputado = $gabinete->deputado;
        $admin = $this->adminDoGabinete($gabinete);
        $this->criarCandidatura($deputado->titulo_eleitoral, "{$marca} Alvo");

        // Antes: tem gabinete, logo NÃO aparece como disponível (anti-enumeração).
        $this->assertFalse(
            collect($this->getJson('/api/deputados/disponiveis?query='.$marca)->json())
                ->pluck('titulo_eleitoral')
                ->contains($deputado->titulo_eleitoral)
        );

        $this->actingAs($this->superAdmin(), 'sanctum');
        $this->deleteJson("/api/super-admin/deputados/{$deputado->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Deputado excluído.');

        // Cascata: deputado, gabinete e usuários somem.
        $this->assertDatabaseMissing('deputados', ['id' => $deputado->id]);
        $this->assertDatabaseMissing('gabinetes', ['id' => $gabinete->id]);
        $this->assertDatabaseMissing('users', ['id' => $admin->id]);

        // A vaga REAPARECE na busca de disponíveis.
        $this->assertTrue(
            collect($this->getJson('/api/deputados/disponiveis?query='.$marca)->json())
                ->pluck('titulo_eleitoral')
                ->contains($deputado->titulo_eleitoral)
        );
    }

    public function test_apos_delete_novo_claim_do_mesmo_titulo_materializa(): void
    {
        $gabinete = $this->criarDeputadoComGabinete();
        $deputado = $gabinete->deputado;
        $titulo = $deputado->titulo_eleitoral;

        $this->actingAs($this->superAdmin(), 'sanctum');
        $this->deleteJson("/api/super-admin/deputados/{$deputado->id}")->assertOk();

        // O soft delete reprovaria AQUI: o UNIQUE de titulo_eleitoral ainda estaria
        // ocupado e este Deputado::create lançaria UniqueConstraintViolation.
        $novo = Deputado::create([
            'titulo_eleitoral' => $titulo,
            'nome' => 'Dep Reivindicado',
            'partido' => 'BBB',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);
        $novoGabinete = app(ContaFactory::class)->criarContaCortesia($novo);

        $this->assertNotSame($deputado->id, $novo->id);
        $this->assertDatabaseHas('gabinetes', ['id' => $novoGabinete->id, 'deputado_id' => $novo->id]);
        $this->assertSame(1, Deputado::where('titulo_eleitoral', $titulo)->count());
    }

    public function test_claim_auditoria_sobrevive_como_tombstone_com_ids_nulos(): void
    {
        $gabinete = $this->criarDeputadoComGabinete();
        $deputado = $gabinete->deputado;
        $admin = $this->adminDoGabinete($gabinete);

        $auditoria = ClaimAuditoria::create([
            'user_id' => $admin->id,
            'gabinete_id' => $gabinete->id,
            'titulo_reivindicado' => $deputado->titulo_eleitoral,
            'plano' => 'pro',
            'ip' => '203.0.113.9',
            'user_agent' => 'PHPUnit',
            'sinais' => ['fraude' => true],
            'decisao' => 'aprovado',
            'decidido_em' => now(),
        ]);

        $this->actingAs($this->superAdmin(), 'sanctum');
        $this->deleteJson("/api/super-admin/deputados/{$deputado->id}")->assertOk();

        // Linha preservada (append-only), com os ids relacionais zerados e as
        // colunas planas forenses intactas.
        $this->assertDatabaseHas('claim_auditorias', [
            'id' => $auditoria->id,
            'user_id' => null,
            'gabinete_id' => null,
            'titulo_reivindicado' => $deputado->titulo_eleitoral,
            'ip' => '203.0.113.9',
            'decisao' => 'aprovado',
        ]);
    }

    public function test_cancela_assinatura_no_asaas_quando_ha_subscription(): void
    {
        $subscriptionId = 'sub_'.uniqid();
        $gabinete = $this->criarDeputadoComGabinete($subscriptionId);
        $deputado = $gabinete->deputado;

        $mock = Mockery::mock(AsaasService::class)->makePartial();
        $mock->shouldReceive('cancelarAssinatura')
            ->once()
            ->with($subscriptionId)
            ->andReturn([]);
        $this->instance(AsaasService::class, $mock);

        $this->actingAs($this->superAdmin(), 'sanctum');
        $this->deleteJson("/api/super-admin/deputados/{$deputado->id}")->assertOk();

        $this->assertDatabaseMissing('deputados', ['id' => $deputado->id]);
    }

    public function test_deputado_manual_sem_claim_previo_deixa_tombstone(): void
    {
        // Deputado "manual": criado direto, SEM nenhuma claim_auditoria prévia.
        $gabinete = $this->criarDeputadoComGabinete();
        $deputado = $gabinete->deputado;
        $titulo = $deputado->titulo_eleitoral;
        $ator = $this->superAdmin();

        $this->assertSame(0, ClaimAuditoria::where('titulo_reivindicado', $titulo)->count());

        $this->actingAs($ator, 'sanctum');
        $this->deleteJson("/api/super-admin/deputados/{$deputado->id}")->assertOk();

        // Sobra exatamente 1 tombstone durável em banco, com ator + título +
        // marcador + timestamp — mesmo sem fluxo de claim.
        $tombstones = ClaimAuditoria::where('titulo_reivindicado', $titulo)->get();
        $this->assertCount(1, $tombstones);

        $tombstone = $tombstones->first();
        $this->assertSame('deputado_excluido', $tombstone->decisao);
        $this->assertSame($ator->id, $tombstone->revisor_id);
        $this->assertSame($titulo, $tombstone->titulo_reivindicado);
        $this->assertNotNull($tombstone->decidido_em);
    }

    public function test_revoga_tokens_de_usuario_soft_deleted(): void
    {
        $gabinete = $this->criarDeputadoComGabinete();
        $deputado = $gabinete->deputado;
        $usuario = $this->adminDoGabinete($gabinete);

        $usuario->createToken('api_token');
        $this->assertSame(1, $usuario->tokens()->count());

        // Usuário soft-deleted: o global scope o esconderia do loop padrão;
        // withTrashed() garante que o token órfão também seja revogado.
        $usuario->delete();
        $this->assertSoftDeleted('users', ['id' => $usuario->id]);

        $this->actingAs($this->superAdmin(), 'sanctum');
        $this->deleteJson("/api/super-admin/deputados/{$deputado->id}")->assertOk();

        $this->assertSame(0, $usuario->tokens()->count());
    }

    public function test_nao_super_admin_recebe_403(): void
    {
        $gabinete = $this->criarDeputadoComGabinete();
        $deputado = $gabinete->deputado;
        $admin = $this->adminDoGabinete($gabinete);

        $this->actingAs($admin, 'sanctum');
        $this->deleteJson("/api/super-admin/deputados/{$deputado->id}")
            ->assertStatus(403);

        // Não excluiu nada.
        $this->assertDatabaseHas('deputados', ['id' => $deputado->id]);
    }
}
