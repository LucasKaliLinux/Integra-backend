<?php

namespace Tests\Feature;

use App\Models\Deputado;
use App\Models\Lideranca;
use App\Models\ReuniaoLideranca;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\CriaGabineteDeTeste;
use Tests\TestCase;

class ReuniaoLiderancaTest extends TestCase
{
    use CriaGabineteDeTeste;
    use DatabaseTransactions;

    private Deputado $deputado;

    private User $user;

    private Lideranca $lideranca;

    private \App\Models\Municipio $municipio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->municipio = \App\Models\Municipio::first();

        $this->deputado = Deputado::create([
            'titulo_eleitoral' => fake()->unique()->numerify('##########'),
            'nome' => 'Deputado Reunião Test',
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);

        $this->criarGabineteCortesia($this->deputado);

        $this->user = User::factory()->create([
            'deputado_id' => $this->deputado->id,
            'ativo' => true,
        ]);

        $this->lideranca = Lideranca::create([
            'deputado_id' => $this->deputado->id,
            'user_id' => $this->user->id,
            'id_municipio' => $this->municipio->id_municipio,
            'classificacao_id' => 1,
            'funcao_id' => 1,
            'nome' => 'Liderança Teste',
            'telefone' => '11999999999',
        ]);
    }

    public function test_store_reuniao_valida(): void
    {
        $this->actingAs($this->user, 'sanctum');

        $response = $this->postJson('/api/reunioes-liderancas', [
            'lideranca_id' => $this->lideranca->id,
            'data' => now()->subDay()->format('Y-m-d'),
            'tipo' => 'reunião',
            'resultado' => 'sucesso',
            'observacao' => 'Reunião produtiva',
        ]);

        $response->assertCreated();
        $response->assertJsonStructure([
            'id',
            'lideranca' => ['id', 'nome'],
            'data',
            'tipo',
            'resultado',
            'observacao',
            'created_at',
        ]);

        $this->assertDatabaseHas('reuniao_liderancas', [
            'deputado_id' => $this->deputado->id,
            'lideranca_id' => $this->lideranca->id,
            'tipo' => 'reunião',
            'resultado' => 'sucesso',
        ]);
    }

