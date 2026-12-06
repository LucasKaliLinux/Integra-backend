<?php

namespace Tests\Feature;

use App\Models\Acao;
use App\Models\CategoriaInvestimento;
use App\Models\Deputado;
use App\Models\Municipio;
use App\Models\OrgaoGoverno;
use App\Models\StatusAcao;
use App\Models\TipoAcao;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\CriaGabineteDeTeste;
use Tests\TestCase;

class CompromissoAcoesTest extends TestCase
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

    private function criarAcao(Deputado $deputado, User $user, string $titulo): Acao
    {
        return Acao::create([
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'id_municipio' => Municipio::query()->value('id_municipio'),
            'orgao_governo_id' => OrgaoGoverno::query()->value('id'),
            'categoria_investimento_id' => CategoriaInvestimento::query()->value('id'),
            'tipo_acao_id' => TipoAcao::query()->value('id'),
            'status_id' => StatusAcao::query()->value('id'),
            'titulo' => $titulo,
            'numero_sei' => '12345.678901/2027-00',
            'valor' => 15000.50,
            'ano' => 2027,
            'observacao' => 'Observação da ação.',
        ]);
    }

    private function payload(array $override = []): array
    {
        return array_merge([
            'titulo' => 'Reunião de teste',
            'data' => '2027-03-10',
        ], $override);
    }

    public function test_vincula_acoes_do_proprio_deputado_no_store(): void
    {
        $deputado = $this->criarDeputado('Deputado Vinculo');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $user->assignRole('admin');

        $acao = $this->criarAcao($deputado, $user, 'Ação Vinculada');

        $this->actingAs($user, 'sanctum');

        $response = $this->postJson('/api/compromissos', $this->payload(['acoes' => [$acao->id]]));
        $response->assertCreated();

        $this->assertDatabaseHas('compromisso_acao', [
            'compromisso_id' => $response->json('id'),
            'acao_id' => $acao->id,
        ]);
    }

    public function test_rejeita_acao_de_outro_deputado_idor(): void
    {
        $deputado = $this->criarDeputado('Deputado Dono Idor');
        $outroDeputado = $this->criarDeputado('Outro Deputado Idor');

        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $user->assignRole('admin');
        $outroUser = User::factory()->create(['deputado_id' => $outroDeputado->id, 'ativo' => true]);

        $acaoAlheia = $this->criarAcao($outroDeputado, $outroUser, 'Ação Alheia');

        $this->actingAs($user, 'sanctum');

        $response = $this->postJson('/api/compromissos', $this->payload(['acoes' => [$acaoAlheia->id]]));
        $response->assertStatus(422);
        $response->assertJsonValidationErrors('acoes.0');

        $this->assertDatabaseMissing('compromisso_acao', [
            'acao_id' => $acaoAlheia->id,
        ]);
    }

    public function test_show_retorna_acoes_com_campos_de_briefing_e_index_omite(): void
    {
        $deputado = $this->criarDeputado('Deputado Briefing');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $user->assignRole('admin');

        $acao = $this->criarAcao($deputado, $user, 'Ação Briefing');

        $this->actingAs($user, 'sanctum');

        $id = $this->postJson('/api/compromissos', $this->payload(['acoes' => [$acao->id]]))
            ->assertCreated()
            ->json('id');

        // index NÃO carrega acoes (não pesar o calendário).
        $index = $this->getJson('/api/compromissos?de=2027-03-01&ate=2027-03-31');
        $index->assertOk();
        $itemIndex = collect($index->json('data'))->firstWhere('id', $id);
        $this->assertNotNull($itemIndex);
        $this->assertArrayNotHasKey('acoes', $itemIndex);

        // show carrega acoes com os campos de briefing.
        $show = $this->getJson("/api/compromissos/{$id}");
        $show->assertOk();
        $show->assertJsonPath('acoes.0.id', $acao->id);
        $show->assertJsonPath('acoes.0.titulo', 'Ação Briefing');
        $show->assertJsonPath('acoes.0.numero_sei', '12345.678901/2027-00');
        $show->assertJsonPath('acoes.0.ano', 2027);
        $show->assertJsonStructure([
            'acoes' => [
                '*' => ['id', 'titulo', 'numero_sei', 'status', 'valor', 'orgao', 'categoria', 'ano', 'observacao'],
            ],
        ]);
    }

    public function test_update_substitui_vinculos_de_acoes(): void
    {
        $deputado = $this->criarDeputado('Deputado Update Vinculo');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $user->assignRole('admin');

        $acaoA = $this->criarAcao($deputado, $user, 'Ação A');
        $acaoB = $this->criarAcao($deputado, $user, 'Ação B');

        $this->actingAs($user, 'sanctum');

        $id = $this->postJson('/api/compromissos', $this->payload(['acoes' => [$acaoA->id]]))
            ->assertCreated()
            ->json('id');

        $this->putJson("/api/compromissos/{$id}", $this->payload(['acoes' => [$acaoB->id]]))
            ->assertOk();

        $this->assertDatabaseHas('compromisso_acao', ['compromisso_id' => $id, 'acao_id' => $acaoB->id]);
        $this->assertDatabaseMissing('compromisso_acao', ['compromisso_id' => $id, 'acao_id' => $acaoA->id]);
    }
}
