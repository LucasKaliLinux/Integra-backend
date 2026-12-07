<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Concerns\CriaDadosDeBusca;
use Tests\TestCase;

/**
 * Busca universal no driver `fulltext` (padrão). O índice FULLTEXT do InnoDB
 * NÃO enxerga linhas inseridas numa transação ainda aberta (verificado em
 * MariaDB 10.4) — por isso este arquivo NÃO usa DatabaseTransactions: cria os
 * dados commitados e limpa tudo no tearDown via cascade de `deputados`.
 */
class BuscaFulltextTest extends TestCase
{
    use CriaDadosDeBusca;

    /** @var array<int, int> deputado_id criados para limpeza */
    private array $deputadosParaLimpar = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['busca.driver' => 'fulltext']);
    }

    protected function tearDown(): void
    {
        if ($this->deputadosParaLimpar !== []) {
            // Cascade de deputados remove ações/lideranças/compromissos/users/
            // gabinete. Lookups seedados (órgãos/municípios) não são tocados.
            DB::table('deputados')->whereIn('id', $this->deputadosParaLimpar)->delete();
        }

        parent::tearDown();
    }

    private function criarDeputadoRastreado(string $nome): array
    {
        [$deputado, $user] = $this->criarDeputadoComUser($nome);
        $this->deputadosParaLimpar[] = $deputado->id;

        return [$deputado, $user];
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
        [$deputado, $user] = $this->criarDeputadoRastreado('Dono');
        $acao = $this->novaAcao($deputado, $user, [
            'titulo' => 'Aquisição de ambulância',
            'orgao_governo_id' => $this->orgaoSesabId(),
            'observacao' => 'segredo interno do gabinete',
        ]);

        $this->actingAs($user, 'sanctum');
        $json = $this->getJson('/api/me/search?q='.urlencode('ambulancia sesab'))
            ->assertOk()->json();

        $ids = array_column($this->itensDoTipo($json, 'acao'), 'id');
        $this->assertContains($acao->id, $ids);
    }

    public function test_acha_com_termos_fora_de_ordem(): void
    {
        [$deputado, $user] = $this->criarDeputadoRastreado('Dono');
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
        [$deputado, $user] = $this->criarDeputadoRastreado('Dono');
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

    public function test_nao_vaza_acao_de_outro_deputado(): void
    {
        [$deputado, $user] = $this->criarDeputadoRastreado('Dono');
        [$outro, $outroUser] = $this->criarDeputadoRastreado('Alheio');

        $acaoAlheia = $this->novaAcao($outro, $outroUser, [
            'titulo' => 'Aquisição de ambulância',
            'orgao_governo_id' => $this->orgaoSesabId(),
        ]);

        $this->actingAs($user, 'sanctum');
        $json = $this->getJson('/api/me/search?q='.urlencode('ambulancia sesab'))
            ->assertOk()->json();

        $ids = array_column($this->itensDoTipo($json, 'acao'), 'id');
        $this->assertNotContains($acaoAlheia->id, $ids);
    }
}
