<?php

namespace Tests\Feature;

use App\Models\CargoLideranca;
use App\Models\ClassificacaoLideranca;
use App\Models\Deputado;
use App\Models\Lideranca;
use App\Models\Municipio;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LiderancaControllerEngajamentoTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Deputado $deputado;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deputado = Deputado::factory()->create(['ativo' => true]);
        $this->user = User::factory()->create([
            'deputado_id' => $this->deputado->id,
            'ativo' => true,
        ]);

        Sanctum::actingAs($this->user);
    }

    /**
     * Testa que GET /api/me/liderancas (paginado) retorna engajamento.
     */
    public function test_liderancas_paginado_retorna_engajamento()
    {
        $lideranca = $this->criarLideranca($this->deputado);

        // Atualizar com scores persistidos
        $lideranca->update([
            'pontuacao' => 7.5,
            'nivel_atividade' => 2,
            'subnotas_json' => [
                'recencia' => 6.5,
                'frequencia' => 7.0,
                'sucesso' => 9.0,
                'acoes' => 7.0,
            ],
        ]);

        $response = $this->getJson('/api/me/liderancas');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'data' => [
                '*' => [
                    'id',
                    'nome',
                    'engajamento' => [
                        'pontuacao',
                        'nivel_atividade',
                        'subnotas' => [
                            'recencia',
                            'frequencia',
                            'sucesso',
                            'acoes',
                        ],
                    ],
                ],
            ],
        ]);

        $data = $response->json('data.0');
        $this->assertEquals(7.5, $data['engajamento']['pontuacao']);
        $this->assertEquals(2, $data['engajamento']['nivel_atividade']);
        $this->assertEquals(6.5, $data['engajamento']['subnotas']['recencia']);
    }

    /**
     * Testa que GET /api/me/liderancas?all=true NÃO retorna engajamento.
     */
    public function test_liderancas_all_true_nao_retorna_engajamento()
    {
        $lideranca = $this->criarLideranca($this->deputado);

        // Atualizar com scores persistidos
        $lideranca->update([
            'pontuacao' => 7.5,
            'nivel_atividade' => 2,
        ]);

        $response = $this->getJson('/api/me/liderancas?all=true');

        $response->assertStatus(200);

        // Verificar que engajamento não está presente
        $data = $response->json('data.0');
        $this->assertArrayNotHasKey('engajamento', $data);
    }

    /**
     * Testa que apenas lideranças do deputado autenticado são retornadas.
     */
    public function test_isolamento_por_deputado()
    {
        $outroDeputado = Deputado::factory()->create(['ativo' => true]);
        $lideranca1 = $this->criarLideranca($this->deputado);
        $lideranca2 = $this->criarLideranca($outroDeputado);

        $response = $this->getJson('/api/me/liderancas');

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->toArray();

        $this->assertContains($lideranca1->id, $ids);
        $this->assertNotContains($lideranca2->id, $ids);
    }

    /**
     * Testa que engajamento é null quando não foi calculado.
     */
    public function test_engajamento_null_quando_nao_calculado()
    {
        $lideranca = $this->criarLideranca($this->deputado);
        // Sem atualizar com scores

        $response = $this->getJson('/api/me/liderancas');

        $response->assertStatus(200);
        $data = $response->json('data.0');

        // engajamento pode estar presente com valores null ou pode estar ausente
        if (isset($data['engajamento'])) {
            $this->assertNull($data['engajamento']['pontuacao']);
            $this->assertNull($data['engajamento']['nivel_atividade']);
        }
    }

    /**
     * Testa paginação e per_page.
     */
    public function test_liderancas_paginacao_respeta_per_page()
    {
        for ($i = 0; $i < 5; $i++) {
            $this->criarLideranca($this->deputado);
        }

        $response = $this->getJson('/api/me/liderancas?per_page=2');

        $response->assertStatus(200);
        $this->assertCount(2, $response->json('data'));
    }

    /**
     * Helper: cria uma liderança.
     */
    private function criarLideranca(Deputado $deputado): Lideranca
    {
        $municipio = Municipio::firstOrCreate(['id_municipio' => 1], [
            'nome' => 'Teste',
            'uf' => 'SP',
        ]);

        $classificacao = ClassificacaoLideranca::firstOrCreate(['slug' => 'politica'], [
            'nome' => 'Política',
        ]);

        $cargo = CargoLideranca::firstOrCreate(['slug' => 'prefeito'], [
            'nome' => 'Prefeito',
            'classificacao_id' => $classificacao->id,
        ]);

        return Lideranca::create([
            'deputado_id' => $deputado->id,
            'user_id' => $this->user->id,
            'id_municipio' => $municipio->id_municipio,
            'classificacao_id' => $classificacao->id,
            'funcao_id' => $cargo->id,
            'nome' => 'Test Leader '.uniqid(),
            'alinhamento' => 'aliado',
        ]);
    }
}
