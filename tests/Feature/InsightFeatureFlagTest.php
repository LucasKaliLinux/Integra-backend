<?php

namespace Tests\Feature;

use App\Models\Deputado;
use App\Models\Municipio;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CriaGabineteDeTeste;
use Tests\TestCase;

/**
 * As rotas /insight só são registradas quando config('insight.ativo') é
 * true no boot da aplicação. Como o registro acontece na criação do app,
 * a flag é desligada via variável de ambiente ANTES de parent::setUp()
 * (que cria a aplicação), e restaurada no tearDown para não afetar os
 * demais testes (phpunit.xml define INSIGHT_ATIVO=true).
 *
 * Diferente do CAMPANHA_ATIVA, esta flag não é temporária: é um kill
 * switch permanente para liberar (ou não) o módulo Insight para clientes,
 * independente do gate de plano `can:recurso-pro` de cada gabinete.
 */
class InsightFeatureFlagTest extends TestCase
{
    use CriaGabineteDeTeste;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        putenv('INSIGHT_ATIVO=false');
        $_ENV['INSIGHT_ATIVO'] = 'false';
        $_SERVER['INSIGHT_ATIVO'] = 'false';

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        putenv('INSIGHT_ATIVO=true');
        $_ENV['INSIGHT_ATIVO'] = 'true';
        $_SERVER['INSIGHT_ATIVO'] = 'true';
    }

    public function test_rotas_de_insight_nao_existem_com_flag_desligada(): void
    {
        $this->assertFalse(config('insight.ativo'));

        $deputado = Deputado::create([
            'titulo_eleitoral' => fake()->unique()->numerify('##########'),
            'nome' => 'Deputado Flag Insight '.uniqid(),
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);
        $this->criarGabineteCortesia($deputado);

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $user->assignRole('admin');

        $municipio = Municipio::query()->first();

        $this->actingAs($user, 'sanctum');

        $this->getJson("/api/me/estrategia/municipios/{$municipio->id_municipio}/insight")
            ->assertNotFound();

        $this->postJson("/api/me/estrategia/municipios/{$municipio->id_municipio}/insight")
            ->assertNotFound();
    }
}
