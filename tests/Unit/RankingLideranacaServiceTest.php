<?php

namespace Tests\Unit;

use App\Models\Deputado;
use App\Models\Lideranca;
use App\Models\Municipio;
use App\Models\ReuniaoLideranca;
use App\Models\User;
use App\Services\RankingLideranacaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\CriaGabineteDeTeste;
use Tests\TestCase;

class RankingLideranacaServiceTest extends TestCase
{
    use CriaGabineteDeTeste;
    use DatabaseTransactions;

    private Deputado $deputado;

    private User $user;

    private RankingLideranacaService $rankingService;

    private Municipio $municipio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rankingService = new RankingLideranacaService;
        $this->municipio = Municipio::first();

        $this->deputado = Deputado::create([
            'titulo_eleitoral' => fake()->unique()->numerify('##########'),
            'nome' => 'Deputado Ranking Test',
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);

        $this->criarGabineteCortesia($this->deputado);

        $this->user = User::factory()->create([
            'deputado_id' => $this->deputado->id,
            'ativo' => true,
        ]);

        // Limpar cache antes de cada teste
        Cache::forget("lideranca_scores_{$this->deputado->id}");
    }

    public function test_ranking_sem_liderancas_retorna_vazio(): void
    {
        $scores = $this->rankingService->calcularScores($this->deputado);

        $this->assertEmpty($scores);
    }

    public function test_ranking_com_lideranca_sem_reunioes_retorna_zero(): void
    {
        $lideranca = Lideranca::create([
            'deputado_id' => $this->deputado->id,
            'user_id' => $this->user->id,
            'id_municipio' => $this->municipio->id_municipio,
            'classificacao_id' => 1,
            'funcao_id' => 1,
            'nome' => 'Liderança Sem Reunião',
            'telefone' => '11999999999',
        ]);

        $scores = $this->rankingService->calcularScores($this->deputado);

        $this->assertCount(1, $scores);
        $this->assertEquals(0.0, $scores->first()['pontuacao']);
    }

    public function test_ranking_considera_recencia(): void
    {
        $lideranca = Lideranca::create([
            'deputado_id' => $this->deputado->id,
            'user_id' => $this->user->id,
            'id_municipio' => $this->municipio->id_municipio,
            'classificacao_id' => 1,
            'funcao_id' => 1,
            'nome' => 'Liderança Recente',
            'telefone' => '11999999999',
        ]);

        // Reunião recente (hoje)
        ReuniaoLideranca::create([
            'deputado_id' => $this->deputado->id,
            'lideranca_id' => $lideranca->id,
            'data' => now()->format('Y-m-d'),
            'tipo' => 'reunião',
            'resultado' => 'sucesso',
        ]);

        // Limpar cache pra calcular novo
        Cache::forget("lideranca_scores_{$this->deputado->id}");

        $scores = $this->rankingService->calcularScores($this->deputado);

        $this->assertCount(1, $scores);
        $score = $scores->first();

        // Recência (40%) deve ser máxima (10 pontos) = 4 pontos na nota final
        // Frequência 1 reunião = 2 pontos (25%) = 0.5 pontos na nota final
        // Taxa sucesso 100% = 10 pontos (10%) = 1 ponto na nota final
        // Ações = 0 (25%) = 0 pontos
        // Total ≈ 5.5 pontos
        $this->assertGreaterThan(4.0, $score['pontuacao']);
        $this->assertLessThan(6.0, $score['pontuacao']);
    }

    public function test_ranking_cache_funciona(): void
    {
        $lideranca = Lideranca::create([
            'deputado_id' => $this->deputado->id,
            'user_id' => $this->user->id,
            'id_municipio' => $this->municipio->id_municipio,
            'classificacao_id' => 1,
            'funcao_id' => 1,
            'nome' => 'Liderança Cache',
            'telefone' => '11999999999',
        ]);

        ReuniaoLideranca::create([
            'deputado_id' => $this->deputado->id,
            'lideranca_id' => $lideranca->id,
            'data' => now()->format('Y-m-d'),
            'tipo' => 'reunião',
            'resultado' => 'sucesso',
        ]);

        // Primeira chamada — calcula e cacheia
        $scores1 = $this->rankingService->calcularScores($this->deputado);

        // Segunda chamada — deve vir do cache (mesmo resultado)
        $scores2 = $this->rankingService->calcularScores($this->deputado);

        $this->assertEquals($scores1, $scores2);

        // Verificar que o cache existe
        $cached = Cache::get("lideranca_scores_{$this->deputado->id}");
        $this->assertNotNull($cached);
    }

