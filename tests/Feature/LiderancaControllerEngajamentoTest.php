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
use Tests\Concerns\CriaGabineteDeTeste;
use Tests\TestCase;

class LiderancaControllerEngajamentoTest extends TestCase
{
    use CriaGabineteDeTeste;
    use DatabaseTransactions;

    private User $user;

    private Deputado $deputado;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deputado = Deputado::factory()->create(['ativo' => true]);
        // Gabinete ATIVO/cortesia para passar pelos middlewares `client`/`plano`.
        $this->criarGabineteCortesia($this->deputado);

        $this->user = User::factory()->create([
            'deputado_id' => $this->deputado->id,
            'ativo' => true,
        ]);

        Sanctum::actingAs($this->user);
    }

    /**
     * Testa que GET /api/liderancas (paginado) retorna engajamento
     * calculado on-demand pelo RankingLideranacaService (não da coluna crua),
     * com a chave `destaque` (int 0|1|2|3).
     */
    public function test_liderancas_paginado_retorna_engajamento()
    {
        $lideranca = $this->criarLideranca($this->deputado);

        // Uma reunião hoje: recência 10, frequência 2, sucesso 10, ações 0.
        // pontuacao = 10*0.40 + 2*0.25 + 10*0.10 + 0*0.25 = 5.5 ; nível 1.
        $this->criarReuniao($lideranca, now());

        $response = $this->getJson('/api/liderancas');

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
                        'destaque',
                    ],
                ],
            ],
        ]);

        $data = $response->json('data.0');
        $this->assertEquals(5.5, $data['engajamento']['pontuacao']);
        $this->assertEquals(1, $data['engajamento']['nivel_atividade']);
        $this->assertEquals(10.0, $data['engajamento']['subnotas']['recencia']);
        $this->assertEquals(10.0, $data['engajamento']['subnotas']['sucesso']);
        // Sem colunas persistidas de engajamento, não é destaque.
        $this->assertIsInt($data['engajamento']['destaque']);
        $this->assertSame(0, $data['engajamento']['destaque']);
    }

    /**
     * (a) Liderança abaixo do piso NÃO recebe destaque.
     * Piso: pontuacao >= 7 E nivel_atividade >= 1 (colunas persistidas).
     */
    public function test_lideranca_abaixo_do_piso_nao_recebe_destaque()
    {
        // Pontuação alta mas nível 0 → fora.
        $semNivel = $this->criarLideranca($this->deputado);
        $semNivel->update(['pontuacao' => 9.0, 'nivel_atividade' => 0]);

        // Nível alto mas pontuação abaixo de 7 → fora.
        $semPontuacao = $this->criarLideranca($this->deputado);
        $semPontuacao->update(['pontuacao' => 6.99, 'nivel_atividade' => 3]);

        // Qualificado: pontuacao >= 7 E nivel >= 1 → recebe destaque.
        $qualificado = $this->criarLideranca($this->deputado);
        $qualificado->update(['pontuacao' => 8.0, 'nivel_atividade' => 2]);

        $response = $this->getJson('/api/liderancas');
        $response->assertStatus(200);

        $porId = collect($response->json('data'))->keyBy('id');

        $this->assertSame(0, $porId[$semNivel->id]['engajamento']['destaque']);
        $this->assertSame(0, $porId[$semPontuacao->id]['engajamento']['destaque']);
        $this->assertSame(2, $porId[$qualificado->id]['engajamento']['destaque']);
    }

    /**
     * (b) Teto de escassez respeitado: criando mais lideranças quentes que o cap,
     * só `cap` recebem destaque — e são as de maior pontuação.
     * cap = min(8, max(1, floor(total * 0.15))). Com total = 20 → cap = 3.
     */
    public function test_teto_de_escassez_respeitado()
    {
        // 15 lideranças "frias" (completam o total para calibrar o cap).
        for ($i = 0; $i < 15; $i++) {
            $fria = $this->criarLideranca($this->deputado);
            $fria->update(['pontuacao' => 0, 'nivel_atividade' => 0]);
        }

        // 5 lideranças "quentes" com pontuações distintas e decrescentes.
        $quentes = [];
        foreach ([9.5, 9.0, 8.5, 8.0, 7.5] as $pontuacao) {
            $l = $this->criarLideranca($this->deputado);
            $l->update(['pontuacao' => $pontuacao, 'nivel_atividade' => 2]);
            $quentes[(string) $pontuacao] = $l->id;
        }

        // total = 20 → cap = floor(20 * 0.15) = 3.
        $response = $this->getJson('/api/liderancas?per_page=16&page=1');
        $response->assertStatus(200);

        // Buscar todas as páginas para colher os destaques.
        $todos = collect($response->json('data'));
        $lastPage = $response->json('meta.last_page') ?? $response->json('last_page');
        for ($p = 2; $p <= $lastPage; $p++) {
            $todos = $todos->merge($this->getJson('/api/liderancas?per_page=16&page='.$p)->json('data'));
        }

        $comDestaque = $todos->filter(fn ($l) => ($l['engajamento']['destaque'] ?? 0) > 0);

        // Exatamente 3 recebem destaque.
        $this->assertCount(3, $comDestaque);

        // E são as 3 de maior pontuação (9.5, 9.0, 8.5).
        $idsComDestaque = $comDestaque->pluck('id')->sort()->values()->all();
        $esperados = collect([$quentes['9.5'], $quentes['9'], $quentes['8.5']])->sort()->values()->all();
        $this->assertSame($esperados, $idsComDestaque);

        // As quentes de menor pontuação ficam de fora.
        $porId = $todos->keyBy('id');
        $this->assertSame(0, $porId[$quentes['8']]['engajamento']['destaque']);
        $this->assertSame(0, $porId[$quentes['7.5']]['engajamento']['destaque']);
    }

    /**
     * (c) Fogos aparecem ANTES dos não-fogos na ordenação da resposta paginada,
     * mesmo quando a liderança destacada foi criada antes das demais.
     */
    public function test_fogos_aparecem_antes_na_ordenacao()
    {
        // Criada PRIMEIRO, mas quente → deve flutuar ao topo.
        $quente = $this->criarLideranca($this->deputado);
        $quente->update(['pontuacao' => 8.0, 'nivel_atividade' => 2]);

        // Criadas DEPOIS, frias → ficariam na frente por `latest()` sem o float.
        $fria1 = $this->criarLideranca($this->deputado);
        $fria1->update(['pontuacao' => 0, 'nivel_atividade' => 0]);
        $fria2 = $this->criarLideranca($this->deputado);
        $fria2->update(['pontuacao' => 0, 'nivel_atividade' => 0]);

        $response = $this->getJson('/api/liderancas');
        $response->assertStatus(200);

        $data = $response->json('data');

        // A quente (destaque) vem em primeiro, apesar de ser a mais antiga.
        $this->assertSame($quente->id, $data[0]['id']);
        $this->assertGreaterThan(0, $data[0]['engajamento']['destaque']);
    }

    /**
     * (d) Conjunto de destaque vazio → resposta 200 e ordem preservada (latest()).
     */
    public function test_conjunto_vazio_mantem_ordem()
    {
        $l1 = $this->criarLideranca($this->deputado);
        // Timestamps distintos para `latest()` ser determinístico (sem empate).
        // forceFill: `created_at` não é mass-assignable.
        $l1->forceFill(['created_at' => now()->subMinute()])->save();
        $l2 = $this->criarLideranca($this->deputado);
        // Sem colunas persistidas de engajamento → nenhum destaque.

        $response = $this->getJson('/api/liderancas');
        $response->assertStatus(200);

        $data = $response->json('data');

        // Ordem latest(): a mais recente primeiro.
        $this->assertSame($l2->id, $data[0]['id']);
        $this->assertSame($l1->id, $data[1]['id']);

        foreach ($data as $item) {
            $this->assertSame(0, $item['engajamento']['destaque']);
        }
    }

    /**
     * Testa que GET /api/liderancas?all=true NÃO retorna engajamento.
     */
    public function test_liderancas_all_true_nao_retorna_engajamento()
    {
        $lideranca = $this->criarLideranca($this->deputado);

        // Atualizar com scores persistidos
        $lideranca->update([
            'pontuacao' => 7.5,
            'nivel_atividade' => 2,
        ]);

        $response = $this->getJson('/api/liderancas?all=true');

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

        $response = $this->getJson('/api/liderancas');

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

        $response = $this->getJson('/api/liderancas');

        $response->assertStatus(200);
        $data = $response->json('data.0');

        // JSON serializa o float 0.0 como `0`; comparação frouxa cobre ambos.
        $this->assertEquals(0.0, $data['engajamento']['pontuacao']);
        $this->assertSame(0, $data['engajamento']['nivel_atividade']);
        $this->assertSame(0, $data['engajamento']['destaque']);
    }

    /**
     * Testa paginação e per_page.
     */
    public function test_liderancas_paginacao_respeta_per_page()
    {
        for ($i = 0; $i < 5; $i++) {
            $this->criarLideranca($this->deputado);
        }

        $response = $this->getJson('/api/liderancas?per_page=2');

        $response->assertStatus(200);
        $this->assertCount(2, $response->json('data'));
    }

    /**
     * Helper: cria uma liderança.
     */
    private function criarLideranca(Deputado $deputado): Lideranca
    {
        // `municipios` é dataset externo (IBGE), já populado no banco de testes.
        $municipio = Municipio::query()->firstOrFail();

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
