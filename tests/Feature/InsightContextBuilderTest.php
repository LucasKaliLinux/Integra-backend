<?php

namespace Tests\Feature;

use App\Models\CargoLideranca;
use App\Models\Deputado;
use App\Models\Lideranca;
use App\Models\Municipio;
use App\Models\User;
use App\Services\InsightContextBuilder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Cobertura da decomposição do potencial de votos por liderança
 * (potencial_votos.composicao) — item 1 do Insight v2: a IA compõe cenários
 * somando/removendo contribuições já calculadas pelo backend, sem aritmética
 * própria. Usa um município fictício (fora da faixa de IDs reais do IBGE)
 * com dados de votação fabricados, no mesmo padrão de EstrategiaControllerTest.
 */
class InsightContextBuilderTest extends TestCase
{
    use DatabaseTransactions;

    private const ANO_DEPUTADO = 2022;

    private const ANO_LIDERANCA = 2024;

    private const ID_MUNICIPIO = 9800301;

    private function criarDeputado(): Deputado
    {
        return Deputado::create([
            'titulo_eleitoral' => fake()->unique()->numerify('##########'),
            'nome' => 'Deputado Composicao '.uniqid(),
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);
    }

    private function criarUsuario(Deputado $deputado): User
    {
        return User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
    }

    private function inserirMunicipioComBaseDoDeputado(Deputado $deputado, int $votosDeputado): Municipio
    {
        DB::table('municipios')->insert([
            'id_municipio' => self::ID_MUNICIPIO,
            'nome' => 'Município Composição',
            'populacao' => 20000,
        ]);

        DB::table('eleitores')->insert([
            'id_municipio' => self::ID_MUNICIPIO,
            'ano' => self::ANO_DEPUTADO,
            'total_eleitores' => 10000,
        ]);

        DB::table('votacao')->insert([
            'ano' => self::ANO_DEPUTADO,
            'turno' => 1,
            'tipo_eleicao' => 'ordinaria',
            'id_eleicao' => self::ID_MUNICIPIO,
            'id_municipio' => self::ID_MUNICIPIO,
            'cargo' => 'deputado estadual',
            'sigla_partido' => 'AAA',
            'sequencial_candidato' => self::ID_MUNICIPIO,
            'titulo_eleitoral_candidato' => $deputado->titulo_eleitoral,
            'numero_candidato' => 12345,
            'votos' => $votosDeputado,
            'resultado' => 'eleito',
        ]);

        return Municipio::where('id_municipio', self::ID_MUNICIPIO)->firstOrFail();
    }

    /**
     * Cria uma liderança política (com registro em liderancas_politicas +
     * votacao) para compor (ou não) o capital aliado mobilizável.
     */
    private function criarLiderancaPolitica(
        Deputado $deputado,
        User $user,
        Municipio $municipio,
        string $nome,
        string $resultado,
        int $votos,
        int $sequencialCandidato,
    ): Lideranca {
        $cargo = CargoLideranca::query()->first();

        $lideranca = Lideranca::create([
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'id_municipio' => $municipio->id_municipio,
            'classificacao_id' => $cargo->classificacao_id,
            'funcao_id' => $cargo->id,
            'nome' => $nome,
            'telefone' => '11999990000',
        ]);

        $tituloEleitoral = fake()->unique()->numerify('##########');

        DB::table('liderancas_politicas')->insert([
            'lideranca_id' => $lideranca->id,
            'sequencial_candidato' => $sequencialCandidato,
            'ano' => self::ANO_LIDERANCA,
            'titulo_eleitoral' => $tituloEleitoral,
            'resultado' => $resultado,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('votacao')->insert([
            'ano' => self::ANO_LIDERANCA,
            'turno' => 1,
            'tipo_eleicao' => 'ordinaria',
            'id_eleicao' => $sequencialCandidato,
            'id_municipio' => $municipio->id_municipio,
            'cargo' => 'vereador',
            'sigla_partido' => 'AAA',
            'sequencial_candidato' => $sequencialCandidato,
            'titulo_eleitoral_candidato' => $tituloEleitoral,
            'numero_candidato' => $sequencialCandidato,
            'votos' => $votos,
            'resultado' => $resultado,
        ]);

        return $lideranca;
    }

    public function test_composicao_do_potencial_e_deterministica_e_conta_todas_as_liderancas_eleitas(): void
    {
        // Sem alinhamento, o capital mobilizável soma TODAS as lideranças
        // políticas ELEITAS (antes só as "aliadas"). O recorte que permanece é
        // is_politico + eleito.
        $deputado = $this->criarDeputado();
        $user = $this->criarUsuario($deputado);
        $municipio = $this->inserirMunicipioComBaseDoDeputado($deputado, votosDeputado: 1000);

        // Eleito com maior votação -> primeiro (votos desc).
        $liderancaMaisVotada = $this->criarLiderancaPolitica(
            $deputado, $user, $municipio, 'Vereador Top', 'eleito', 700, self::ID_MUNICIPIO + 1
        );

        // Dois eleitos empatados em votos -> desempate por id asc
        // (o primeiro criado tem id menor).
        $empateA = $this->criarLiderancaPolitica(
            $deputado, $user, $municipio, 'Vereador Empate A', 'eleito', 300, self::ID_MUNICIPIO + 2
        );
        $empateB = $this->criarLiderancaPolitica(
            $deputado, $user, $municipio, 'Vereador Empate B', 'eleito', 300, self::ID_MUNICIPIO + 3
        );

        // Não deve entrar na composição: político mas NÃO eleito.
        $this->criarLiderancaPolitica(
            $deputado, $user, $municipio, 'Vereador Nao Eleito', 'nao_eleito', 900, self::ID_MUNICIPIO + 4
        );

        // Antes do fim do alinhamento isto NÃO contava (era "oposição"); agora,
        // como político eleito, PASSA a contar e lidera a composição (900 votos).
        $liderancaExOposicao = $this->criarLiderancaPolitica(
            $deputado, $user, $municipio, 'Vereador Ex Oposicao', 'eleito', 900, self::ID_MUNICIPIO + 5
        );

        // Não deve entrar: sem registro político (is_politico = false).
        Lideranca::create([
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'id_municipio' => $municipio->id_municipio,
            'classificacao_id' => CargoLideranca::query()->first()->classificacao_id,
            'funcao_id' => CargoLideranca::query()->first()->id,
            'nome' => 'Liderança Comunitária',
            'telefone' => '11999990001',
        ]);

        $builder = $this->app->make(InsightContextBuilder::class);
        $resultado = $builder->build($municipio, $user);

        $this->assertSame('ok', $resultado['status']);
        $this->assertArrayHasKey('potencial_votos', $resultado['dossie']);

        $composicao = $resultado['dossie']['potencial_votos']['composicao'];

        $coefMin = (float) config('services.openai.transferencia_min');
        $coefMax = (float) config('services.openai.transferencia_max');

        $esperado = [
            [
                'nome' => 'Vereador Ex Oposicao',
                'cargo' => $liderancaExOposicao->funcao->nome ?? 'Sem cargo',
                'votos' => 900,
                'contribuicao_min' => (int) round($coefMin * 900),
                'contribuicao_max' => (int) round($coefMax * 900),
            ],
            [
                'nome' => 'Vereador Top',
                'cargo' => $liderancaMaisVotada->funcao->nome ?? 'Sem cargo',
                'votos' => 700,
                'contribuicao_min' => (int) round($coefMin * 700),
                'contribuicao_max' => (int) round($coefMax * 700),
            ],
            [
                'nome' => 'Vereador Empate A',
                'cargo' => $empateA->funcao->nome ?? 'Sem cargo',
                'votos' => 300,
                'contribuicao_min' => (int) round($coefMin * 300),
                'contribuicao_max' => (int) round($coefMax * 300),
            ],
            [
                'nome' => 'Vereador Empate B',
                'cargo' => $empateB->funcao->nome ?? 'Sem cargo',
                'votos' => 300,
                'contribuicao_min' => (int) round($coefMin * 300),
                'contribuicao_max' => (int) round($coefMax * 300),
            ],
        ];

        $this->assertSame($esperado, $composicao);

        // Determinismo: reconstruir o dossiê produz exatamente a mesma composição.
        $resultado2 = $builder->build($municipio, $user);
        $this->assertSame($composicao, $resultado2['dossie']['potencial_votos']['composicao']);
    }

    public function test_composicao_usa_pseudonimizacao_quando_configurada(): void
    {
        config(['services.openai.pseudonimizar' => true]);

        $deputado = $this->criarDeputado();
        $user = $this->criarUsuario($deputado);
        $municipio = $this->inserirMunicipioComBaseDoDeputado($deputado, votosDeputado: 1000);

        $lideranca = $this->criarLiderancaPolitica(
            $deputado, $user, $municipio, 'Vereador Nome Real', 'eleito', 500, self::ID_MUNICIPIO + 1
        );

        $builder = $this->app->make(InsightContextBuilder::class);
        $resultado = $builder->build($municipio, $user);

        $composicao = $resultado['dossie']['potencial_votos']['composicao'];

        $this->assertCount(1, $composicao);
        $this->assertStringNotContainsString('Nome Real', $composicao[0]['nome']);
        // Pseudonimizado: o nome real é trocado pelo cargo da liderança.
        $this->assertSame($lideranca->funcao->nome, $composicao[0]['nome']);
    }
}