    public function test_ranking_ordena_por_score_desc(): void
    {
        $lideranca1 = Lideranca::create([
            'deputado_id' => $this->deputado->id,
            'user_id' => $this->user->id,
            'id_municipio' => $this->municipio->id_municipio,
            'classificacao_id' => 1,
            'funcao_id' => 1,
            'nome' => 'Liderança 1',
            'telefone' => '11999999999',
        ]);

        $lideranca2 = Lideranca::create([
            'deputado_id' => $this->deputado->id,
            'user_id' => $this->user->id,
            'id_municipio' => $this->municipio->id_municipio,
            'classificacao_id' => 1,
            'funcao_id' => 1,
            'nome' => 'Liderança 2',
            'telefone' => '11988888888',
        ]);

        // Liderança 1: 2 reuniões recentes
        ReuniaoLideranca::create([
            'deputado_id' => $this->deputado->id,
            'lideranca_id' => $lideranca1->id,
            'data' => now()->format('Y-m-d'),
            'tipo' => 'reunião',
            'resultado' => 'sucesso',
        ]);

        ReuniaoLideranca::create([
            'deputado_id' => $this->deputado->id,
            'lideranca_id' => $lideranca1->id,
            'data' => now()->subDay()->format('Y-m-d'),
            'tipo' => 'reunião',
            'resultado' => 'sucesso',
        ]);

        // Liderança 2: 1 reunião antiga
        ReuniaoLideranca::create([
            'deputado_id' => $this->deputado->id,
            'lideranca_id' => $lideranca2->id,
            'data' => now()->subDays(50)->format('Y-m-d'),
            'tipo' => 'reunião',
            'resultado' => 'sucesso',
        ]);

        Cache::forget("lideranca_scores_{$this->deputado->id}");

        $scores = $this->rankingService->calcularScores($this->deputado);

        $this->assertCount(2, $scores);
        // Liderança 1 deve ter score maior (recência e frequência maiores)
        $this->assertGreaterThan(
            $scores->last()['pontuacao'],
            $scores->first()['pontuacao']
        );
    }

    public function test_ranking_escopo_por_deputado_isolado(): void
    {
        $outroDeputado = Deputado::create([
            'titulo_eleitoral' => fake()->unique()->numerify('##########'),
            'nome' => 'Outro Deputado Ranking',
            'partido' => 'BBB',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);

        $this->criarGabineteCortesia($outroDeputado);

        $outroUser = User::factory()->create([
            'deputado_id' => $outroDeputado->id,
            'ativo' => true,
        ]);

        // Liderança do próprio deputado
        $lideranca1 = Lideranca::create([
            'deputado_id' => $this->deputado->id,
            'user_id' => $this->user->id,
            'id_municipio' => $this->municipio->id_municipio,
            'classificacao_id' => 1,
            'funcao_id' => 1,
            'nome' => 'Liderança Próprio',
            'telefone' => '11999999999',
        ]);

        // Liderança do outro deputado
        $lideranca2 = Lideranca::create([
            'deputado_id' => $outroDeputado->id,
            'user_id' => $outroUser->id,
            'id_municipio' => $this->municipio->id_municipio,
            'classificacao_id' => 1,
            'funcao_id' => 1,
            'nome' => 'Liderança Outro',
            'telefone' => '11988888888',
        ]);

        // Reunião do próprio
        ReuniaoLideranca::create([
            'deputado_id' => $this->deputado->id,
            'lideranca_id' => $lideranca1->id,
            'data' => now()->format('Y-m-d'),
            'tipo' => 'reunião',
            'resultado' => 'sucesso',
        ]);

        // Reunião do outro
        ReuniaoLideranca::create([
            'deputado_id' => $outroDeputado->id,
            'lideranca_id' => $lideranca2->id,
            'data' => now()->format('Y-m-d'),
            'tipo' => 'reunião',
            'resultado' => 'sucesso',
        ]);

        $scores = $this->rankingService->calcularScores($this->deputado);

        // Deve conter apenas 1 liderança (a do próprio deputado)
        $this->assertCount(1, $scores);
        $this->assertEquals($lideranca1->id, $scores->first()['lideranca_id']);
    }
}
