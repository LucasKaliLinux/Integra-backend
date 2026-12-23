<?php

namespace Tests\Feature;

use App\Models\Deputado;
use App\Models\OrgaoGoverno;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\CriaGabineteDeTeste;
use Tests\TestCase;

class CompromissoOrgaoTest extends TestCase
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

    private function payload(array $override = []): array
    {
        return array_merge([
            'titulo' => 'Reunião de teste',
            'data' => '2027-03-10',
        ], $override);
    }

    public function test_store_aceita_orgao_governo_e_resource_devolve_objeto(): void
    {
        $deputado = $this->criarDeputado('Deputado Orgao');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $user->assignRole('admin');

        $orgao = OrgaoGoverno::query()->first();

        $this->actingAs($user, 'sanctum');

        $response = $this->postJson('/api/compromissos', $this->payload([
            'orgao_governo_id' => $orgao->id,
        ]));

        $response->assertCreated();
        $response->assertJsonPath('orgao_governo_id', $orgao->id);
        $response->assertJsonPath('orgao.id', $orgao->id);
        $response->assertJsonPath('orgao.nome', $orgao->nome);
        $response->assertJsonPath('orgao.sigla', $orgao->sigla);

        $this->assertDatabaseHas('compromissos', [
            'id' => $response->json('id'),
            'orgao_governo_id' => $orgao->id,
        ]);
    }

    public function test_local_texto_livre_continua_valido_sem_orgao(): void
    {
        $deputado = $this->criarDeputado('Deputado Local');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $user->assignRole('admin');

        $this->actingAs($user, 'sanctum');

        $response = $this->postJson('/api/compromissos', $this->payload([
            'local' => 'Praça da Matriz, Centro',
        ]));

        $response->assertCreated();
        $response->assertJsonPath('local', 'Praça da Matriz, Centro');
        $response->assertJsonPath('orgao_governo_id', null);

        $this->assertDatabaseHas('compromissos', [
            'id' => $response->json('id'),
            'local' => 'Praça da Matriz, Centro',
            'orgao_governo_id' => null,
        ]);
    }

    public function test_orgao_inexistente_falha_validacao(): void
    {
        $deputado = $this->criarDeputado('Deputado Orgao Invalido');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $user->assignRole('admin');

        $this->actingAs($user, 'sanctum');

        $response = $this->postJson('/api/compromissos', $this->payload([
            'orgao_governo_id' => 999999,
        ]));

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('orgao_governo_id');
    }

    public function test_index_e_show_carregam_orgao_sem_vazar_entre_deputados(): void
    {
        $deputado = $this->criarDeputado('Deputado Index Orgao');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $user->assignRole('admin');

        $outroDeputado = $this->criarDeputado('Outro Deputado Orgao');
        $outroUser = User::factory()->create(['deputado_id' => $outroDeputado->id, 'ativo' => true]);
        $outroUser->assignRole('admin');

        $orgao = OrgaoGoverno::query()->first();

        $this->actingAs($user, 'sanctum');

        $id = $this->postJson('/api/compromissos', $this->payload(['orgao_governo_id' => $orgao->id]))
            ->assertCreated()
            ->json('id');

        $index = $this->getJson('/api/compromissos?de=2027-03-01&ate=2027-03-31');
        $index->assertOk();
        $item = collect($index->json('data'))->firstWhere('id', $id);
        $this->assertSame($orgao->id, $item['orgao']['id']);

        $this->getJson("/api/compromissos/{$id}")
            ->assertOk()
            ->assertJsonPath('orgao.sigla', $orgao->sigla);

        // Usuário de outro deputado não enxerga o compromisso (ownership).
        $this->actingAs($outroUser, 'sanctum');
        $this->getJson("/api/compromissos/{$id}")->assertNotFound();
    }
}
