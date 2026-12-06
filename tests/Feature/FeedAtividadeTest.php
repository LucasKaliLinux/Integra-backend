<?php

namespace Tests\Feature;

use App\Models\CargoLideranca;
use App\Models\CategoriaInvestimento;
use App\Models\Deputado;
use App\Models\FeedAtividade;
use App\Models\Municipio;
use App\Models\OrgaoGoverno;
use App\Models\StatusAcao;
use App\Models\TipoAcao;
use App\Models\User;
use App\Services\FeedService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\CriaGabineteDeTeste;
use Tests\TestCase;

class FeedAtividadeTest extends TestCase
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

    private function criarUsuario(Deputado $deputado): User
    {
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $user->assignRole('admin');

        return $user;
    }

    private function payloadAcao(array $override = []): array
    {
        return array_merge([
            'orgao_governo_id' => OrgaoGoverno::query()->value('id'),
            'categoria_investimento_id' => CategoriaInvestimento::query()->value('id'),
            'tipo_acao_id' => TipoAcao::query()->value('id'),
            'titulo' => 'Ação de teste do feed',
            'id_municipio' => Municipio::query()->value('id_municipio'),
            'valor' => 15000.50,
            'ano' => 2027,
            'status_id' => StatusAcao::query()->orderBy('id')->value('id'),
        ], $override);
    }

    private function payloadLideranca(array $override = []): array
    {
        $cargo = CargoLideranca::whereNotIn('slug', ['prefeito', 'vereador'])->firstOrFail();

        return array_merge([
            'id_municipio' => Municipio::query()->value('id_municipio'),
            'classificacao_id' => $cargo->classificacao_id,
            'funcao_id' => $cargo->id,
            'nome' => 'Liderança do feed',
            'alinhamento' => 'aliado',
        ], $override);
    }

    // =====================================================================
    // AÇÃO
    // =====================================================================

    public function test_acao_store_gera_feed_criar_com_ator(): void
    {
        $deputado = $this->criarDeputado('Dep Acao Criar');
        $user = $this->criarUsuario($deputado);
        $this->actingAs($user, 'sanctum');

        $this->postJson('/api/acoes', $this->payloadAcao(['titulo' => 'Ponte Nova']))
            ->assertCreated();

        $this->assertDatabaseHas('feed_atividades', [
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'verbo' => 'criar',
            'alvo_tipo' => 'acao',
            'alvo_rotulo' => 'Ponte Nova',
        ]);
    }

    public function test_acao_update_status_gera_feed_status_e_edicao_gera_feed_editar(): void
    {
        $deputado = $this->criarDeputado('Dep Acao Update');
        $user = $this->criarUsuario($deputado);
        $this->actingAs($user, 'sanctum');

        $statusIds = StatusAcao::query()->orderBy('id')->take(2)->pluck('id');
        $this->assertGreaterThanOrEqual(2, $statusIds->count(), 'Precisa de >=2 status para o teste.');

        $acaoId = $this->postJson('/api/acoes', $this->payloadAcao(['status_id' => $statusIds[0]]))
            ->assertCreated()
            ->json('data.id');

        // Mudança de status -> verbo "status" com status_nome no contexto.
        $this->putJson("/api/acoes/{$acaoId}", ['status_id' => $statusIds[1]])->assertOk();

        $feedStatus = FeedAtividade::where('alvo_tipo', 'acao')
            ->where('alvo_id', $acaoId)
            ->where('verbo', 'status')
            ->first();
        $this->assertNotNull($feedStatus);
        $statusNome = StatusAcao::find($statusIds[1])->nome;
        $this->assertSame($statusNome, $feedStatus->contexto['status_nome'] ?? null);

        // Edição sem mudança de status -> verbo "editar".
        $this->putJson("/api/acoes/{$acaoId}", ['observacao' => 'Atualizada'])->assertOk();

        $this->assertDatabaseHas('feed_atividades', [
            'alvo_tipo' => 'acao',
            'alvo_id' => $acaoId,
            'verbo' => 'editar',
        ]);
    }

    public function test_acao_destroy_gera_feed_excluir(): void
    {
        $deputado = $this->criarDeputado('Dep Acao Delete');
        $user = $this->criarUsuario($deputado);
        $this->actingAs($user, 'sanctum');

        $acaoId = $this->postJson('/api/acoes', $this->payloadAcao(['titulo' => 'Praça Central']))
            ->assertCreated()
            ->json('data.id');

        $this->deleteJson("/api/acoes/{$acaoId}")->assertOk();

        $this->assertDatabaseHas('feed_atividades', [
            'alvo_tipo' => 'acao',
            'alvo_id' => $acaoId,
            'verbo' => 'excluir',
            'alvo_rotulo' => 'Praça Central',
        ]);
    }

    // =====================================================================
    // LIDERANÇA
    // =====================================================================

    public function test_lideranca_ciclo_gera_feed_criar_editar_excluir(): void
    {
        $deputado = $this->criarDeputado('Dep Lid');
        $user = $this->criarUsuario($deputado);
        $this->actingAs($user, 'sanctum');

        $id = $this->postJson('/api/liderancas', $this->payloadLideranca(['nome' => 'João Líder']))
            ->assertCreated()
            ->json('data.id');

        $this->assertDatabaseHas('feed_atividades', [
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'verbo' => 'criar',
            'alvo_tipo' => 'lideranca',
            'alvo_id' => $id,
            'alvo_rotulo' => 'João Líder',
        ]);

        $this->putJson("/api/liderancas/{$id}", $this->payloadLideranca([
            'nome' => 'João Líder',
            'observacao' => 'Atualizado',
        ]))->assertOk();

        $this->assertDatabaseHas('feed_atividades', [
            'alvo_tipo' => 'lideranca',
            'alvo_id' => $id,
            'verbo' => 'editar',
        ]);

        $this->deleteJson("/api/liderancas/{$id}")->assertOk();

        $this->assertDatabaseHas('feed_atividades', [
            'alvo_tipo' => 'lideranca',
            'alvo_id' => $id,
            'verbo' => 'excluir',
            'alvo_rotulo' => 'João Líder',
        ]);
    }

    // =====================================================================
    // COMPROMISSO
    // =====================================================================

    public function test_compromisso_ciclo_gera_feed_criar_status_excluir(): void
    {
        $deputado = $this->criarDeputado('Dep Comp');
        $user = $this->criarUsuario($deputado);
        $this->actingAs($user, 'sanctum');

        $id = $this->postJson('/api/compromissos', [
            'titulo' => 'Reunião no gabinete',
            'data' => '2027-03-10',
            'status' => 'confirmado',
        ])->assertCreated()->json('id');

        $this->assertDatabaseHas('feed_atividades', [
            'deputado_id' => $deputado->id,
            'verbo' => 'criar',
            'alvo_tipo' => 'compromisso',
            'alvo_id' => $id,
            'alvo_rotulo' => 'Reunião no gabinete',
        ]);

        // Mudança de status -> verbo "status".
        $this->putJson("/api/compromissos/{$id}", [
            'titulo' => 'Reunião no gabinete',
            'data' => '2027-03-10',
            'status' => 'concluido',
        ])->assertOk();

        $feedStatus = FeedAtividade::where('alvo_tipo', 'compromisso')
            ->where('alvo_id', $id)
            ->where('verbo', 'status')
            ->first();
        $this->assertNotNull($feedStatus);
        $this->assertSame('concluido', $feedStatus->contexto['status_nome'] ?? null);

        $this->deleteJson("/api/compromissos/{$id}")->assertOk();

        $this->assertDatabaseHas('feed_atividades', [
            'alvo_tipo' => 'compromisso',
            'alvo_id' => $id,
            'verbo' => 'excluir',
        ]);
    }

    // =====================================================================
    // LEITURA / ESCOPO / PAGINAÇÃO
    // =====================================================================

    public function test_feed_index_escopado_por_deputado_anti_idor(): void
    {
        $deputado = $this->criarDeputado('Dep Feed Dono');
        $outro = $this->criarDeputado('Dep Feed Alheio');

        $user = $this->criarUsuario($deputado);
        $outroUser = $this->criarUsuario($outro);

        FeedAtividade::create([
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'verbo' => 'criar',
            'alvo_tipo' => 'acao',
            'alvo_id' => 1,
            'alvo_rotulo' => 'Minha ação',
        ]);

        FeedAtividade::create([
            'deputado_id' => $outro->id,
            'user_id' => $outroUser->id,
            'verbo' => 'criar',
            'alvo_tipo' => 'acao',
            'alvo_id' => 2,
            'alvo_rotulo' => 'Ação alheia',
        ]);

        $this->actingAs($user, 'sanctum');

        $response = $this->getJson('/api/me/feed')->assertOk();

        $rotulos = collect($response->json('data'))->pluck('alvo.rotulo');
        $this->assertTrue($rotulos->contains('Minha ação'));
        $this->assertFalse($rotulos->contains('Ação alheia'));

        $response->assertJsonStructure([
            'data' => [
                '*' => [
                    'id',
                    'ator' => ['id', 'nome'],
                    'verbo',
                    'alvo' => ['tipo', 'id', 'rotulo'],
                    'contexto',
                    'created_at',
                    'created_at_label',
                ],
            ],
            'meta' => ['current_page', 'per_page', 'total'],
        ]);
    }

    public function test_feed_index_paginado_respeita_per_page_e_teto(): void
    {
        $deputado = $this->criarDeputado('Dep Feed Pag');
        $user = $this->criarUsuario($deputado);

        foreach (range(1, 20) as $i) {
            FeedAtividade::create([
                'deputado_id' => $deputado->id,
                'user_id' => $user->id,
                'verbo' => 'criar',
                'alvo_tipo' => 'acao',
                'alvo_id' => $i,
                'alvo_rotulo' => "Ação {$i}",
            ]);
        }

        $this->actingAs($user, 'sanctum');

        $r = $this->getJson('/api/me/feed?per_page=5')->assertOk();
        $this->assertCount(5, $r->json('data'));
        $this->assertSame(5, $r->json('meta.per_page'));
        $this->assertSame(20, $r->json('meta.total'));

        // Teto de 50.
        $r2 = $this->getJson('/api/me/feed?per_page=100')->assertOk();
        $this->assertSame(50, $r2->json('meta.per_page'));
    }

    // =====================================================================
    // ROBUSTEZ / GUARD
    // =====================================================================

    public function test_registrar_sem_usuario_autenticado_nao_grava_e_nao_quebra(): void
    {
        // Simula import/console/super_admin: sem usuário autenticado -> guard
        // impede a gravação e NÃO lança exceção.
        $antes = FeedAtividade::count();

        FeedService::registrar('criar', 'acao', 999, 'Do import');

        $this->assertSame($antes, FeedAtividade::count());
    }

    public function test_registrar_trunca_rotulo_longo_e_nao_quebra(): void
    {
        $deputado = $this->criarDeputado('Dep Robusto');
        $user = $this->criarUsuario($deputado);
        $this->actingAs($user, 'sanctum');

        // Rótulo maior que a coluna: o service trunca para 255 em vez de deixar
        // o banco lançar — e o try/catch garante que nada propaga de qualquer forma.
        FeedService::registrar('criar', 'acao', 1, str_repeat('x', 300));

        $registro = FeedAtividade::where('deputado_id', $deputado->id)->latest('id')->first();
        $this->assertNotNull($registro);
        $this->assertSame(255, mb_strlen($registro->alvo_rotulo));
    }
}
