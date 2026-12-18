<?php

namespace Tests\Feature;

use App\Models\Acao;
use App\Models\CategoriaInvestimento;
use App\Models\Compromisso;
use App\Models\Deputado;
use App\Models\Municipio;
use App\Models\OrgaoGoverno;
use App\Models\StatusAcao;
use App\Models\TipoAcao;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\CriaGabineteDeTeste;
use Tests\TestCase;

class CompromissoStatusTest extends TestCase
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

    private function criarCompromisso(Deputado $deputado, User $user, string $status = 'confirmado'): Compromisso
    {
        return Compromisso::create([
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'titulo' => 'Reunião de teste',
            'data' => '2027-03-10',
            'status' => $status,
        ]);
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

    public function test_atualiza_status_do_proprio_compromisso(): void
    {
        $deputado = $this->criarDeputado('Deputado Status');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $user->assignRole('admin');

        $compromisso = $this->criarCompromisso($deputado, $user, 'confirmado');

        $this->actingAs($user, 'sanctum');

        $response = $this->patchJson("/api/compromissos/{$compromisso->id}/status", [
            'status' => 'concluido',
        ]);

        $response->assertOk();
        $response->assertJsonPath('id', $compromisso->id);
        $response->assertJsonPath('status', 'concluido');

        $this->assertDatabaseHas('compromissos', [
            'id' => $compromisso->id,
            'status' => 'concluido',
        ]);

        // Feed da equipe registra o verbo "status".
        $this->assertDatabaseHas('feed_atividades', [
            'deputado_id' => $deputado->id,
            'verbo' => 'status',
            'alvo_tipo' => 'compromisso',
            'alvo_id' => $compromisso->id,
        ]);
    }

    public function test_idor_nao_atualiza_compromisso_de_outro_deputado(): void
    {
        $deputado = $this->criarDeputado('Deputado Dono');
        $outroDeputado = $this->criarDeputado('Outro Deputado');

        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $user->assignRole('admin');

        $outroUser = User::factory()->create(['deputado_id' => $outroDeputado->id, 'ativo' => true]);
        $compromissoAlheio = $this->criarCompromisso($outroDeputado, $outroUser, 'confirmado');

        $this->actingAs($user, 'sanctum');

        $response = $this->patchJson("/api/compromissos/{$compromissoAlheio->id}/status", [
            'status' => 'cancelado',
        ]);

        // Escopo por deputado_id => findOrFail dá 404 (nem vaza existência).
        $response->assertNotFound();

        $this->assertDatabaseHas('compromissos', [
            'id' => $compromissoAlheio->id,
            'status' => 'confirmado',
        ]);
    }

    public function test_rejeita_status_invalido(): void
    {
        $deputado = $this->criarDeputado('Deputado Validacao');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $user->assignRole('admin');

        $compromisso = $this->criarCompromisso($deputado, $user, 'confirmado');

        $this->actingAs($user, 'sanctum');

        $response = $this->patchJson("/api/compromissos/{$compromisso->id}/status", [
            'status' => 'arquivado',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('status');

        $this->assertDatabaseHas('compromissos', [
            'id' => $compromisso->id,
            'status' => 'confirmado',
        ]);
    }

    public function test_patch_status_nao_afeta_acoes_vinculadas(): void
    {
        $deputado = $this->criarDeputado('Deputado Acoes Intactas');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $user->assignRole('admin');

        $acao = $this->criarAcao($deputado, $user, 'Ação Vinculada');
        $compromisso = $this->criarCompromisso($deputado, $user, 'confirmado');
        $compromisso->acoes()->sync([$acao->id]);

        $this->actingAs($user, 'sanctum');

        $this->patchJson("/api/compromissos/{$compromisso->id}/status", [
            'status' => 'concluido',
        ])->assertOk();

        // O vínculo com a ação continua intacto após o PATCH de status.
        $this->assertDatabaseHas('compromisso_acao', [
            'compromisso_id' => $compromisso->id,
            'acao_id' => $acao->id,
        ]);
        $this->assertSame(1, $compromisso->fresh()->acoes()->count());
    }
}
