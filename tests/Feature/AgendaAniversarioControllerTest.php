<?php

namespace Tests\Feature;

use App\Models\CargoLideranca;
use App\Models\Deputado;
use App\Models\Lideranca;
use App\Models\Municipio;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\CriaGabineteDeTeste;
use Tests\TestCase;

class AgendaAniversarioControllerTest extends TestCase
{
    use CriaGabineteDeTeste;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // Isola do dado real seedado (MunicipioEmancipacaoSeeder): cada teste
        // define só os municípios que precisa. Revertido pelo rollback da
        // transação de teste.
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

    private function criarLideranca(Deputado $deputado, User $user, int $idMunicipio, string $nome, ?string $dataNascimento): Lideranca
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
            'data_nascimento' => $dataNascimento,
            'alinhamento' => 'aliado',
        ]);
    }

    private function definirEmancipacao(Municipio $municipio, Carbon $data): void
    {
        Municipio::where('id_municipio', $municipio->id_municipio)->update([
            'emancipacao_dia' => $data->day,
            'emancipacao_mes' => $data->month,
        ]);
    }

    public function test_retorna_aniversarios_de_liderancas_e_municipios_na_janela(): void
    {
        $deputado = $this->criarDeputado('Deputado Agenda Aniv');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);

        $municipio = Municipio::query()->orderBy('id_municipio')->first();

        // Liderança faz aniversário em 10/03 (nasceu em 1984).
        $this->criarLideranca($deputado, $user, $municipio->id_municipio, 'Fulano', '1984-03-10');

        // Município: emancipação em 15/03; selecionado no user_municipios.
        $this->definirEmancipacao($municipio, Carbon::create(2000, 3, 15));
        $deputado->municipios()->sync([
            $municipio->id_municipio => ['user_id' => $user->id],
        ]);

        $this->actingAs($user, 'sanctum');

        $response = $this->getJson('/api/me/agenda/aniversarios?de=2027-03-01&ate=2027-03-31');
        $response->assertOk();

        $eventos = collect($response->json('data'));

        $lideranca = $eventos->firstWhere('tipo', 'aniversario_lideranca');
        $this->assertNotNull($lideranca);
        $this->assertSame('2027-03-10', $lideranca['data']);
        $this->assertSame("aniv-lideranca-{$lideranca['lideranca']['id']}-2027-03-10", $lideranca['id']);
        $this->assertFalse($lideranca['editavel']);
        $this->assertSame(43, $lideranca['anos']); // 2027 - 1984

        $municipioEvento = $eventos->firstWhere('tipo', 'aniversario_municipio');
        $this->assertNotNull($municipioEvento);
        $this->assertSame('2027-03-15', $municipioEvento['data']);
        $this->assertSame("aniv-municipio-{$municipio->id_municipio}-2027-03-15", $municipioEvento['id']);
        $this->assertFalse($municipioEvento['editavel']);
    }

    public function test_municipio_fora_de_user_municipios_nao_aparece(): void
    {
        $deputado = $this->criarDeputado('Deputado Escopo Municipio');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);

        $municipios = Municipio::query()->orderBy('id_municipio')->limit(2)->get();
        $selecionado = $municipios[0];
        $naoSelecionado = $municipios[1];

        $this->definirEmancipacao($selecionado, Carbon::create(2000, 5, 10));
        $this->definirEmancipacao($naoSelecionado, Carbon::create(2000, 5, 20));

        $deputado->municipios()->sync([
            $selecionado->id_municipio => ['user_id' => $user->id],
        ]);

        $this->actingAs($user, 'sanctum');

        $response = $this->getJson('/api/me/agenda/aniversarios?de=2027-05-01&ate=2027-05-31');
        $response->assertOk();

        $ids = collect($response->json('data'))->pluck('municipio.id_municipio')->filter();

        $this->assertTrue($ids->contains($selecionado->id_municipio));
        $this->assertFalse($ids->contains($naoSelecionado->id_municipio));
    }

    public function test_nao_vaza_liderancas_de_outro_deputado(): void
    {
        $deputado = $this->criarDeputado('Deputado Dono');
        $outroDeputado = $this->criarDeputado('Outro Deputado');

        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $outroUser = User::factory()->create(['deputado_id' => $outroDeputado->id, 'ativo' => true]);

        $municipio = Municipio::query()->orderBy('id_municipio')->first();

        $this->criarLideranca($deputado, $user, $municipio->id_municipio, 'Minha Lideranca', '1990-07-04');
        $this->criarLideranca($outroDeputado, $outroUser, $municipio->id_municipio, 'Lideranca Alheia', '1990-07-04');

        $this->actingAs($user, 'sanctum');

        $response = $this->getJson('/api/me/agenda/aniversarios?de=2027-07-01&ate=2027-07-31');
        $response->assertOk();

        $titulos = collect($response->json('data'))->pluck('titulo');

        $this->assertTrue($titulos->contains('Aniversário de Minha Lideranca'));
        $this->assertFalse($titulos->contains('Aniversário de Lideranca Alheia'));
    }

    public function test_janela_que_cruza_a_virada_de_ano_gera_ocorrencias_dos_dois_anos(): void
    {
        $deputado = $this->criarDeputado('Deputado Virada Ano');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);

        $municipio = Municipio::query()->orderBy('id_municipio')->first();

        // Aniversário em 10/01 — janela 2026-12-20 .. 2027-01-31 cobre 2027.
        $this->criarLideranca($deputado, $user, $municipio->id_municipio, 'Ano Novo', '1980-01-10');

        $this->actingAs($user, 'sanctum');

        $response = $this->getJson('/api/me/agenda/aniversarios?de=2026-12-20&ate=2027-01-31');
        $response->assertOk();

        $datas = collect($response->json('data'))->pluck('data');
        $this->assertTrue($datas->contains('2027-01-10'));
    }

    public function test_rejeita_janela_maior_que_o_teto(): void
    {
        $deputado = $this->criarDeputado('Deputado Janela Grande');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);

        $this->actingAs($user, 'sanctum');

        $response = $this->getJson('/api/me/agenda/aniversarios?de=2027-01-01&ate=2028-12-31');
        $response->assertStatus(422);
        $response->assertJsonValidationErrors('ate');
    }

    public function test_exige_parametros_de_e_ate(): void
    {
        $deputado = $this->criarDeputado('Deputado Sem Params');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);

        $this->actingAs($user, 'sanctum');

        $response = $this->getJson('/api/me/agenda/aniversarios');
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['de', 'ate']);
    }
}
