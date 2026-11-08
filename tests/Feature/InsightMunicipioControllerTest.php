<?php

namespace Tests\Feature;

use App\Models\CargoLideranca;
use App\Models\Deputado;
use App\Models\Insight;
use App\Models\Lideranca;
use App\Models\Municipio;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CriaGabineteDeTeste;
use Tests\TestCase;

class InsightMunicipioControllerTest extends TestCase
{
    use CriaGabineteDeTeste;
    use DatabaseTransactions;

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

    private function criarUsuario(Deputado $deputado, string $role = 'admin'): User
    {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);

        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function criarLideranca(Deputado $deputado, User $user, Municipio $municipio): Lideranca
    {
        $cargo = CargoLideranca::query()->first();

        return Lideranca::create([
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'id_municipio' => $municipio->id_municipio,
            'classificacao_id' => $cargo->classificacao_id,
            'funcao_id' => $cargo->id,
            'nome' => 'Lideranca '.uniqid(),
            'telefone' => '11999990000',
            'alinhamento' => 'aliado',
        ]);
    }

    private function selecionarMunicipio(Deputado $deputado, User $user, Municipio $municipio): void
    {
        DB::table('user_municipios')->insert([
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'id_municipio' => $municipio->id_municipio,
        ]);
    }

    /**
     * Payload válido no formato do json_schema, embrulhado como resposta da OpenAI.
     */
    private function fakeOpenAi(): void
    {
        $ia = [
            'resumo' => 'Resumo estratégico de teste.',
            'parecer' => 'Parecer estratégico de teste, em dois parágrafos analíticos.',
            'confiabilidade' => ['nivel' => 'media', 'motivo' => 'Dados parciais.'],
            'potencial_votos' => ['leitura' => 'Cenário de mobilização parcial.'],
            'pontos_fortes' => [['texto' => 'Base aliada', 'base' => '1 liderança aliada']],
            'pontos_fracos' => [],
            'oportunidades' => [],
            'riscos' => [],
            'recomendacoes' => ['Fortalecer presença local.'],
            'fatores_chave' => [
                ['fator' => 'Base aliada eleita', 'direcao' => 'favoravel', 'peso' => 'alto', 'base' => '1 liderança aliada eleita'],
            ],
            'cenarios' => null,
        ];

        Http::fake([
            'api.openai.com/*' => Http::response([
                'model' => 'gpt-5.4-mini',
                'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 240],
                'choices' => [['message' => ['content' => json_encode($ia)]]],
            ], 200),
        ]);
    }

    public function test_guardrail_retorna_dados_insuficientes_sem_chamar_openai(): void
    {
        Http::fake();

        $deputado = $this->criarDeputado('Deputado Sem Dados');
        $user = $this->criarUsuario($deputado);
        $municipio = Municipio::query()->first();
        // No universo (portfólio) mas sem lideranças/ações -> guardrail dispara.
        $this->selecionarMunicipio($deputado, $user, $municipio);

        $this->actingAs($user, 'sanctum');

        $response = $this->postJson("/api/me/estrategia/municipios/{$municipio->id_municipio}/insight");

        $response->assertOk()->assertJson(['status' => 'dados_insuficientes']);
        Http::assertNothingSent();
    }

    public function test_municipio_fora_do_universo_do_deputado_retorna_404(): void
    {
        Http::fake();

        $deputado = $this->criarDeputado('Deputado Sem Universo');
        $user = $this->criarUsuario($deputado);
        // Município que NÃO está no portfólio e onde o deputado não tem dados.
        $municipio = Municipio::query()->first();

        $this->actingAs($user, 'sanctum');

        $this->getJson("/api/me/estrategia/municipios/{$municipio->id_municipio}/insight")
            ->assertNotFound()
            ->assertJson(['message' => 'Município não encontrado.']);

        $this->postJson("/api/me/estrategia/municipios/{$municipio->id_municipio}/insight")
            ->assertNotFound()
            ->assertJson(['message' => 'Município não encontrado.']);

        // Nem build nem geração rodaram.
        Http::assertNothingSent();
        $this->assertSame(0, Insight::where('subject_id', $municipio->id_municipio)
            ->where('deputado_id', $deputado->id)->count());
    }

    public function test_gera_insight_e_reaproveita_cache_sem_chamar_openai_duas_vezes(): void
    {
        $this->fakeOpenAi();

        $deputado = $this->criarDeputado('Deputado Com Dados');
        $user = $this->criarUsuario($deputado);
        $municipio = Municipio::query()->first();
        $this->criarLideranca($deputado, $user, $municipio);

        $this->actingAs($user, 'sanctum');

        $primeiro = $this->postJson("/api/me/estrategia/municipios/{$municipio->id_municipio}/insight", [
            'observacao' => 'Observação de teste.',
        ]);

        $primeiro->assertOk()
            ->assertJsonPath('status', 'gerado')
            ->assertJsonPath('insight.resumo', 'Resumo estratégico de teste.')
            ->assertJsonStructure(['insight' => ['confiabilidade', 'recomendacoes'], 'contexto' => ['situacao_atual', 'confiabilidade']]);

        $this->assertDatabaseHas('insights', [
            'deputado_id' => $deputado->id,
            'subject_type' => Municipio::class,
            'subject_id' => $municipio->id_municipio,
        ]);

        // Segunda chamada idêntica: cache-hit por hash, sem nova chamada à API.
        $segundo = $this->postJson("/api/me/estrategia/municipios/{$municipio->id_municipio}/insight", [
            'observacao' => 'Observação de teste.',
        ]);

        $segundo->assertOk()->assertJsonPath('status', 'gerado');

        Http::assertSentCount(1);
    }

