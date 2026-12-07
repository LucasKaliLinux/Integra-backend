<?php

namespace Tests\Feature;

use App\Models\Municipio;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\CriaDadosDeBusca;
use Tests\TestCase;

/**
 * Busca universal no driver `like` (BUSCA_DRIVER=like). O LIKE enxerga linhas
 * não-commitadas, então este arquivo pode usar DatabaseTransactions. Cobre o
 * contrato do endpoint e os casos semânticos no driver de fallback.
 */
class BuscaLikeTest extends TestCase
{
    use CriaDadosDeBusca;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['busca.driver' => 'like']);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function itensDoTipo(array $json, string $tipo): array
    {
        foreach ($json['resultados'] as $grupo) {
            if ($grupo['tipo'] === $tipo) {
                return $grupo['itens'];
            }
        }

        return [];
    }

    public function test_acha_acao_por_campos_de_relacao_diferentes(): void
    {
        [$deputado, $user] = $this->criarDeputadoComUser('Dono');
        $acao = $this->novaAcao($deputado, $user, [
            'titulo' => 'Aquisição de ambulância',
            'orgao_governo_id' => $this->orgaoSesabId(),
            'numero_sei' => '0001/2026',
            'observacao' => 'segredo interno do gabinete',
        ]);

        $this->actingAs($user, 'sanctum');
        $json = $this->getJson('/api/me/search?q='.urlencode('ambulancia sesab'))
            ->assertOk()
            ->json();

        $itens = $this->itensDoTipo($json, 'acao');
        $this->assertNotEmpty($itens);
        $this->assertSame($acao->id, $itens[0]['id']);
        // Subtítulo traz SEI + município, nunca a observação (nota interna).
        $this->assertStringContainsString('SEI 0001/2026', $itens[0]['subtitulo']);
        $this->assertStringNotContainsString('segredo', $itens[0]['subtitulo']);
        $this->assertSame('/actions?search=ambulancia+sesab', $itens[0]['rota']);
    }

    public function test_acha_com_termos_fora_de_ordem(): void
    {
        [$deputado, $user] = $this->criarDeputadoComUser('Dono');
        $acao = $this->novaAcao($deputado, $user, [
            'titulo' => 'Aquisição de ambulância',
            'orgao_governo_id' => $this->orgaoSesabId(),
        ]);

        $this->actingAs($user, 'sanctum');
        $json = $this->getJson('/api/me/search?q='.urlencode('sesab ambulancia'))
            ->assertOk()->json();

        $ids = array_column($this->itensDoTipo($json, 'acao'), 'id');
        $this->assertContains($acao->id, $ids);
    }

    public function test_acha_match_vindo_da_observacao(): void
    {
        [$deputado, $user] = $this->criarDeputadoComUser('Dono');
        $acao = $this->novaAcao($deputado, $user, [
            'titulo' => 'Reforma de praça pública',
            'observacao' => 'entrega de retroescavadeira ao povoado',
        ]);

        $this->actingAs($user, 'sanctum');
        $json = $this->getJson('/api/me/search?q=retroescavadeira')
            ->assertOk()->json();

        $ids = array_column($this->itensDoTipo($json, 'acao'), 'id');
        $this->assertContains($acao->id, $ids);
    }

    public function test_nao_vaza_dados_de_outro_deputado(): void
    {
        [$deputado, $user] = $this->criarDeputadoComUser('Dono');
        [$outro, $outroUser] = $this->criarDeputadoComUser('Alheio');

        $acaoAlheia = $this->novaAcao($outro, $outroUser, [
            'titulo' => 'Aquisição de ambulância',
            'orgao_governo_id' => $this->orgaoSesabId(),
        ]);
        $lidAlheia = $this->novaLideranca($outro, $outroUser, ['nome' => 'Ambulância Silva']);
        $compAlheio = $this->novoCompromisso($outro, $outroUser, ['titulo' => 'Reunião ambulância']);

        $this->actingAs($user, 'sanctum');
        $json = $this->getJson('/api/me/search?q=ambulancia')->assertOk()->json();

        $this->assertNotContains($acaoAlheia->id, array_column($this->itensDoTipo($json, 'acao'), 'id'));
        $this->assertNotContains($lidAlheia->id, array_column($this->itensDoTipo($json, 'lideranca'), 'id'));
        $this->assertNotContains($compAlheio->id, array_column($this->itensDoTipo($json, 'compromisso'), 'id'));
    }

    public function test_numero_sei_vai_ao_topo_das_acoes(): void
    {
        [$deputado, $user] = $this->criarDeputadoComUser('Dono');

        $acaoSei = $this->novaAcao($deputado, $user, [
            'titulo' => 'Projeto genérico',
            'numero_sei' => '98765/2026',
        ]);
        // Ação criada depois (id maior) cujo TÍTULO contém o número — sem o
        // caminho de SEI, viria antes por id desc.
        $acaoTexto = $this->novaAcao($deputado, $user, [
            'titulo' => 'Abordagem 98765 no território',
        ]);

        $this->actingAs($user, 'sanctum');
        $json = $this->getJson('/api/me/search?q=98765')->assertOk()->json();

        $itens = $this->itensDoTipo($json, 'acao');
        $ids = array_column($itens, 'id');
        $this->assertContains($acaoSei->id, $ids);
        $this->assertContains($acaoTexto->id, $ids);
        $this->assertSame($acaoSei->id, $itens[0]['id'], 'A ação com numero_sei prefixado deve ir ao topo.');
    }

    public function test_q_com_menos_de_tres_caracteres_retorna_vazio(): void
    {
        [$deputado, $user] = $this->criarDeputadoComUser('Dono');
        $this->novaAcao($deputado, $user, ['titulo' => 'Aquisição de ambulância']);

        $this->actingAs($user, 'sanctum');
        $this->getJson('/api/me/search?q=am')
            ->assertOk()
            ->assertExactJson(['resultados' => []]);
    }

    public function test_stopword_sozinha_nao_traz_entidades_de_negocio(): void
    {
        [$deputado, $user] = $this->criarDeputadoComUser('Dono');
        $this->novaAcao($deputado, $user, ['titulo' => 'Aquisição de ambulância']);
        $this->novaLideranca($deputado, $user, ['nome' => 'Fulano de Tal']);
        $this->novoCompromisso($deputado, $user, ['titulo' => 'Reunião qualquer']);

        $this->actingAs($user, 'sanctum');
        // "para" é stopword (>=3 chars): some na tokenização, então não há token
        // para casar nas entidades de negócio.
        $json = $this->getJson('/api/me/search?q=para')->assertOk()->json();

        $this->assertEmpty($this->itensDoTipo($json, 'acao'));
        $this->assertEmpty($this->itensDoTipo($json, 'lideranca'));
        $this->assertEmpty($this->itensDoTipo($json, 'compromisso'));
    }

    public function test_municipio_e_global_e_nao_escopado_por_deputado(): void
    {
        [$deputado, $user] = $this->criarDeputadoComUser('Dono');
        $municipio = Municipio::query()->orderBy('id_municipio')->first();
        $prefixo = mb_substr($municipio->nome, 0, 4);

        $this->actingAs($user, 'sanctum');
        $json = $this->getJson('/api/me/search?q='.urlencode($prefixo))
            ->assertOk()->json();

        $itens = $this->itensDoTipo($json, 'municipio');
        $ids = array_column($itens, 'id');
        $this->assertContains($municipio->id_municipio, $ids);
        $this->assertSame('Município', $itens[0]['subtitulo']);
        $this->assertSame('/cities/'.$municipio->id_municipio, $itens[0]['rota']);
    }

    public function test_exige_autenticacao(): void
    {
        $this->getJson('/api/me/search?q=ambulancia')->assertStatus(401);
    }
}