    public function test_store_rejeita_lideranca_outro_deputado(): void
    {
        $outroDeputado = Deputado::create([
            'titulo_eleitoral' => fake()->unique()->numerify('##########'),
            'nome' => 'Outro Deputado',
            'partido' => 'BBB',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);

        $this->criarGabineteCortesia($outroDeputado);

        $liderancaOutro = Lideranca::create([
            'deputado_id' => $outroDeputado->id,
            'user_id' => User::factory()->create(['deputado_id' => $outroDeputado->id])->id,
            'id_municipio' => $this->municipio->id_municipio,
            'classificacao_id' => 1,
            'funcao_id' => 1,
            'nome' => 'Liderança do Outro',
            'telefone' => '11999999999',
        ]);

        $this->actingAs($this->user, 'sanctum');

        $response = $this->postJson('/api/reunioes-liderancas', [
            'lideranca_id' => $liderancaOutro->id,
            'data' => now()->subDay()->format('Y-m-d'),
            'tipo' => 'reunião',
            'resultado' => 'sucesso',
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors('lideranca_id');
    }

    public function test_store_rejeita_data_futura(): void
    {
        $this->actingAs($this->user, 'sanctum');

        $response = $this->postJson('/api/reunioes-liderancas', [
            'lideranca_id' => $this->lideranca->id,
            'data' => now()->addDay()->format('Y-m-d'),
            'tipo' => 'reunião',
            'resultado' => 'sucesso',
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors('data');
    }

    public function test_index_retorna_historico_paginado(): void
    {
        // Criar 5 reuniões
        for ($i = 0; $i < 5; $i++) {
            ReuniaoLideranca::create([
                'deputado_id' => $this->deputado->id,
                'lideranca_id' => $this->lideranca->id,
                'data' => now()->subDays($i)->format('Y-m-d'),
                'tipo' => 'reunião',
                'resultado' => 'sucesso',
            ]);
        }

        $this->actingAs($this->user, 'sanctum');

        $response = $this->getJson('/api/reunioes-liderancas');

        $response->assertOk();
        $response->assertJsonStructure([
            'data' => [
                '*' => [
                    'id',
                    'lideranca' => ['id', 'nome'],
                    'data',
                    'tipo',
                    'resultado',
                    'observacao',
                    'created_at',
                ],
            ],
            'links',
            'meta',
        ]);

        $this->assertCount(5, $response->json('data'));
    }

    public function test_index_filtra_por_lideranca(): void
    {
        $lideranca2 = Lideranca::create([
            'deputado_id' => $this->deputado->id,
            'user_id' => $this->user->id,
            'id_municipio' => $this->municipio->id_municipio,
            'classificacao_id' => 1,
            'funcao_id' => 1,
            'nome' => 'Liderança 2',
            'telefone' => '11988888888',
        ]);

        ReuniaoLideranca::create([
            'deputado_id' => $this->deputado->id,
            'lideranca_id' => $this->lideranca->id,
            'data' => now()->subDay()->format('Y-m-d'),
            'tipo' => 'reunião',
            'resultado' => 'sucesso',
        ]);

        ReuniaoLideranca::create([
            'deputado_id' => $this->deputado->id,
            'lideranca_id' => $lideranca2->id,
            'data' => now()->subDay()->format('Y-m-d'),
            'tipo' => 'ligação',
            'resultado' => 'aguardando',
        ]);

        $this->actingAs($this->user, 'sanctum');

        $response = $this->getJson("/api/reunioes-liderancas?lideranca_id={$this->lideranca->id}");

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
        $this->assertEquals($this->lideranca->id, $response->json('data.0.lideranca.id'));
    }

    public function test_destroy_remove_reuniao(): void
    {
        $reuniao = ReuniaoLideranca::create([
            'deputado_id' => $this->deputado->id,
            'lideranca_id' => $this->lideranca->id,
            'data' => now()->subDay()->format('Y-m-d'),
            'tipo' => 'reunião',
            'resultado' => 'sucesso',
        ]);

        $this->actingAs($this->user, 'sanctum');

        $response = $this->deleteJson("/api/reunioes-liderancas/{$reuniao->id}");

        $response->assertOk();
        $response->assertJson(['message' => 'Reunião removida com sucesso.']);

        $this->assertDatabaseMissing('reuniao_liderancas', ['id' => $reuniao->id]);
    }

    public function test_escopo_deputado_isolado(): void
    {
        $outroDeputado = Deputado::create([
            'titulo_eleitoral' => fake()->unique()->numerify('##########'),
            'nome' => 'Outro Deputado Escopo',
            'partido' => 'CCC',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);

        $this->criarGabineteCortesia($outroDeputado);

        $outroUser = User::factory()->create([
            'deputado_id' => $outroDeputado->id,
            'ativo' => true,
        ]);

        $liderancaOutro = Lideranca::create([
            'deputado_id' => $outroDeputado->id,
            'user_id' => $outroUser->id,
            'id_municipio' => $this->municipio->id_municipio,
            'classificacao_id' => 1,
            'funcao_id' => 1,
            'nome' => 'Liderança do Outro Deputado',
            'telefone' => '11977777777',
        ]);

        // Criar reunião para próprio deputado
        ReuniaoLideranca::create([
            'deputado_id' => $this->deputado->id,
            'lideranca_id' => $this->lideranca->id,
            'data' => now()->subDay()->format('Y-m-d'),
            'tipo' => 'reunião',
            'resultado' => 'sucesso',
        ]);

        // Criar reunião para outro deputado
        ReuniaoLideranca::create([
            'deputado_id' => $outroDeputado->id,
            'lideranca_id' => $liderancaOutro->id,
            'data' => now()->subDay()->format('Y-m-d'),
            'tipo' => 'reunião',
            'resultado' => 'sucesso',
        ]);

        $this->actingAs($this->user, 'sanctum');

        $response = $this->getJson('/api/reunioes-liderancas');

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
        $this->assertEquals($this->lideranca->id, $response->json('data.0.lideranca.id'));
    }
}
