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

class LiderancaControllerMapaTest extends TestCase
{
    use CriaGabineteDeTeste;
    use DatabaseTransactions;

    private User $user;

    private Deputado $deputado;

    /** @var array<int,Municipio> */
    private array $municipios;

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

        // `municipios` é dataset externo (IBGE), já populado no banco de testes.
        $this->municipios = Municipio::query()
            ->orderBy('id_municipio')
            ->take(3)
            ->get()
            ->values()
            ->all();
    }

    /**
     * Shape + números corretos num cenário montado.
     * Município A: 3 lideranças → total 3, média (8+6+7)/3 = 7.0, 1 destaque.
     *   - L1 pontuacao 8.0 nivel 2 → destaque (Gate A: >=7 E >=1)
     *   - L2 pontuacao 6.0 nivel 3 → fora (pontuacao < 7)
     *   - L3 pontuacao 7.0 nivel 0 → fora (nivel < 1)
     * Município B: 1 liderança pontuacao 9.0 nivel 1 → total 1, média 9.0, 1 destaque.
     */
    public function test_agregacao_retorna_total_media_e_destaques_corretos()
    {
        [$a, $b] = $this->municipios;

        $this->criarLideranca($this->deputado, $a, 8.0, 2);
        $this->criarLideranca($this->deputado, $a, 6.0, 3);
        $this->criarLideranca($this->deputado, $a, 7.0, 0);

        $this->criarLideranca($this->deputado, $b, 9.0, 1);

        $response = $this->getJson('/api/liderancas/mapa');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'data' => [
                '*' => ['id_municipio', 'nome', 'total', 'pontuacao_media', 'destaques'],
            ],
        ]);

        $porId = collect($response->json('data'))->keyBy('id_municipio');

        $this->assertSame(3, $porId[$a->id_municipio]['total']);
        // JSON serializa o float 7.0 como `7`; comparação frouxa cobre ambos.
        $this->assertEquals(7.0, $porId[$a->id_municipio]['pontuacao_media']);
        $this->assertSame(1, $porId[$a->id_municipio]['destaques']);
        $this->assertSame($a->nome, $porId[$a->id_municipio]['nome']);

        $this->assertSame(1, $porId[$b->id_municipio]['total']);
        $this->assertEquals(9.0, $porId[$b->id_municipio]['pontuacao_media']);
        $this->assertSame(1, $porId[$b->id_municipio]['destaques']);
    }

    /**
     * Município sem nenhuma liderança NÃO aparece no mapa.
     */
    public function test_municipio_sem_lideranca_nao_aparece()
    {
        [$a, , $c] = $this->municipios;

        $this->criarLideranca($this->deputado, $a, 5.0, 1);

        $response = $this->getJson('/api/liderancas/mapa');
        $response->assertStatus(200);

        $ids = collect($response->json('data'))->pluck('id_municipio')->all();

        $this->assertContains($a->id_municipio, $ids);
        $this->assertNotContains($c->id_municipio, $ids);
    }

    /**
     * Isolamento (ownership): lideranças de OUTRO deputado não vazam nem
     * inflam a contagem — mesmo no MESMO município do gabinete autenticado.
     */
    public function test_isolamento_por_deputado()
    {
        [$a, $b] = $this->municipios;

        $this->criarLideranca($this->deputado, $a, 8.0, 2);

        $outroDeputado = Deputado::factory()->create(['ativo' => true]);
        // No mesmo município A (não deve somar ao total de A do nosso gabinete)
        // e num município B exclusivo do outro (não deve aparecer).
        $this->criarLideranca($outroDeputado, $a, 9.0, 3);
        $this->criarLideranca($outroDeputado, $b, 9.0, 3);

        $response = $this->getJson('/api/liderancas/mapa');
        $response->assertStatus(200);

        $porId = collect($response->json('data'))->keyBy('id_municipio');

        // Só o município A aparece, com total 1 (apenas a liderança do gabinete).
        $this->assertCount(1, $porId);
        $this->assertSame(1, $porId[$a->id_municipio]['total']);
        $this->assertSame(1, $porId[$a->id_municipio]['destaques']);
        $this->assertArrayNotHasKey($b->id_municipio, $porId->all());
    }

    private function criarLideranca(Deputado $deputado, Municipio $municipio, float $pontuacao, int $nivel): Lideranca
    {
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
            'pontuacao' => $pontuacao,
            'nivel_atividade' => $nivel,
        ]);
    }
}
