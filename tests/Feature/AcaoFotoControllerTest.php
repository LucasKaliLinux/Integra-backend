<?php

namespace Tests\Feature;

use App\Models\Acao;
use App\Models\AcaoFoto;
use App\Models\CargoLideranca;
use App\Models\CategoriaInvestimento;
use App\Models\Deputado;
use App\Models\Lideranca;
use App\Models\Municipio;
use App\Models\OrgaoGoverno;
use App\Models\StatusAcao;
use App\Models\TipoAcao;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CriaGabineteDeTeste;
use Tests\TestCase;

class AcaoFotoControllerTest extends TestCase
{
    use CriaGabineteDeTeste;
    use DatabaseTransactions;

    private Deputado $deputado;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->deputado = $this->criarDeputado();
        $this->criarGabineteCortesia($this->deputado);

        $this->user = User::factory()->create([
            'deputado_id' => $this->deputado->id,
            'ativo' => true,
        ]);
        $this->user->assignRole('admin');

        Sanctum::actingAs($this->user);
    }

    // ------------------------------------------------------------- UPLOAD

    public function test_upload_multiplo_atomico_salva_fotos_legendas_e_datas(): void
    {
        Storage::fake('local');
        $acao = $this->criarAcao($this->deputado, $this->user);

        $response = $this->postJson("/api/acoes/{$acao->id}/fotos", [
            'fotos' => [
                UploadedFile::fake()->image('a.jpg', 800, 600),
                UploadedFile::fake()->image('b.png', 500, 500),
            ],
            'legendas' => ['Entrega da obra', 'Visita técnica'],
            'datas' => ['2027-03-15', '2027-03-16'],
        ]);

        $response->assertOk();
        $response->assertJsonCount(2, 'data');
        $response->assertJsonPath('message', 'Fotos enviadas com sucesso.');
        $this->assertNotNull($response->json('data.0.url'));
        $this->assertStringContainsString('trabalho/fotos', $response->json('data.0.url'));
        $this->assertSame(['id', 'nome'], array_keys($response->json('data.0.autor')));

        // Legenda/data gravadas por índice e data exposta formatada d/m/Y.
        $response->assertJsonPath('data.0.legenda', 'Entrega da obra');
        $response->assertJsonPath('data.0.data', '15/03/2027');

        $this->assertSame(2, $acao->fotos()->count());

        // Query direta (sem o escopo de ordenação por data da relação fotos()).
        $primeira = AcaoFoto::where('acao_id', $acao->id)->orderBy('id')->first();
        $this->assertSame('Entrega da obra', $primeira->legenda);
        $this->assertSame('2027-03-15', $primeira->data->format('Y-m-d'));

        foreach (AcaoFoto::where('acao_id', $acao->id)->pluck('foto_path') as $path) {
            Storage::disk('local')->assertExists($path);
            $this->assertStringStartsWith('acoes/fotos/', $path);
        }
    }

    public function test_upload_rejeita_datas_desalinhadas(): void
    {
        Storage::fake('local');
        $acao = $this->criarAcao($this->deputado, $this->user);

        // 2 fotos, 1 data → 422, nada gravado.
        $this->postJson("/api/acoes/{$acao->id}/fotos", [
            'fotos' => [
                UploadedFile::fake()->image('a.jpg', 400, 400),
                UploadedFile::fake()->image('b.jpg', 400, 400),
            ],
            'datas' => ['2027-03-15'],
        ])->assertStatus(422)->assertJsonValidationErrors('datas');

        $this->assertSame(0, $acao->fotos()->count());
    }

    public function test_upload_exige_data_em_cada_foto(): void
    {
        Storage::fake('local');
        $acao = $this->criarAcao($this->deputado, $this->user);

        // data vazia em uma das posições → datas.* required.
        $this->postJson("/api/acoes/{$acao->id}/fotos", [
            'fotos' => [
                UploadedFile::fake()->image('a.jpg', 400, 400),
                UploadedFile::fake()->image('b.jpg', 400, 400),
            ],
            'datas' => ['2027-03-15', ''],
        ])->assertStatus(422)->assertJsonValidationErrors('datas.1');

        // datas ausente por completo → required.
        $this->postJson("/api/acoes/{$acao->id}/fotos", [
            'fotos' => [UploadedFile::fake()->image('a.jpg', 400, 400)],
        ])->assertStatus(422)->assertJsonValidationErrors('datas');

        $this->assertSame(0, $acao->fotos()->count());
    }

    public function test_upload_rejeita_chaves_de_datas_nao_sequenciais(): void
    {
        Storage::fake('local');
        $acao = $this->criarAcao($this->deputado, $this->user);

        // 3 fotos e 3 datas (contagem bate!), mas chaveadas 0,2,3 em vez de 0,1,2.
        // A checagem de contagem passaria; array_keys === range(0,2) pega o buraco.
        $this->postJson("/api/acoes/{$acao->id}/fotos", [
            'fotos' => [
                UploadedFile::fake()->image('a.jpg', 400, 400),
                UploadedFile::fake()->image('b.jpg', 400, 400),
                UploadedFile::fake()->image('c.jpg', 400, 400),
            ],
            'datas' => [0 => '2027-03-15', 2 => '2027-03-16', 3 => '2027-03-17'],
        ])->assertStatus(422)->assertJsonValidationErrors('datas');

        $this->assertSame(0, $acao->fotos()->count());
    }

    public function test_upload_rejeita_nao_imagem_e_nada_e_gravado(): void
    {
        Storage::fake('local');
        $acao = $this->criarAcao($this->deputado, $this->user);

        $response = $this->postJson("/api/acoes/{$acao->id}/fotos", [
            'fotos' => [
                UploadedFile::fake()->image('ok.jpg', 400, 400),
                UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf'),
            ],
            'datas' => ['2027-03-15', '2027-03-16'],
        ]);

        $response->assertStatus(422);
        // Atomicidade: nenhuma linha/arquivo gravados.
        $this->assertSame(0, $acao->fotos()->count());
    }

    public function test_upload_respeita_teto_de_30_por_acao(): void
    {
        Storage::fake('local');
        $acao = $this->criarAcao($this->deputado, $this->user);

        // Pré-popula 30 fotos (apenas linhas; o teto conta registros).
        for ($i = 0; $i < 30; $i++) {
            $foto = new AcaoFoto;
            $foto->acao_id = $acao->id;
            $foto->deputado_id = $acao->deputado_id;
            $foto->foto_path = 'acoes/fotos/seed-'.$i.'.jpg';
            $foto->created_by = $this->user->id;
            $foto->save();
        }

        $response = $this->postJson("/api/acoes/{$acao->id}/fotos", [
            'fotos' => [UploadedFile::fake()->image('extra.jpg', 400, 400)],
            'datas' => ['2027-03-15'],
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('30 fotos', $response->json('message'));
        $this->assertSame(30, $acao->fotos()->count());
    }

    // ------------------------------------------------------------- LEGENDA

    public function test_patch_atualiza_legenda(): void
    {
        Storage::fake('local');
        $acao = $this->criarAcao($this->deputado, $this->user);
        $foto = $this->criarFoto($acao);

        $response = $this->patchJson("/api/acoes/{$acao->id}/fotos/{$foto->id}", [
            'legenda' => 'Entrega da obra',
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.legenda', 'Entrega da obra');
        $this->assertSame('Entrega da obra', $foto->fresh()->legenda);
    }

    public function test_patch_atualiza_data(): void
    {
        Storage::fake('local');
        $acao = $this->criarAcao($this->deputado, $this->user);
        $foto = $this->criarFoto($acao, null, '2027-01-10');

        $response = $this->patchJson("/api/acoes/{$acao->id}/fotos/{$foto->id}", [
            'data' => '2027-05-20',
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.data', '20/05/2027');
        $this->assertSame('2027-05-20', $foto->fresh()->data->format('Y-m-d'));
    }

    public function test_patch_rejeita_legenda_maior_que_255(): void
    {
        Storage::fake('local');
        $acao = $this->criarAcao($this->deputado, $this->user);
        $foto = $this->criarFoto($acao);

        $this->patchJson("/api/acoes/{$acao->id}/fotos/{$foto->id}", [
            'legenda' => str_repeat('x', 256),
        ])->assertStatus(422);
    }

    // ------------------------------------------------------------- DELETE

    public function test_delete_remove_linha_e_arquivo(): void
    {
        Storage::fake('local');
        $acao = $this->criarAcao($this->deputado, $this->user);

        $this->postJson("/api/acoes/{$acao->id}/fotos", [
            'fotos' => [UploadedFile::fake()->image('a.jpg', 400, 400)],
            'datas' => ['2027-03-15'],
        ])->assertOk();

        $foto = $acao->fotos()->first();
        $path = $foto->foto_path;

        $this->deleteJson("/api/acoes/{$acao->id}/fotos/{$foto->id}")->assertOk();

        $this->assertDatabaseMissing('acao_fotos', ['id' => $foto->id]);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_delete_da_acao_limpa_arquivos_das_fotos(): void
    {
        Storage::fake('local');
        $acao = $this->criarAcao($this->deputado, $this->user);

        $this->postJson("/api/acoes/{$acao->id}/fotos", [
            'fotos' => [
                UploadedFile::fake()->image('a.jpg', 400, 400),
                UploadedFile::fake()->image('b.jpg', 400, 400),
            ],
            'datas' => ['2027-03-15', '2027-03-16'],
        ])->assertOk();

        $paths = $acao->fotos()->pluck('foto_path')->all();
        $this->assertCount(2, $paths);

        // Delete da ação dispara Acao::deleting → apaga fotos via Eloquent.
        $this->deleteJson("/api/acoes/{$acao->id}")->assertOk();

        $this->assertDatabaseMissing('acao_fotos', ['acao_id' => $acao->id]);
        foreach ($paths as $path) {
            Storage::disk('local')->assertMissing($path);
        }
    }

    // ------------------------------------------------------------- GALERIA

    public function test_galeria_agregada_escopada_com_filtros(): void
    {
        Storage::fake('local');

        [$munA, $munB] = Municipio::query()->limit(2)->pluck('id_municipio')->all();

        $acaoA = $this->criarAcao($this->deputado, $this->user, $munA);
        $acaoB = $this->criarAcao($this->deputado, $this->user, $munB);

        $this->postJson("/api/acoes/{$acaoA->id}/fotos", [
            'fotos' => [UploadedFile::fake()->image('a.jpg', 400, 400)],
            'datas' => ['2027-02-10'],
        ])->assertOk();
        $this->postJson("/api/acoes/{$acaoB->id}/fotos", [
            'fotos' => [UploadedFile::fake()->image('b.jpg', 400, 400)],
            'datas' => ['2027-02-20'],
        ])->assertOk();

        // Sem filtro: as duas fotos.
        $todas = $this->getJson('/api/me/trabalho/fotos');
        $todas->assertOk();
        $this->assertCount(2, $todas->json('data'));
        // Shape agregado: acao + municipio aninhados.
        $this->assertSame(['id', 'titulo'], array_keys($todas->json('data.0.acao')));
        $this->assertSame(['id', 'nome'], array_keys($todas->json('data.0.municipio')));
        // Ordenação pela DATA DO EVENTO (desc): a mais recente (2027-02-20) vem 1º.
        $this->assertSame($acaoB->id, $todas->json('data.0.acao.id'));

        // Filtro por ação.
        $porAcao = $this->getJson("/api/me/trabalho/fotos?acao={$acaoA->id}");
        $porAcao->assertOk();
        $this->assertCount(1, $porAcao->json('data'));
        $this->assertSame($acaoA->id, $porAcao->json('data.0.acao.id'));

        // Filtro por município.
        $porMun = $this->getJson("/api/me/trabalho/fotos?municipio={$munB}");
        $porMun->assertOk();
        $this->assertCount(1, $porMun->json('data'));
        $this->assertSame($acaoB->id, $porMun->json('data.0.acao.id'));

        // Período (sobre a DATA DO EVENTO): a partir de 2027-02-15 → só a foto B.
        $periodo = $this->getJson('/api/me/trabalho/fotos?data_inicio=2027-02-15');
        $periodo->assertOk();
        $this->assertCount(1, $periodo->json('data'));
        $this->assertSame($acaoB->id, $periodo->json('data.0.acao.id'));

        // Período futuro → vazio.
        $futuro = $this->getJson('/api/me/trabalho/fotos?data_inicio=2999-01-01');
        $futuro->assertOk();
        $this->assertCount(0, $futuro->json('data'));
    }

    public function test_galeria_busca_q_casa_legenda_e_titulo_da_acao(): void
    {
        Storage::fake('local');

        $acaoPonte = $this->criarAcao($this->deputado, $this->user);
        $acaoPonte->update(['titulo' => 'Reforma da ponte municipal']);

        $acaoEscola = $this->criarAcao($this->deputado, $this->user);
        $acaoEscola->update(['titulo' => 'Entrega de equipamentos']);

        // Foto da ação "ponte" sem legenda relevante.
        $this->criarFoto($acaoPonte, 'registro do local', '2027-04-01');
        // Foto da ação "escola" com legenda que menciona creche.
        $this->criarFoto($acaoEscola, 'Inauguração da creche São José', '2027-04-02');

        // Casa pelo TÍTULO da ação (tolerante a acento: "pônte"/caixa).
        $porTitulo = $this->getJson('/api/me/trabalho/fotos?q=ponte');
        $porTitulo->assertOk();
        $this->assertCount(1, $porTitulo->json('data'));
        $this->assertSame($acaoPonte->id, $porTitulo->json('data.0.acao.id'));

        // Casa pela LEGENDA (sem acento na query, com acento no dado).
        $porLegenda = $this->getJson('/api/me/trabalho/fotos?q=creche');
        $porLegenda->assertOk();
        $this->assertCount(1, $porLegenda->json('data'));
        $this->assertSame($acaoEscola->id, $porLegenda->json('data.0.acao.id'));

        // Token que não casa em nenhum campo → vazio.
        $this->getJson('/api/me/trabalho/fotos?q=hospital')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_galeria_nao_vaza_fotos_de_outro_deputado(): void
    {
        Storage::fake('local');

        $outro = $this->criarDeputado();
        $this->criarGabineteCortesia($outro);
        $outroUser = User::factory()->create(['deputado_id' => $outro->id, 'ativo' => true]);
        $acaoAlheia = $this->criarAcao($outro, $outroUser);
        $this->criarFoto($acaoAlheia);

        $this->getJson('/api/me/trabalho/fotos')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_galeria_valida_filtro_invalido(): void
    {
        $this->getJson('/api/me/trabalho/fotos?data_inicio=xpto')->assertStatus(422);
        $this->getJson('/api/me/trabalho/fotos?municipio=99999999')->assertStatus(422);
    }

    public function test_galeria_rejeita_q_acima_do_limite(): void
    {
        // `q` acima de 100 chars → 422 (teto anti-abuso de subconsultas).
        $this->getJson('/api/me/trabalho/fotos?q='.str_repeat('a', 101))
            ->assertStatus(422)
            ->assertJsonValidationErrors('q');

        // No limite (100) passa.
        $this->getJson('/api/me/trabalho/fotos?q='.str_repeat('a', 100))
            ->assertOk();
    }

    // --------------------------------------------------- SERVING (ASSINADO)

    public function test_serving_com_url_assinada_valida_retorna_jpeg(): void
    {
        Storage::fake('local');
        $acao = $this->criarAcao($this->deputado, $this->user);

        $url = $this->postJson("/api/acoes/{$acao->id}/fotos", [
            'fotos' => [UploadedFile::fake()->image('a.jpg', 400, 400)],
            'datas' => ['2027-03-15'],
        ])->assertOk()->json('data.0.url');

        $response = $this->get($url);
        $response->assertOk();
        $response->assertHeader('Content-Type', 'image/jpeg');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_serving_sem_assinatura_e_bloqueado(): void
    {
        Storage::fake('local');
        $acao = $this->criarAcao($this->deputado, $this->user);
        $foto = $this->criarFoto($acao);

        // Rota sem os query params de assinatura → 403 (middleware signed).
        $this->get("/api/trabalho/fotos/{$foto->id}/arquivo?d={$this->deputado->id}")
            ->assertStatus(403);
    }

    public function test_serving_nega_quando_deputado_embutido_nao_bate(): void
    {
        Storage::fake('local');
        $outro = $this->criarDeputado();
        $this->criarGabineteCortesia($outro);
        $outroUser = User::factory()->create(['deputado_id' => $outro->id, 'ativo' => true]);
        $acaoAlheia = $this->criarAcao($outro, $outroUser);
        $fotoAlheia = $this->criarFoto($acaoAlheia);

        // Assinatura VÁLIDA, mas com `d` do atacante (≠ dono real da foto) →
        // o handler aborta 403 mesmo com assinatura boa (defesa em profundidade).
        $urlForjada = URL::temporarySignedRoute('trabalho.foto.arquivo', now()->addMinutes(60), [
            'foto' => $fotoAlheia->id,
            'd' => $this->deputado->id,
        ]);

        $this->get($urlForjada)->assertStatus(403);
    }

    // ------------------------------------------- NEGAÇÃO DE ACESSO CRUZADO

    public function test_upload_negado_para_acao_de_outro_deputado(): void
    {
        Storage::fake('local');
        $outro = $this->criarDeputado();
        $this->criarGabineteCortesia($outro);
        $outroUser = User::factory()->create(['deputado_id' => $outro->id, 'ativo' => true]);
        $acaoAlheia = $this->criarAcao($outro, $outroUser);

        $this->postJson("/api/acoes/{$acaoAlheia->id}/fotos", [
            'fotos' => [UploadedFile::fake()->image('a.jpg', 400, 400)],
            'datas' => ['2027-03-15'],
        ])->assertStatus(404);
    }

    public function test_delete_e_patch_negados_para_foto_de_outro_deputado(): void
    {
        Storage::fake('local');
        $outro = $this->criarDeputado();
        $this->criarGabineteCortesia($outro);
        $outroUser = User::factory()->create(['deputado_id' => $outro->id, 'ativo' => true]);
        $acaoAlheia = $this->criarAcao($outro, $outroUser);
        $fotoAlheia = $this->criarFoto($acaoAlheia);

        // Escopo por deputado_id na própria ação: a ação "não existe" p/ este user.
        $this->patchJson("/api/acoes/{$acaoAlheia->id}/fotos/{$fotoAlheia->id}", [
            'legenda' => 'hack',
        ])->assertStatus(404);

        $this->deleteJson("/api/acoes/{$acaoAlheia->id}/fotos/{$fotoAlheia->id}")
            ->assertStatus(404);

        $this->assertDatabaseHas('acao_fotos', ['id' => $fotoAlheia->id]);
    }

    // ------------------------------------------------------ ÍNDICE DE BUSCA

    public function test_legenda_entra_no_indice_de_busca_da_acao(): void
    {
        Storage::fake('local');
        $acao = $this->criarAcao($this->deputado, $this->user);

        // Upload com legenda → reindexa a ação uma vez após o lote.
        $this->postJson("/api/acoes/{$acao->id}/fotos", [
            'fotos' => [UploadedFile::fake()->image('a.jpg', 400, 400)],
            'legendas' => ['Pavimentação asfáltica'],
            'datas' => ['2027-03-15'],
        ])->assertOk();

        // montarTextoBusca (via camposParaBusca) folheia as legendas das fotos.
        $this->assertStringContainsString('pavimentacao', $acao->fresh()->montarTextoBusca());

        // E a coluna `busca` persistida reflete a legenda (normalizada).
        $busca = (string) \Illuminate\Support\Facades\DB::table('acoes')->where('id', $acao->id)->value('busca');
        $this->assertStringContainsString('pavimentacao', $busca);
    }

    // -------------------------------------------------------- PARTICIPANTES

    public function test_upload_grava_participante_vinculado_e_nome_livre(): void
    {
        Storage::fake('local');
        $acao = $this->criarAcao($this->deputado, $this->user);
        $lider = $this->criarLideranca($this->deputado, $this->user, 'Maria Silva');

        $response = $this->postJson("/api/acoes/{$acao->id}/fotos", [
            'fotos' => [UploadedFile::fake()->image('a.jpg', 400, 400)],
            'datas' => ['2027-03-15'],
            'participantes' => [
                0 => [
                    ['lideranca_id' => $lider->id, 'nome' => 'Maria Silva'],
                    ['nome' => 'Zé do Bar'], // desconhecido pelo sistema
                ],
            ],
        ]);

        $response->assertOk();
        $response->assertJsonCount(2, 'data.0.participantes');

        // Vinculado: expõe {id, nome, lideranca_id}.
        $this->assertSame(
            ['id', 'nome', 'lideranca_id'],
            array_keys($response->json('data.0.participantes.0')),
        );
        $response->assertJsonPath('data.0.participantes.0.nome', 'Maria Silva');
        $response->assertJsonPath('data.0.participantes.0.lideranca_id', $lider->id);
        // Nome livre: lideranca_id null.
        $response->assertJsonPath('data.0.participantes.1.nome', 'Zé do Bar');
        $response->assertJsonPath('data.0.participantes.1.lideranca_id', null);

        $fotoId = $response->json('data.0.id');
        $this->assertDatabaseHas('acao_foto_participantes', [
            'acao_foto_id' => $fotoId,
            'deputado_id' => $this->deputado->id, // tenant denormalizado da foto
            'lideranca_id' => $lider->id,
            'nome' => 'Maria Silva',
        ]);
        $this->assertDatabaseHas('acao_foto_participantes', [
            'acao_foto_id' => $fotoId,
            'lideranca_id' => null,
            'nome' => 'Zé do Bar',
        ]);
    }

    public function test_upload_rejeita_lideranca_de_outro_deputado(): void
    {
        Storage::fake('local');

        $outro = $this->criarDeputado();
        $this->criarGabineteCortesia($outro);
        $outroUser = User::factory()->create(['deputado_id' => $outro->id, 'ativo' => true]);
        $liderAlheia = $this->criarLideranca($outro, $outroUser, 'Líder Alheio');

        $acao = $this->criarAcao($this->deputado, $this->user);

        // IDOR: vincular liderança de OUTRO deputado → 422 na validação.
        $response = $this->postJson("/api/acoes/{$acao->id}/fotos", [
            'fotos' => [UploadedFile::fake()->image('a.jpg', 400, 400)],
            'datas' => ['2027-03-15'],
            'participantes' => [
                0 => [['lideranca_id' => $liderAlheia->id, 'nome' => 'Hack']],
            ],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('participantes.0.0.lideranca_id');

        // Atomicidade: nada gravado (nem foto, nem participante).
        $this->assertSame(0, $acao->fotos()->count());
        $this->assertDatabaseMissing('acao_foto_participantes', ['nome' => 'Hack']);
    }

    public function test_patch_substitui_e_limpa_participantes(): void
    {
        Storage::fake('local');
        $acao = $this->criarAcao($this->deputado, $this->user);
        $lider = $this->criarLideranca($this->deputado, $this->user, 'Maria Silva');

        // Cria a foto já com 1 participante.
        $fotoId = $this->postJson("/api/acoes/{$acao->id}/fotos", [
            'fotos' => [UploadedFile::fake()->image('a.jpg', 400, 400)],
            'datas' => ['2027-03-15'],
            'participantes' => [0 => [['lideranca_id' => $lider->id, 'nome' => 'Maria Silva']]],
        ])->assertOk()->json('data.0.id');

        // PATCH enviando participantes SUBSTITUI o conjunto.
        $this->patchJson("/api/acoes/{$acao->id}/fotos/{$fotoId}", [
            'participantes' => [['nome' => 'Novo Participante']],
        ])->assertOk()
            ->assertJsonCount(1, 'data.participantes')
            ->assertJsonPath('data.participantes.0.nome', 'Novo Participante')
            ->assertJsonPath('data.participantes.0.lideranca_id', null);

        $this->assertDatabaseMissing('acao_foto_participantes', ['nome' => 'Maria Silva']);

        // PATCH sem a chave `participantes` PRESERVA o conjunto atual.
        $this->patchJson("/api/acoes/{$acao->id}/fotos/{$fotoId}", [
            'legenda' => 'Só legenda',
        ])->assertOk()->assertJsonCount(1, 'data.participantes');

        // PATCH com lista vazia LIMPA todos.
        $this->patchJson("/api/acoes/{$acao->id}/fotos/{$fotoId}", [
            'participantes' => [],
        ])->assertOk()->assertJsonCount(0, 'data.participantes');

        $this->assertSame(0, AcaoFoto::find($fotoId)->participantes()->count());
    }

    public function test_galeria_busca_q_casa_nome_de_participante(): void
    {
        Storage::fake('local');
        $acao = $this->criarAcao($this->deputado, $this->user);

        $this->postJson("/api/acoes/{$acao->id}/fotos", [
            'fotos' => [UploadedFile::fake()->image('a.jpg', 400, 400)],
            'datas' => ['2027-04-01'],
            'participantes' => [0 => [['nome' => 'Fernanda Oliveira']]],
        ])->assertOk();

        $this->getJson('/api/me/trabalho/fotos?q=fernanda')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.acao.id', $acao->id);
    }

    public function test_nome_de_participante_entra_no_indice_de_busca_da_acao(): void
    {
        Storage::fake('local');
        $acao = $this->criarAcao($this->deputado, $this->user);

        $this->postJson("/api/acoes/{$acao->id}/fotos", [
            'fotos' => [UploadedFile::fake()->image('a.jpg', 400, 400)],
            'datas' => ['2027-04-01'],
            'participantes' => [0 => [['nome' => 'Joaquim Nabuco']]],
        ])->assertOk();

        $busca = (string) \Illuminate\Support\Facades\DB::table('acoes')->where('id', $acao->id)->value('busca');
        $this->assertStringContainsString('joaquim', $busca);
        $this->assertStringContainsString('nabuco', $busca);
    }

    // --------------------------------------------------------------- ÁLBUNS

    public function test_albuns_retorna_capa_correta_e_participantes_agregados(): void
    {
        Storage::fake('local');

        $lider = $this->criarLideranca($this->deputado, $this->user, 'Maria Silva');

        // Ação A: 2 fotos. A capa deve ser a de maior DATA (2027-02-20).
        $acaoA = $this->criarAcao($this->deputado, $this->user);
        $acaoA->update(['titulo' => 'Entrega de obra']);
        $this->postJson("/api/acoes/{$acaoA->id}/fotos", [
            'fotos' => [UploadedFile::fake()->image('a.jpg', 400, 400)],
            'datas' => ['2027-02-10'],
            'participantes' => [0 => [['lideranca_id' => $lider->id, 'nome' => 'Maria Silva']]],
        ])->assertOk();
        $this->postJson("/api/acoes/{$acaoA->id}/fotos", [
            'fotos' => [UploadedFile::fake()->image('b.jpg', 400, 400)],
            'datas' => ['2027-02-20'],
            'participantes' => [0 => [
                ['lideranca_id' => $lider->id, 'nome' => 'Maria Silva'], // repetida → distinta
                ['nome' => 'João Livre'],
            ]],
        ])->assertOk();

        // Ação B: 1 foto, data anterior → vem DEPOIS de A na ordenação.
        $acaoB = $this->criarAcao($this->deputado, $this->user);
        $this->postJson("/api/acoes/{$acaoB->id}/fotos", [
            'fotos' => [UploadedFile::fake()->image('c.jpg', 400, 400)],
            'datas' => ['2027-01-05'],
        ])->assertOk();

        $response = $this->getJson('/api/me/trabalho/albuns');
        $response->assertOk();
        $this->assertCount(2, $response->json('data'));

        // Ordenado pela foto mais recente: A (2027-02-20) antes de B (2027-01-05).
        $this->assertSame($acaoA->id, $response->json('data.0.acao.id'));
        $response->assertJsonPath('data.0.acao.titulo', 'Entrega de obra');
        $response->assertJsonPath('data.0.total_fotos', 2);

        // Capa = foto de maior data (desempate id desc) — id embutido na rota.
        $capaId = AcaoFoto::where('acao_id', $acaoA->id)
            ->orderByDesc('data')->orderByDesc('id')->value('id');
        $this->assertStringContainsString("/fotos/{$capaId}/arquivo", $response->json('data.0.capa.url'));

        // Participantes distintos agregados das 2 fotos: Maria (1x, deduplicada)
        // + João = 2 no total; lista traz os dois.
        $response->assertJsonPath('data.0.participantes_total', 2);
        $this->assertCount(2, $response->json('data.0.participantes'));
        $nomes = array_column($response->json('data.0.participantes'), 'nome');
        $this->assertContains('Maria Silva', $nomes);
        $this->assertContains('João Livre', $nomes);

        // Álbum B sem participantes.
        $response->assertJsonPath('data.1.acao.id', $acaoB->id);
        $response->assertJsonPath('data.1.participantes_total', 0);
        $response->assertJsonPath('data.1.participantes', []);
    }

    public function test_albuns_nao_vaza_de_outro_deputado(): void
    {
        Storage::fake('local');

        $outro = $this->criarDeputado();
        $this->criarGabineteCortesia($outro);
        $outroUser = User::factory()->create(['deputado_id' => $outro->id, 'ativo' => true]);
        $acaoAlheia = $this->criarAcao($outro, $outroUser);
        $this->criarFoto($acaoAlheia);

        $this->getJson('/api/me/trabalho/albuns')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    // ------------------------------------------------------------- HELPERS

    private function criarDeputado(): Deputado
    {
        return Deputado::create([
            'titulo_eleitoral' => fake()->unique()->numerify('############'),
            'nome' => 'Deputado Trabalho '.uniqid(),
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);
    }

    private function criarAcao(Deputado $deputado, User $user, ?int $idMunicipio = null): Acao
    {
        return Acao::create([
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'id_municipio' => $idMunicipio ?? Municipio::query()->value('id_municipio'),
            'orgao_governo_id' => OrgaoGoverno::query()->value('id'),
            'categoria_investimento_id' => CategoriaInvestimento::query()->value('id'),
            'tipo_acao_id' => TipoAcao::query()->value('id'),
            'status_id' => StatusAcao::query()->value('id'),
            'titulo' => 'Ação Trabalho '.uniqid(),
            'numero_sei' => '12345.678901/2027-00',
            'valor' => 15000.50,
            'ano' => 2027,
        ]);
    }

    private function criarLideranca(Deputado $deputado, User $user, string $nome): Lideranca
    {
        $cargo = CargoLideranca::query()->first();

        return Lideranca::create([
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'id_municipio' => Municipio::query()->value('id_municipio'),
            'classificacao_id' => $cargo->classificacao_id,
            'funcao_id' => $cargo->id,
            'nome' => $nome,
        ]);
    }

    private function criarFoto(Acao $acao, ?string $legenda = null, ?string $data = null): AcaoFoto
    {
        $foto = new AcaoFoto;
        $foto->acao_id = $acao->id;
        $foto->deputado_id = $acao->deputado_id;
        $foto->foto_path = 'acoes/fotos/'.uniqid().'.jpg';
        $foto->legenda = $legenda;
        $foto->data = $data ?? '2027-01-10';
        $foto->created_by = $this->user->id;
        $foto->save();

        return $foto;
    }
}
