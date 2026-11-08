<?php

namespace Tests\Feature;

use App\Models\CargoLideranca;
use App\Models\Deputado;
use App\Models\Lideranca;
use App\Models\Municipio;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Tests\Concerns\CriaGabineteDeTeste;
use Tests\TestCase;

class AniversarioMunicipioControllerTest extends TestCase
{
    use CriaGabineteDeTeste;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // Isola os testes do dado real já seedado (MunicipioEmancipacaoSeeder)
        // — cada teste define explicitamente só os municípios que precisa.
        // Revertido pelo rollback da transação de teste.
        Municipio::query()->update([
            'emancipacao_dia' => null,
            'emancipacao_mes' => null,
        ]);
    }

    private function criarDeputado(string $nome): Deputado
    {
        $deputado = Deputado::create([
            'titulo_eleitoral' => fake()->unique()->numerify('##########'),
            'nome' => $nome.' '.uniqid(),
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);

        $this->criarGabineteCortesia($deputado);

        return $deputado;
    }

    private function pegarMunicipios(int $quantidade): Collection
    {
        return Municipio::query()->orderBy('id_municipio')->limit($quantidade)->get();
    }

    private function definirEmancipacao(Municipio $municipio, Carbon $data): void
    {
        Municipio::where('id_municipio', $municipio->id_municipio)->update([
            'emancipacao_dia' => $data->day,
            'emancipacao_mes' => $data->month,
        ]);
    }

    private function criarLideranca(Deputado $deputado, User $user, int $idMunicipio, string $nome): Lideranca
    {
        $cargo = CargoLideranca::query()->first();

        return Lideranca::create([
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'id_municipio' => $idMunicipio,
            'classificacao_id' => $cargo->classificacao_id,
            'funcao_id' => $cargo->id,
            'nome' => $nome,
            'telefone' => '11999990000',
            'alinhamento' => 'aliado',
        ]);
    }

    public function test_lista_ordenada_por_dias_ate_aniversario_asc(): void
    {
        $deputado = $this->criarDeputado('Deputado Aniversario Municipio');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);

        $municipios = $this->pegarMunicipios(2);
        $municipioHoje = $municipios[0];
        $municipioDaqui10Dias = $municipios[1];

        $hoje = now();
        $this->definirEmancipacao($municipioHoje, $hoje->copy());
        $this->definirEmancipacao($municipioDaqui10Dias, $hoje->copy()->addDays(10));

        $this->actingAs($user, 'sanctum');

        $response = $this->getJson('/api/me/aniversarios/municipios');

        $response->assertOk();

        $dados = collect($response->json('data'));
        $nomes = $dados->pluck('nome');

        $indiceHoje = $nomes->search($municipioHoje->nome);
        $indiceDaqui10Dias = $nomes->search($municipioDaqui10Dias->nome);

        $this->assertNotFalse($indiceHoje);
        $this->assertNotFalse($indiceDaqui10Dias);
        $this->assertLessThan($indiceDaqui10Dias, $indiceHoje);

        $itemHoje = $dados->firstWhere('nome', $municipioHoje->nome);
        $this->assertSame(0, $itemHoje['dias_ate_aniversario']);

        $response->assertJsonStructure([
            'data' => [
                '*' => [
                    'id_municipio', 'nome', 'populacao', 'emancipacao_dia', 'emancipacao_mes',
                    'proxima_data_aniversario', 'dias_ate_aniversario', 'total_liderancas',
                ],
            ],
            'links',
            'meta',
            'resumo' => ['hoje', 'este_mes', 'proximos_30_dias', 'total_considerado'],
        ]);
    }

    public function test_filtro_periodo_respeita_fronteira_estrita_no_dia_exato_do_aniversario(): void
    {
        $deputado = $this->criarDeputado('Deputado Fronteira Estrita');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);

        $municipios = $this->pegarMunicipios(1);
        $municipioHoje = $municipios[0];

        // Emancipação cai exatamente hoje: o "próximo aniversário" deve ser
        // HOJE (dias_ate_aniversario = 0), nunca somar 1 ano (o que daria
        // ~365 dias e o excluiria do filtro periodo=hoje/7_dias).
        $this->definirEmancipacao($municipioHoje, now()->copy());

        $this->actingAs($user, 'sanctum');

        $response = $this->getJson('/api/me/aniversarios/municipios?periodo=hoje');
        $response->assertOk();

        $item = collect($response->json('data'))->firstWhere('nome', $municipioHoje->nome);

        $this->assertNotNull($item, 'Município com aniversário hoje deveria aparecer no filtro periodo=hoje.');
        $this->assertSame(0, $item['dias_ate_aniversario']);

        $response7Dias = $this->getJson('/api/me/aniversarios/municipios?periodo=7_dias');
        $response7Dias->assertOk();
        $this->assertTrue(collect($response7Dias->json('data'))->pluck('nome')->contains($municipioHoje->nome));
    }

    public function test_escopo_estrategia_retorna_so_municipios_selecionados_e_todos_retorna_todos(): void
    {
        $deputado = $this->criarDeputado('Deputado Escopo Estrategia');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);

        $municipios = $this->pegarMunicipios(2);
        $municipioSelecionado = $municipios[0];
        $municipioNaoSelecionado = $municipios[1];

        $hoje = now();
        $this->definirEmancipacao($municipioSelecionado, $hoje->copy()->addDays(5));
        $this->definirEmancipacao($municipioNaoSelecionado, $hoje->copy()->addDays(15));

        $deputado->municipios()->sync([
            $municipioSelecionado->id_municipio => ['user_id' => $user->id],
        ]);

        $this->actingAs($user, 'sanctum');

        $responseEstrategia = $this->getJson('/api/me/aniversarios/municipios?escopo=estrategia');
        $responseEstrategia->assertOk();
        $nomesEstrategia = collect($responseEstrategia->json('data'))->pluck('nome');

        $this->assertTrue($nomesEstrategia->contains($municipioSelecionado->nome));
        $this->assertFalse($nomesEstrategia->contains($municipioNaoSelecionado->nome));

        $responseTodos = $this->getJson('/api/me/aniversarios/municipios?escopo=todos');
        $responseTodos->assertOk();
        $nomesTodos = collect($responseTodos->json('data'))->pluck('nome');

        $this->assertTrue($nomesTodos->contains($municipioSelecionado->nome));
        $this->assertTrue($nomesTodos->contains($municipioNaoSelecionado->nome));

        $responseSemEscopo = $this->getJson('/api/me/aniversarios/municipios');
        $responseSemEscopo->assertOk();
        $nomesSemEscopo = collect($responseSemEscopo->json('data'))->pluck('nome');

        $this->assertTrue($nomesSemEscopo->contains($municipioSelecionado->nome));
        $this->assertTrue($nomesSemEscopo->contains($municipioNaoSelecionado->nome));
    }

    public function test_total_liderancas_e_isolado_por_deputado(): void
    {
        $deputado = $this->criarDeputado('Deputado Isolamento Liderancas');
        $outroDeputado = $this->criarDeputado('Outro Deputado Isolamento Liderancas');

        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $outroUser = User::factory()->create(['deputado_id' => $outroDeputado->id, 'ativo' => true]);

        $municipios = $this->pegarMunicipios(1);
        $municipio = $municipios[0];

        $this->definirEmancipacao($municipio, now()->copy()->addDays(3));

        // Uma liderança do próprio deputado e uma de outro deputado no MESMO
        // município — total_liderancas não pode vazar a do outro gabinete.
        $this->criarLideranca($deputado, $user, $municipio->id_municipio, 'Lideranca Propria');
        $this->criarLideranca($outroDeputado, $outroUser, $municipio->id_municipio, 'Lideranca Alheia');

        $this->actingAs($user, 'sanctum');

        $response = $this->getJson('/api/me/aniversarios/municipios');
        $response->assertOk();

        $item = collect($response->json('data'))->firstWhere('nome', $municipio->nome);

        $this->assertNotNull($item);
        $this->assertSame(1, $item['total_liderancas']);
    }

    public function test_municipio_sem_data_de_emancipacao_nao_aparece(): void
    {
        $deputado = $this->criarDeputado('Deputado Sem Emancipacao');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);

        $municipios = $this->pegarMunicipios(2);
        $municipioComData = $municipios[0];
        $municipioSemData = $municipios[1];

        $this->definirEmancipacao($municipioComData, now()->copy()->addDays(1));
        // $municipioSemData fica com emancipacao_dia/mes null (default do setUp).

        $this->actingAs($user, 'sanctum');

        $response = $this->getJson('/api/me/aniversarios/municipios');
        $response->assertOk();

        $nomes = collect($response->json('data'))->pluck('nome');

        $this->assertTrue($nomes->contains($municipioComData->nome));
        $this->assertFalse($nomes->contains($municipioSemData->nome));
    }

    public function test_resumo_nao_muda_com_filtro_de_periodo_aplicado(): void
    {
        $deputado = $this->criarDeputado('Deputado Resumo Municipio Fixo');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);

        $municipios = $this->pegarMunicipios(3);
        $hoje = now();

        $this->definirEmancipacao($municipios[0], $hoje->copy());
        $this->definirEmancipacao($municipios[1], $hoje->copy()->addDays(5));
        $this->definirEmancipacao($municipios[2], $hoje->copy()->addDays(100));

        $this->actingAs($user, 'sanctum');

        $semPeriodo = $this->getJson('/api/me/aniversarios/municipios');
        $semPeriodo->assertOk();
        $resumoSemPeriodo = $semPeriodo->json('resumo');

        $comPeriodoHoje = $this->getJson('/api/me/aniversarios/municipios?periodo=hoje');
        $comPeriodoHoje->assertOk();
        $resumoComPeriodoHoje = $comPeriodoHoje->json('resumo');

        $comPeriodo30Dias = $this->getJson('/api/me/aniversarios/municipios?periodo=30_dias');
        $comPeriodo30Dias->assertOk();
        $resumoComPeriodo30Dias = $comPeriodo30Dias->json('resumo');

        $this->assertSame($resumoSemPeriodo, $resumoComPeriodoHoje);
        $this->assertSame($resumoSemPeriodo, $resumoComPeriodo30Dias);
    }
}
