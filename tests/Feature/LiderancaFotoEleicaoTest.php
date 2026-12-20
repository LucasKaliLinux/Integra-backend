<?php

namespace Tests\Feature;

use App\Models\CargoLideranca;
use App\Models\ClassificacaoLideranca;
use App\Models\Deputado;
use App\Models\Lideranca;
use App\Models\Municipio;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CriaGabineteDeTeste;
use Tests\TestCase;

class LiderancaFotoEleicaoTest extends TestCase
{
    use CriaGabineteDeTeste;
    use DatabaseTransactions;

    private Deputado $deputado;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'cabinet', 'guard_name' => 'web']);

        $this->deputado = $this->criarDeputado();
        $this->criarGabineteCortesia($this->deputado);

        $this->user = User::factory()->create([
            'deputado_id' => $this->deputado->id,
            'ativo' => true,
        ]);
        $this->user->assignRole('cabinet');

        Sanctum::actingAs($this->user);
    }

    // ---------------------------------------------------------------- FOTO

    public function test_upload_foto_salva_normalizada_e_resource_expoe_foto_url(): void
    {
        Storage::fake('local');

        $lideranca = $this->criarLiderancaManual($this->deputado);

        $response = $this->postJson("/api/liderancas/{$lideranca->id}/foto", [
            'foto' => UploadedFile::fake()->image('retrato.jpg', 800, 500),
        ]);

        $response->assertOk();
        $this->assertNotNull($response->json('data.foto_url'));
        $this->assertStringContainsString("/liderancas/{$lideranca->id}/foto", $response->json('data.foto_url'));

        $lideranca->refresh();
        $this->assertNotNull($lideranca->foto_path);
        Storage::disk('local')->assertExists($lideranca->foto_path);
    }

    public function test_foto_serving_autorizado_retorna_jpeg(): void
    {
        Storage::fake('local');
        $lideranca = $this->criarLiderancaManual($this->deputado);

        $this->postJson("/api/liderancas/{$lideranca->id}/foto", [
            'foto' => UploadedFile::fake()->image('retrato.png', 400, 400),
        ])->assertOk();

        $response = $this->get("/api/liderancas/{$lideranca->id}/foto");

        $response->assertOk();
        $response->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_delete_foto_remove_arquivo_e_zera_foto_url(): void
    {
        Storage::fake('local');
        $lideranca = $this->criarLiderancaManual($this->deputado);

        $this->postJson("/api/liderancas/{$lideranca->id}/foto", [
            'foto' => UploadedFile::fake()->image('retrato.jpg', 400, 400),
        ])->assertOk();

        $lideranca->refresh();
        $path = $lideranca->foto_path;

        $this->deleteJson("/api/liderancas/{$lideranca->id}/foto")->assertOk();

        $lideranca->refresh();
        $this->assertNull($lideranca->foto_path);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_upload_rejeita_arquivo_que_nao_e_imagem(): void
    {
        Storage::fake('local');
        $lideranca = $this->criarLiderancaManual($this->deputado);

        $response = $this->postJson("/api/liderancas/{$lideranca->id}/foto", [
            'foto' => UploadedFile::fake()->create('documento.pdf', 100, 'application/pdf'),
        ]);

        $response->assertStatus(422);
    }

    public function test_foto_e_editavel_em_lideranca_politica(): void
    {
        Storage::fake('local');
        $lideranca = $this->criarLiderancaPolitica($this->deputado);

        // Mesmo sendo política (dados do TSE travados no update), a foto sobe.
        $this->postJson("/api/liderancas/{$lideranca->id}/foto", [
            'foto' => UploadedFile::fake()->image('candidato.jpg', 400, 400),
        ])->assertOk();

        $lideranca->refresh();
        $this->assertNotNull($lideranca->foto_path);
    }

    public function test_upload_negado_para_lideranca_de_outro_deputado(): void
    {
        Storage::fake('local');

        $outroDeputado = $this->criarDeputado();
        $liderancaAlheia = $this->criarLiderancaManual($outroDeputado);

        $response = $this->postJson("/api/liderancas/{$liderancaAlheia->id}/foto", [
            'foto' => UploadedFile::fake()->image('retrato.jpg', 400, 400),
        ]);

        // Escopo por deputado_id: a liderança "não existe" para este usuário.
        $response->assertStatus(404);
    }

    public function test_serving_negado_para_lideranca_de_outro_deputado(): void
    {
        Storage::fake('local');

        $outroDeputado = $this->criarDeputado();
        $liderancaAlheia = $this->criarLiderancaManual($outroDeputado);

        $this->get("/api/liderancas/{$liderancaAlheia->id}/foto")->assertStatus(404);
    }

    // ------------------------------------------------------------- ELEICAO

    public function test_show_de_lideranca_politica_inclui_bloco_eleicao(): void
    {
        $lideranca = $this->criarLiderancaPolitica($this->deputado);

        $response = $this->getJson("/api/liderancas/{$lideranca->id}");

        $response->assertOk();
        $response->assertJsonPath('data.eleicao.ano', 2024);
        $response->assertJsonPath('data.eleicao.partido', 'ZZZ');
        $response->assertJsonPath('data.eleicao.nome_urna', 'candidato teste');
        $response->assertJsonPath('data.eleicao.votos', 1234);
        $response->assertJsonPath('data.eleicao.resultado', 'eleito');
    }

    public function test_show_de_lideranca_manual_tem_eleicao_null(): void
    {
        $lideranca = $this->criarLiderancaManual($this->deputado);

        $response = $this->getJson("/api/liderancas/{$lideranca->id}");

        $response->assertOk();
        $response->assertJsonPath('data.eleicao', null);
    }

    // ------------------------------------------------------------- HELPERS

    private function criarDeputado(): Deputado
    {
        return Deputado::create([
            'titulo_eleitoral' => fake()->unique()->numerify('############'),
            'nome' => 'Deputado Foto Test '.uniqid(),
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);
    }

    private function municipioTeste(): Municipio
    {
        return Municipio::firstOrFail();
    }

    private function classificacaoManual(): ClassificacaoLideranca
    {
        return ClassificacaoLideranca::firstOrCreate(
            ['slug' => 'comunitaria-teste'],
            ['nome' => 'Comunitária Teste']
        );
    }

    private function classificacaoPolitica(): ClassificacaoLideranca
    {
        return ClassificacaoLideranca::firstOrCreate(
            ['slug' => 'politica'],
            ['nome' => 'Política']
        );
    }

    private function criarLiderancaManual(Deputado $deputado): Lideranca
    {
        $classificacao = $this->classificacaoManual();
        $cargo = CargoLideranca::firstOrCreate(
            ['slug' => 'lider-comunitario-teste'],
            ['nome' => 'Líder Comunitário Teste', 'classificacao_id' => $classificacao->id]
        );

        return Lideranca::create([
            'deputado_id' => $deputado->id,
            'user_id' => $this->user->id,
            'id_municipio' => $this->municipioTeste()->id_municipio,
            'classificacao_id' => $classificacao->id,
            'funcao_id' => $cargo->id,
            'nome' => 'Liderança Manual '.uniqid(),
        ]);
    }

    private function criarLiderancaPolitica(Deputado $deputado): Lideranca
    {
        $classificacao = $this->classificacaoPolitica();
        $cargo = CargoLideranca::firstOrCreate(
            ['slug' => 'vereador'],
            ['nome' => 'Vereador', 'classificacao_id' => $classificacao->id]
        );

        // Sequencial/ano/eleicao fictícios e improváveis de colidir com dados reais.
        $sequencial = 97000000000 + random_int(1, 999999);
        $ano = 2024;
        $idEleicao = 999001;

        $lideranca = Lideranca::create([
            'deputado_id' => $deputado->id,
            'user_id' => $this->user->id,
            'id_municipio' => $this->municipioTeste()->id_municipio,
            'classificacao_id' => $classificacao->id,
            'funcao_id' => $cargo->id,
            'nome' => 'Candidato Teste '.uniqid(),
        ]);

        DB::table('liderancas_politicas')->insert([
            'lideranca_id' => $lideranca->id,
            'sequencial_candidato' => $sequencial,
            'ano' => $ano,
            'titulo_eleitoral' => '000111222333',
            'resultado' => 'eleito',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('candidaturas')->insert([
            'ano' => $ano,
            'id_eleicao' => $idEleicao,
            'id_municipio' => $this->municipioTeste()->id_municipio,
            'sequencial' => (string) $sequencial,
            'numero' => 11111,
            'titulo_eleitoral' => '000111222333',
            'nome' => 'candidato teste completo',
            'nome_urna' => 'candidato teste',
            'sigla_partido' => 'ZZZ',
            'cargo' => 'vereador',
            'situacao' => 'deferido',
            'data_nascimento' => '1980-01-01',
            'genero' => 'masculino',
            'sigla_uf' => 'BA',
        ]);

        DB::table('votacao')->insert([
            'ano' => $ano,
            'turno' => 1,
            'tipo_eleicao' => 'eleicao ordinaria',
            'id_eleicao' => $idEleicao,
            'id_municipio' => $this->municipioTeste()->id_municipio,
            'cargo' => 'vereador',
            'sigla_partido' => 'ZZZ',
            'sequencial_candidato' => $sequencial,
            'titulo_eleitoral_candidato' => '000111222333',
            'numero_candidato' => 11111,
            'votos' => 1234,
            'resultado' => 'eleito por qp',
        ]);

        return $lideranca;
    }
}
