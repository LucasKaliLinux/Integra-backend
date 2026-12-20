<?php

namespace Tests\Feature;

use App\Models\CargoLideranca;
use App\Models\ClassificacaoLideranca;
use App\Models\Deputado;
use App\Models\Lideranca;
use App\Models\Municipio;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LiderancaControllerEngajamentoTest extends TestCase
{
    use DatabaseTransactions;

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
     * Testa que GET /api/me/liderancas (paginado) retorna engajamento
     * calculado on-demand pelo RankingLideranacaService (não da coluna crua).
     */
    public function test_liderancas_paginado_retorna_engajamento()
    {
        $lideranca = $this->criarLideranca($this->deputado);

        // Uma reunião hoje: recência 10, frequência 2, sucesso 10, ações 0.
        // pontuacao = 10*0.40 + 2*0.25 + 10*0.10 + 0*0.25 = 5.5 ; nível 1.
        $this->criarReuniao($lideranca, now());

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
                        'trending',
                    ],
                ],
            ],
        ]);

        $data = $response->json('data.0');
        $this->assertEquals(5.5, $data['engajamento']['pontuacao']);
        $this->assertEquals(1, $data['engajamento']['nivel_atividade']);
        $this->assertEquals(10.0, $data['engajamento']['subnotas']['recencia']);
        $this->assertEquals(10.0, $data['engajamento']['subnotas']['sucesso']);
        $this->assertIsBool($data['engajamento']['trending']);
    }

    /**
     * Testa que `trending` é true para o top-5 (coluna persistida) e
     * false para quem está fora.
     */
    public function test_trending_reflete_top5_da_coluna_persistida()
    {
        $top = $this->criarLideranca($this->deputado);
        $top->update(['pontuacao' => 8.0]);

        $fora = $this->criarLideranca($this->deputado);
        $fora->update(['pontuacao' => 0]);

        $response = $this->getJson('/api/me/liderancas');
        $response->assertStatus(200);

        $porId = collect($response->json('data'))->keyBy('id');

        $this->assertTrue($porId[$top->id]['engajamento']['trending']);
        $this->assertFalse($porId[$fora->id]['engajamento']['trending']);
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
     * Testa que engajamento vem zerado (calculado) quando a liderança não tem
     * nenhuma atividade. Com o enriquecimento via service, o valor é 0.0/0 real,
     * não mais `null` (a coluna crua deixou de alimentar o payload).
     */
    public function test_engajamento_zerado_quando_sem_atividade()
    {
        $this->criarLideranca($this->deputado);
        // Sem reuniões nem ações.

        $response = $this->getJson('/api/me/liderancas');

        $response->assertStatus(200);
        $data = $response->json('data.0');

        $this->assertSame(0.0, $data['engajamento']['pontuacao']);
        $this->assertSame(0, $data['engajamento']['nivel_atividade']);
        $this->assertFalse($data['engajamento']['trending']);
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

    /**
     * Helper: insere uma reunião de liderança com resultado 'sucesso'.
     */
    private function criarReuniao(Lideranca $lideranca, \DateTimeInterface $data): void
    {
        \Illuminate\Support\Facades\DB::table('reuniao_liderancas')->insert([
            'deputado_id' => $lideranca->deputado_id,
            'lideranca_id' => $lideranca->id,
            'data' => $data->format('Y-m-d'),
            'resultado' => 'sucesso',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
