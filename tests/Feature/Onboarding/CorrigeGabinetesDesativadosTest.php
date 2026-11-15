<?php

namespace Tests\Feature\Onboarding;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Enums\RevisaoInterna;
use App\Models\Deputado;
use App\Models\Gabinete;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Cobre a migration corretiva
 * `2026_11_15_120000_corrige_gabinetes_desativados_sem_suspensao`.
 *
 * Executa o `up()` da própria migration (incluindo o arquivo) para garantir que
 * o que é testado é exatamente o que roda em produção, não uma reimplementação.
 */
class CorrigeGabinetesDesativadosTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super_admin', 'admin', 'manager', 'cabinet'] as $papel) {
            Role::firstOrCreate(['name' => $papel, 'guard_name' => 'web']);
        }
    }

    private function rodarMigration(): void
    {
        $migration = include base_path(
            'database/migrations/2026_11_15_120000_corrige_gabinetes_desativados_sem_suspensao.php'
        );

        $migration->up();
    }

    private function criarDeputadoComGabinete(bool $ativo, ?string $suspensao): Deputado
    {
        $deputado = Deputado::create([
            'titulo_eleitoral' => (string) fake()->unique()->numerify('############'),
            'nome' => 'Dep '.uniqid(),
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => $ativo,
        ]);

        $gabinete = new Gabinete(['deputado_id' => $deputado->id]);
        $gabinete->status = GabineteStatus::Ativo;
        $gabinete->plano = GabinetePlano::Cortesia;
        $gabinete->revisao_interna = RevisaoInterna::NaoAplicavel;
        $gabinete->suspensao = $suspensao;
        $gabinete->save();

        return $deputado;
    }

    private function criarUsuarioComToken(Deputado $deputado): string
    {
        $user = User::factory()->create([
            'deputado_id' => $deputado->id,
            'ativo' => true,
            'email_verified_at' => now(),
        ]);
        $user->assignRole('admin');

        return $user->createToken('teste')->plainTextToken;
    }

    public function test_deputado_desativado_sem_suspensao_vira_suspenso_admin_e_perde_tokens(): void
    {
        $deputado = $this->criarDeputadoComGabinete(ativo: false, suspensao: null);
        $this->criarUsuarioComToken($deputado);

        $this->assertSame(1, $this->contarTokens($deputado));

        $this->rodarMigration();

        $this->assertSame('admin', $deputado->gabinete->fresh()->suspensao);
        $this->assertSame(0, $this->contarTokens($deputado));
    }

    public function test_deputado_ativo_sem_suspensao_nao_e_tocado(): void
    {
        $deputado = $this->criarDeputadoComGabinete(ativo: true, suspensao: null);
        $this->criarUsuarioComToken($deputado);

        $this->rodarMigration();

        // Gabinete de deputado ATIVO permanece sem suspensão e com o token vivo.
        $this->assertNull($deputado->gabinete->fresh()->suspensao);
        $this->assertSame(1, $this->contarTokens($deputado));
    }

    public function test_idempotente_nao_altera_updated_at_na_segunda_passagem(): void
    {
        $deputado = $this->criarDeputadoComGabinete(ativo: false, suspensao: null);

        $this->rodarMigration();
        $primeiro = $deputado->gabinete->fresh();
        $this->assertSame('admin', $primeiro->suspensao);

        // Segunda passagem: nada a corrigir (suspensao já != null) → não reescreve.
        $this->rodarMigration();
        $segundo = $deputado->gabinete->fresh();
        $this->assertSame('admin', $segundo->suspensao);
        $this->assertEquals(
            $primeiro->updated_at->toDateTimeString(),
            $segundo->updated_at->toDateTimeString()
        );
    }

    private function contarTokens(Deputado $deputado): int
    {
        $usuarios = DB::table('users')->where('deputado_id', $deputado->id)->pluck('id');

        return DB::table('personal_access_tokens')
            ->where('tokenable_type', (new User)->getMorphClass())
            ->whereIn('tokenable_id', $usuarios)
            ->count();
    }
}
