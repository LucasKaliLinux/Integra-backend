<?php

namespace Tests\Feature;

use App\Models\CargoLideranca;
use App\Models\ClassificacaoLideranca;
use App\Models\Deputado;
use App\Models\Lideranca;
use App\Models\Municipio;
use App\Models\User;
use App\Services\Tse\TseFotoImportService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CriaGabineteDeTeste;
use Tests\TestCase;
use ZipArchive;

/**
 * Store GLOBAL de fotos de candidatos (candidato_fotos) + herança por referência
 * na Lideranca política + listagem 2024 + endpoint de streaming.
 */
class CandidatoFotoTest extends TestCase
{
    use CriaGabineteDeTeste;
    use DatabaseTransactions;

    private const ANO = 2024;

    private Deputado $deputado;

    private User $user;

    private string $tmpDir;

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

        $this->tmpDir = sys_get_temp_dir().'/candidato_foto_'.uniqid();
        mkdir($this->tmpDir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->tmpDir.'/*') ?: []);
        @rmdir($this->tmpDir);

        parent::tearDown();
    }

    // ------------------------------------------------------------- IMPORT

    public function test_import_popula_candidato_fotos_normalizando_zeros_a_esquerda(): void
    {
        Storage::fake('local');

        // Nome de arquivo com ZEROS À ESQUERDA no sequencial. O serviço normaliza
        // via ltrim('0') para casar com o INT que `votacao` emite (sem zeros).
        $zip = $this->criarZip(['FBA050002272495_div.jpg' => $this->jpegBinario()]);

        $resumo = app(TseFotoImportService::class)->importar($zip, self::ANO, false);

        $this->assertSame(1, $resumo['fotos_gravadas']);
        $this->assertSame(0, $resumo['puladas_ja_existia']);

        // Persistido como INT normalizado (50002272495), não 050002272495.
        $this->assertDatabaseHas('candidato_fotos', [
            'ano' => self::ANO,
            'sequencial_candidato' => 50002272495,
        ]);

        $registro = DB::table('candidato_fotos')
            ->where('ano', self::ANO)
            ->where('sequencial_candidato', 50002272495)
            ->first();

        $this->assertNotNull($registro);
        Storage::disk('local')->assertExists($registro->foto_path);
        $this->assertStringContainsString('candidatos/fotos/'.self::ANO.'/50002272495.jpg', $registro->foto_path);
    }

    public function test_reimport_e_idempotente(): void
    {
        Storage::fake('local');

        $zip = $this->criarZip(['FBA050002272495_div.jpg' => $this->jpegBinario()]);
        $service = app(TseFotoImportService::class);

        $primeiro = $service->importar($zip, self::ANO, false);
        $this->assertSame(1, $primeiro['fotos_gravadas']);

        $segundo = $service->importar($zip, self::ANO, false);
        $this->assertSame(0, $segundo['fotos_gravadas']);
        $this->assertSame(1, $segundo['puladas_ja_existia']);

        $this->assertSame(1, DB::table('candidato_fotos')->where('ano', self::ANO)->where('sequencial_candidato', 50002272495)->count());
    }

    public function test_import_pula_entrada_grande_demais_sem_abortar_o_lote(): void
    {
        Storage::fake('local');

        // Entrada "zip bomb": 11MB descomprimidos (> teto de 10MB), altamente
        // compressível. Deve ser pulada ANTES de ler/rasterizar.
        $bomba = str_repeat("\0", 11 * 1024 * 1024);

        $zip = $this->criarZip([
            'FBA050002299999_div.jpg' => $bomba,                  // grande demais → pulada
            'FBA050002272495_div.jpg' => $this->jpegBinario(),    // válida → gravada
        ]);

        $resumo = app(TseFotoImportService::class)->importar($zip, self::ANO, false);

        // Lote não aborta: a válida entra, a grande é contabilizada à parte.
        $this->assertSame(1, $resumo['fotos_gravadas']);
        $this->assertSame(1, $resumo['puladas_grandes']);

        $this->assertDatabaseHas('candidato_fotos', [
            'ano' => self::ANO,
            'sequencial_candidato' => 50002272495,
        ]);
        $this->assertDatabaseMissing('candidato_fotos', [
            'ano' => self::ANO,
            'sequencial_candidato' => 50002299999,
        ]);
    }

    public function test_import_nao_toca_na_tabela_liderancas(): void
    {
        Storage::fake('local');

        $lideranca = $this->criarLiderancaPolitica(50002272495);
        $this->assertNull($lideranca->foto_path);

        $zip = $this->criarZip(['FBA050002272495_div.jpg' => $this->jpegBinario()]);
        app(TseFotoImportService::class)->importar($zip, self::ANO, true);

        // O import global NÃO escreve foto_path na liderança (herança por referência).
        $lideranca->refresh();
        $this->assertNull($lideranca->foto_path);
    }

    // ------------------------------------------- HERANÇA POR REFERÊNCIA (LiderancaResource)

    public function test_foto_url_da_lideranca_politica_cai_no_candidato_global(): void
    {
        Storage::fake('local');

        $seq = 50002272495;
        $lideranca = $this->criarLiderancaPolitica($seq);
        $this->semearFotoCandidato($seq);

        $response = $this->getJson("/api/liderancas/{$lideranca->id}");

        $response->assertOk();
        $this->assertSame(
            "/me/estrategia/lideranca/foto/{$seq}?ano=".self::ANO,
            $response->json('data.foto_url')
        );
    }

    public function test_foto_propria_sobrescreve_heranca_do_candidato(): void
    {
        Storage::fake('local');

        $seq = 50002272495;
        $lideranca = $this->criarLiderancaPolitica($seq);
        $this->semearFotoCandidato($seq);

        // Upload manual: vira override.
        $this->postJson("/api/liderancas/{$lideranca->id}/foto", [
            'foto' => UploadedFile::fake()->image('retrato.jpg', 400, 400),
        ])->assertOk();

        $response = $this->getJson("/api/liderancas/{$lideranca->id}");

        $response->assertOk();
        $this->assertStringContainsString("/liderancas/{$lideranca->id}/foto", $response->json('data.foto_url'));
        $this->assertStringNotContainsString('/me/estrategia/lideranca/foto/', $response->json('data.foto_url'));
    }

    public function test_foto_url_null_sem_foto_propria_nem_candidato(): void
    {
        Storage::fake('local');

        $lideranca = $this->criarLiderancaPolitica(50002272495);
        // Sem candidato_foto semeada.

        $response = $this->getJson("/api/liderancas/{$lideranca->id}");

        $response->assertOk();
        $this->assertNull($response->json('data.foto_url'));
    }

    // ---------------------------------------------- LISTAGEM 2024

    public function test_listagem_2024_expoe_foto_url_do_candidato(): void
    {
        Storage::fake('local');
        Cache::flush();

        $muni = (int) Municipio::value('id_municipio');
        $seq = 88000000777;

        // Isola o município: remove eventuais votações 2024 (rollback pela transação)
        // e insere um vereador único com foto global semeada.
        DB::table('votacao')->where('id_municipio', $muni)->where('ano', self::ANO)->delete();
        $this->inserirCandidatoVotavel($muni, $seq);
        $this->semearFotoCandidato($seq);

        $response = $this->getJson("/api/me/estrategia/lideranca/{$muni}");

        $response->assertOk();

        $vereadores = collect($response->json('vereadores.data'));
        $linha = $vereadores->firstWhere('sequencial_candidato', $seq);

        $this->assertNotNull($linha, 'Candidato inserido não apareceu na listagem.');
        $this->assertSame("/me/estrategia/lideranca/foto/{$seq}?ano=".self::ANO, $linha['foto_url']);
    }

    // ---------------------------------------------- STREAMING

    public function test_endpoint_streaming_devolve_a_imagem(): void
    {
        Storage::fake('local');

        $seq = 50002272495;
        $this->semearFotoCandidato($seq);

        $response = $this->get("/api/me/estrategia/lideranca/foto/{$seq}?ano=".self::ANO);

        $response->assertOk();
        $response->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_endpoint_streaming_404_quando_nao_existe(): void
    {
        Storage::fake('local');

        $this->get('/api/me/estrategia/lideranca/foto/99999999999?ano='.self::ANO)
            ->assertStatus(404);
    }

    public function test_endpoint_streaming_404_para_sequencial_nao_inteiro(): void
    {
        Storage::fake('local');

        $this->get('/api/me/estrategia/lideranca/foto/abc')->assertStatus(404);
    }

    // ------------------------------------------------------------- HELPERS

    private function jpegBinario(): string
    {
        $img = imagecreatetruecolor(12, 12);
        ob_start();
        imagejpeg($img);
        $bin = (string) ob_get_clean();
        imagedestroy($img);

        return $bin;
    }

    /**
     * @param  array<string,string>  $arquivos  nome => binário
     */
    private function criarZip(array $arquivos): string
    {
        $path = $this->tmpDir.'/fotos_'.uniqid().'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        foreach ($arquivos as $nome => $bin) {
            $zip->addFromString($nome, $bin);
        }
        $zip->close();

        return $path;
    }

    private function semearFotoCandidato(int $sequencial): void
    {
        $path = 'candidatos/fotos/'.self::ANO.'/'.$sequencial.'.jpg';
        Storage::disk('local')->put($path, $this->jpegBinario());

        DB::table('candidato_fotos')->updateOrInsert(
            ['ano' => self::ANO, 'sequencial_candidato' => $sequencial],
            ['foto_path' => $path, 'created_at' => now(), 'updated_at' => now()],
        );
    }

    private function criarDeputado(): Deputado
    {
        return Deputado::create([
            'titulo_eleitoral' => fake()->unique()->numerify('############'),
            'nome' => 'Deputado CandFoto '.uniqid(),
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);
    }

    private function criarLiderancaPolitica(int $sequencial): Lideranca
    {
        $classificacao = ClassificacaoLideranca::firstOrCreate(
            ['slug' => 'politica'],
            ['nome' => 'Política']
        );
        $cargo = CargoLideranca::firstOrCreate(
            ['slug' => 'vereador'],
            ['nome' => 'Vereador', 'classificacao_id' => $classificacao->id]
        );

        $lideranca = Lideranca::create([
            'deputado_id' => $this->deputado->id,
            'user_id' => $this->user->id,
            'id_municipio' => (int) Municipio::value('id_municipio'),
            'classificacao_id' => $classificacao->id,
            'funcao_id' => $cargo->id,
            'nome' => 'Candidato Teste '.uniqid(),
        ]);

        DB::table('liderancas_politicas')->insert([
            'lideranca_id' => $lideranca->id,
            'sequencial_candidato' => $sequencial,
            'ano' => self::ANO,
            'titulo_eleitoral' => '000111222333',
            'resultado' => 'eleito',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $lideranca;
    }

    private function inserirCandidatoVotavel(int $muni, int $sequencial): void
    {
        $idEleicao = 999002;
        $titulo = 'T'.$sequencial;

        DB::table('candidaturas')->insert([
            'ano' => self::ANO,
            'id_eleicao' => $idEleicao,
            'id_municipio' => $muni,
            'sequencial' => (string) $sequencial,
            'numero' => 22222,
            'titulo_eleitoral' => $titulo,
            'nome' => 'candidato listagem completo',
            'nome_urna' => 'candidato listagem',
            'sigla_partido' => 'ZZZ',
            'cargo' => 'vereador',
            'situacao' => 'deferido',
            'data_nascimento' => '1980-01-01',
            'genero' => 'masculino',
            'sigla_uf' => 'BA',
        ]);

        DB::table('votacao')->insert([
            'ano' => self::ANO,
            'turno' => 1,
            'tipo_eleicao' => 'eleicao ordinaria',
            'id_eleicao' => $idEleicao,
            'id_municipio' => $muni,
            'cargo' => 'vereador',
            'sigla_partido' => 'ZZZ',
            'sequencial_candidato' => $sequencial,
            'titulo_eleitoral_candidato' => $titulo,
            'numero_candidato' => 22222,
            'votos' => 999999,
            'resultado' => 'eleito por qp',
        ]);
    }
}