    public function test_get_retorna_gerado_apos_post_com_observacao(): void
    {
        // Regressão (ALTO 1): o GET recarregando a aba deve achar o insight
        // gerado COM observação — o retrieval não pode depender do hash.
        $this->fakeOpenAi();

        $deputado = $this->criarDeputado('Deputado GET Observacao');
        $user = $this->criarUsuario($deputado);
        $municipio = Municipio::query()->first();
        $this->criarLideranca($deputado, $user, $municipio);

        $this->actingAs($user, 'sanctum');

        $this->postJson("/api/me/estrategia/municipios/{$municipio->id_municipio}/insight", [
            'observacao' => 'Prefeito aliado com votação expressiva.',
        ])->assertOk()->assertJsonPath('status', 'gerado');

        // GET sem observação deve reencontrar o insight (não nao_gerado).
        $this->getJson("/api/me/estrategia/municipios/{$municipio->id_municipio}/insight")
            ->assertOk()
            ->assertJsonPath('status', 'gerado')
            ->assertJsonPath('dados_desatualizados', false)
            ->assertJsonPath('observacao', 'Prefeito aliado com votação expressiva.');

        // GET não chama a OpenAI.
        Http::assertSentCount(1);
    }

    public function test_hash_dos_dados_e_deterministico_e_ignora_ordem_e_gerado_em(): void
    {
        // Regressão (ALTO 2): mesmo dossiê -> mesmo hash, independente da ordem
        // das chaves, do gerado_em e do flag de observação.
        $service = app(\App\Services\InsightService::class);

        $dossieA = [
            'meta' => ['gerado_em' => '2026-07-19', 'municipio' => ['nome' => 'X', 'uf' => 'BA']],
            'confiabilidade' => ['nivel' => 'media', 'fatores' => ['num_acoes' => 2, 'observacao_usuario_presente' => true]],
            'acoes' => ['total' => 2, 'detalhe' => [['ano' => 2022], ['ano' => 2018]]],
        ];

        // Mesmos dados: chaves reordenadas, outro gerado_em, flag invertida.
        $dossieB = [
            'confiabilidade' => ['fatores' => ['observacao_usuario_presente' => false, 'num_acoes' => 2], 'nivel' => 'media'],
            'acoes' => ['detalhe' => [['ano' => 2022], ['ano' => 2018]], 'total' => 2],
            'meta' => ['municipio' => ['uf' => 'BA', 'nome' => 'X'], 'gerado_em' => '2026-07-20'],
        ];

        $this->assertSame($service->hashDados($dossieA), $service->hashDados($dossieB));

        // Mudança real de dado (ordem das ações numa LISTA) muda o hash.
        $dossieC = $dossieA;
        $dossieC['acoes']['detalhe'] = [['ano' => 2018], ['ano' => 2022]];

        $this->assertNotSame($service->hashDados($dossieA), $service->hashDados($dossieC));
    }

    public function test_cabinet_pode_gerar_insight(): void
    {
        $this->fakeOpenAi();

        $deputado = $this->criarDeputado('Deputado Cabinet');
        $user = $this->criarUsuario($deputado, 'cabinet');
        $municipio = Municipio::query()->first();
        $this->criarLideranca($deputado, $user, $municipio);

        $this->actingAs($user, 'sanctum');

        $this->postJson("/api/me/estrategia/municipios/{$municipio->id_municipio}/insight")
            ->assertOk()
            ->assertJsonPath('status', 'gerado');

        Http::assertSentCount(1);
    }

    public function test_usuario_de_outro_deputado_nao_ve_insight_alheio(): void
    {
        $this->fakeOpenAi();

        $municipio = Municipio::query()->first();

        // Deputado A gera um insight.
        $deputadoA = $this->criarDeputado('Deputado A');
        $userA = $this->criarUsuario($deputadoA);
        $this->criarLideranca($deputadoA, $userA, $municipio);

        $this->actingAs($userA, 'sanctum');
        $this->postJson("/api/me/estrategia/municipios/{$municipio->id_municipio}/insight")
            ->assertOk()->assertJsonPath('status', 'gerado');

        // Deputado B (com dados próprios no mesmo município) NÃO enxerga o insight de A.
        $deputadoB = $this->criarDeputado('Deputado B');
        $userB = $this->criarUsuario($deputadoB);
        $this->criarLideranca($deputadoB, $userB, $municipio);

        $this->actingAs($userB, 'sanctum');
        $this->getJson("/api/me/estrategia/municipios/{$municipio->id_municipio}/insight")
            ->assertOk()->assertJsonPath('status', 'nao_gerado');

        $this->assertSame(1, Insight::where('subject_id', $municipio->id_municipio)
            ->where('deputado_id', $deputadoA->id)->count());
        $this->assertSame(0, Insight::where('subject_id', $municipio->id_municipio)
            ->where('deputado_id', $deputadoB->id)->count());
    }
}
