<?php

namespace Tests\Unit;

use App\Models\CargoLideranca;
use App\Models\ClassificacaoLideranca;
use App\Models\Deputado;
use App\Models\Lideranca;
use App\Models\Municipio;
use App\Services\RankingLideranacaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class RankingLideranacaServiceTest extends TestCase
{
    use DatabaseTransactions;

    private RankingLideranacaService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(RankingLideranacaService::class);
    }

    /**
     * Testa se nivel_atividade é calculado como 0 quando não há reuniões.
     */
    public function test_nivel_atividade_zero_sem_reunioes()
    {
        $deputado = Deputado::factory()->create();
        $lideranca = $this->criarLideranca($deputado);

        $scores = $this->service->calcularScores($deputado);
        $item = $scores->firstWhere('lideranca_id', $lideranca->id);

        $this->assertEquals(0, $item['nivel_atividade']);
    }

    /**
     * Testa se nivel_atividade é calculado como 1 (reunião últimos 30 dias).
     */
    public function test_nivel_atividade_um_reuniao_ultimos_30_dias()
    {
        $deputado = Deputado::factory()->create();
        $lideranca = $this->criarLideranca($deputado);

        // Criar reunião nos últimos 20 dias
        $this->criarReuniaoReuniaoLideranca(
            $deputado->id,
            $lideranca->id,
            now()->subDays(20)
        );

        $scores = $this->service->calcularScores($deputado);
        $item = $scores->firstWhere('lideranca_id', $lideranca->id);

        $this->assertEquals(1, $item['nivel_atividade']);
    }

    /**
     * Testa se nivel_atividade é calculado como 2 (reunião últimos 15 dias + ≥2 reuniões em 60 dias).
     */
    public function test_nivel_atividade_dois_reuniao_recente_e_frequencia()
    {
        $deputado = Deputado::factory()->create();
        $lideranca = $this->criarLideranca($deputado);

        // Criar 2 reuniões: uma há 10 dias e outra há 40 dias
        $this->criarReuniaoReuniaoLideranca($deputado->id, $lideranca->id, now()->subDays(10));
        $this->criarReuniaoReuniaoLideranca($deputado->id, $lideranca->id, now()->subDays(40));

        $scores = $this->service->calcularScores($deputado);
        $item = $scores->firstWhere('lideranca_id', $lideranca->id);

        $this->assertEquals(2, $item['nivel_atividade']);
    }

    /**
     * Testa se nivel_atividade é calculado como 3 (reunião últimos 7 dias + ≥3 reuniões em 60 dias).
     */
    public function test_nivel_atividade_tres_reuniao_muito_recente_e_alta_frequencia()
    {
        $deputado = Deputado::factory()->create();
        $lideranca = $this->criarLideranca($deputado);

        // Criar 3 reuniões nos últimos 60 dias: 5, 25, 45 dias atrás
        $this->criarReuniaoReuniaoLideranca($deputado->id, $lideranca->id, now()->subDays(5));
        $this->criarReuniaoReuniaoLideranca($deputado->id, $lideranca->id, now()->subDays(25));
        $this->criarReuniaoReuniaoLideranca($deputado->id, $lideranca->id, now()->subDays(45));

        $scores = $this->service->calcularScores($deputado);
        $item = $scores->firstWhere('lideranca_id', $lideranca->id);

        $this->assertEquals(3, $item['nivel_atividade']);
    }

    /**
     * Testa isolamento de scores por deputado_id.
     */
    public function test_isolamento_por_deputado_id()
    {
        $deputado1 = Deputado::factory()->create();
        $deputado2 = Deputado::factory()->create();

        $lideranca1 = $this->criarLideranca($deputado1);
        $lideranca2 = $this->criarLideranca($deputado2);

        // Criar reunião apenas para lideranca1
        $this->criarReuniaoReuniaoLideranca($deputado1->id, $lideranca1->id, now()->subDays(10));

        $scores1 = $this->service->calcularScores($deputado1);
        $scores2 = $this->service->calcularScores($deputado2);

        // Verificar que os scores não vazam entre deputados
        $this->assertTrue($scores1->count() >= 1);
        $item1 = $scores1->firstWhere('lideranca_id', $lideranca1->id);
        $this->assertNotNull($item1);
        $this->assertGreater($item1['pontos_recencia'], 0);

        // lideranca2 não deve ter data de reunião, então pontos_recencia = 0
        $item2 = $scores2->firstWhere('lideranca_id', $lideranca2->id);
        $this->assertNotNull($item2);
        $this->assertEquals(0, $item2['pontos_recencia']);
    }

    /**
     * Testa que o array retornado tem a estrutura esperada.
     */
    public function test_calcular_scores_retorna_estrutura_esperada()
    {
        $deputado = Deputado::factory()->create();
        $lideranca = $this->criarLideranca($deputado);

        $scores = $this->service->calcularScores($deputado);
        $item = $scores->firstWhere('lideranca_id', $lideranca->id);

        $this->assertArrayHasKey('lideranca_id', $item);
        $this->assertArrayHasKey('pontuacao', $item);
        $this->assertArrayHasKey('pontos_recencia', $item);
        $this->assertArrayHasKey('pontos_frequencia', $item);
        $this->assertArrayHasKey('pontos_sucesso', $item);
        $this->assertArrayHasKey('pontos_acoes', $item);
        $this->assertArrayHasKey('nivel_atividade', $item);

        // Verificar tipos
        $this->assertIsInt($item['lideranca_id']);
        $this->assertIsFloat($item['pontuacao']);
        $this->assertIsFloat($item['pontos_recencia']);
        $this->assertIsFloat($item['pontos_frequencia']);
        $this->assertIsFloat($item['pontos_sucesso']);
        $this->assertIsFloat($item['pontos_acoes']);
        $this->assertIsInt($item['nivel_atividade']);
    }

    /**
     * Helper: cria uma liderança associada a um deputado.
     */
    private function criarLideranca(Deputado $deputado): Lideranca
    {
        // Criar municipio se não existir
        $municipio = Municipio::firstOrCreate(['id_municipio' => 1], [
            'nome' => 'Teste',
            'uf' => 'SP',
        ]);

        // Criar classificação
        $classificacao = ClassificacaoLideranca::firstOrCreate(['slug' => 'politica'], [
            'nome' => 'Política',
        ]);

        // Criar cargo
        $cargo = CargoLideranca::firstOrCreate(['slug' => 'prefeito'], [
            'nome' => 'Prefeito',
            'classificacao_id' => $classificacao->id,
        ]);

        return Lideranca::create([
            'deputado_id' => $deputado->id,
            'user_id' => $deputado->user_id ?? 1,
            'id_municipio' => $municipio->id_municipio,
            'classificacao_id' => $classificacao->id,
            'funcao_id' => $cargo->id,
            'nome' => 'Test Leader',
            'alinhamento' => 'aliado',
        ]);
    }

    /**
     * Helper: cria uma reunião de liderança.
     */
    private function criarReuniaoReuniaoLideranca(int $deputadoId, int $liderancaId, $data)
    {
        \DB::table('reuniao_liderancas')->insert([
            'deputado_id' => $deputadoId,
            'lideranca_id' => $liderancaId,
            'data' => $data->toDateString(),
            'resultado' => 'sucesso',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
