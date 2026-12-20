<?php

namespace Tests\Feature;

use App\Models\Compromisso;
use App\Models\Deputado;
use App\Models\Lideranca;
use App\Models\Municipio;
use App\Models\ReuniaoLideranca;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class CompromissoObserverTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    private Deputado $deputado;

    private Municipio $municipio;

    private Lideranca $lideranca;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deputado = Deputado::factory()->create();
        $this->user = User::factory()
            ->for($this->deputado)
            ->create();

        $this->municipio = Municipio::factory()->create();
        $this->lideranca = Lideranca::factory()
            ->for($this->deputado)
            ->for($this->municipio)
            ->create();

        $this->actingAs($this->user);
    }

    /**
     * ✓ Create compromisso com `participantes` (array de objetos),
     * status 'confirmado' — NÃO cria `ReuniaoLideranca`
     */
    public function test_cria_compromisso_com_participantes_tipo_array()
    {
        $response = $this->postJson('/api/compromissos', [
            'titulo' => 'Reunião de planejamento',
            'data' => now()->addDay()->format('Y-m-d'),
            'hora_inicio' => '10:00',
            'status' => 'confirmado',
            'id_municipio' => $this->municipio->id_municipio,
            'participantes' => [
                [
                    'id' => $this->lideranca->id,
                    'nome' => $this->lideranca->nome,
                    'tipo' => 'lideranca',
                ],
            ],
        ]);

        $response->assertCreated();
        $this->assertDatabaseCount('compromissos', 1);

        // Não deve criar ReuniaoLideranca quando status é 'confirmado'
        $this->assertDatabaseCount('reuniao_liderancas', 0);
    }

    /**
     * ✓ Update compromisso: muda status 'confirmado' → 'concluido' —
     * CRIA `ReuniaoLideranca` automaticamente
     */
    public function test_cria_reuniao_lideranca_ao_concluir_compromisso()
    {
        $compromisso = Compromisso::factory()
            ->for($this->deputado)
            ->create([
                'status' => 'confirmado',
                'data' => now()->format('Y-m-d'),
                'participantes' => [
                    [
                        'id' => $this->lideranca->id,
                        'nome' => $this->lideranca->nome,
                        'tipo' => 'lideranca',
                    ],
                ],
            ]);

        $response = $this->patchJson("/api/compromissos/{$compromisso->id}", [
            'status' => 'concluido',
            'titulo' => $compromisso->titulo,
            'data' => $compromisso->data->format('Y-m-d'),
        ]);

        $response->assertOk();

        // Deve criar ReuniaoLideranca
        $this->assertDatabaseCount('reuniao_liderancas', 1);
        $this->assertDatabaseHas('reuniao_liderancas', [
            'deputado_id' => $this->deputado->id,
            'compromisso_id' => $compromisso->id,
            'lideranca_id' => $this->lideranca->id,
            'tipo' => 'reunião',
            'resultado' => 'sucesso',
        ]);
    }

    /**
     * ✓ Update compromisso: muda status 'concluido' → 'cancelado' —
     * DELETA `ReuniaoLideranca`
     */
    public function test_deleta_reuniao_lideranca_ao_cancelar_compromisso()
    {
        $compromisso = Compromisso::factory()
            ->for($this->deputado)
            ->create([
                'status' => 'concluido',
                'data' => now()->format('Y-m-d'),
                'participantes' => [
                    [
                        'id' => $this->lideranca->id,
                        'nome' => $this->lideranca->nome,
                        'tipo' => 'lideranca',
                    ],
                ],
            ]);

        // Cria ReuniaoLideranca manualmente (simula a criação anterior)
        ReuniaoLideranca::create([
            'deputado_id' => $this->deputado->id,
            'compromisso_id' => $compromisso->id,
            'lideranca_id' => $this->lideranca->id,
            'data' => $compromisso->data,
            'tipo' => 'reunião',
            'resultado' => 'sucesso',
        ]);

        $this->assertDatabaseCount('reuniao_liderancas', 1);

        $response = $this->patchJson("/api/compromissos/{$compromisso->id}", [
            'status' => 'cancelado',
            'titulo' => $compromisso->titulo,
            'data' => $compromisso->data->format('Y-m-d'),
        ]);

        $response->assertOk();

        // Deve deletar ReuniaoLideranca
        $this->assertDatabaseCount('reuniao_liderancas', 0);
    }

    /**
     * ✓ Participante tipo 'pessoa_desconhecida' — NÃO cria `ReuniaoLideranca`
     */
    public function test_nao_cria_reuniao_para_pessoa_desconhecida()
    {
        $compromisso = Compromisso::factory()
            ->for($this->deputado)
            ->create([
                'status' => 'confirmado',
                'data' => now()->format('Y-m-d'),
                'participantes' => [
                    [
                        'nome' => 'João da Silva',
                        'tipo' => 'pessoa_desconhecida',
                    ],
                ],
            ]);

        $response = $this->patchJson("/api/compromissos/{$compromisso->id}", [
            'status' => 'concluido',
            'titulo' => $compromisso->titulo,
            'data' => $compromisso->data->format('Y-m-d'),
        ]);

        $response->assertOk();

        // Não deve criar ReuniaoLideranca para pessoa_desconhecida
        $this->assertDatabaseCount('reuniao_liderancas', 0);
    }

    /**
     * ✓ Validação anti-IDOR: `lideranca_id` de outro deputado rejeitado (422)
     */
    public function test_rejeita_lideranca_de_outro_deputado()
    {
        $outroDeputado = Deputado::factory()->create();
        $outraLideranca = Lideranca::factory()
            ->for($outroDeputado)
            ->for($this->municipio)
            ->create();

        $response = $this->postJson('/api/compromissos', [
            'titulo' => 'Reunião suspeita',
            'data' => now()->addDay()->format('Y-m-d'),
            'status' => 'confirmado',
            'id_municipio' => $this->municipio->id_municipio,
            'participantes' => [
                [
                    'id' => $outraLideranca->id,
                    'nome' => $outraLideranca->nome,
                    'tipo' => 'lideranca',
                ],
            ],
        ]);

        // Deve rejeitar com 422 (validação falha)
        $response->assertUnprocessable();
        $response->assertJsonValidationErrors('participantes.0.id');
    }

    /**
     * ✓ Rota `/liderancas/por-municipio` retorna só lideranças do deputado
     */
    public function test_autocomplete_liderancas_por_municipio()
    {
        $outroDeputado = Deputado::factory()->create();
        Lideranca::factory()
            ->for($outroDeputado)
            ->for($this->municipio)
            ->count(2)
            ->create();

        $response = $this->getJson("/api/liderancas/por-municipio?id_municipio={$this->municipio->id_municipio}");

        $response->assertOk();
        $response->assertJsonStructure([
            'data' => [
                '*' => ['id', 'nome', 'funcao_id', 'classificacao_id'],
            ],
        ]);

        // Deve retornar apenas 1 liderança (a do deputado autenticado)
        $this->assertCount(1, $response->json('data'));
        $this->assertEquals($this->lideranca->id, $response->json('data.0.id'));
    }

    /**
     * ✓ UpdateOrCreate: múltiplas lideranças no mesmo compromisso
     */
    public function test_cria_multiplas_reunioes_lideranca()
    {
        $lideranca2 = Lideranca::factory()
            ->for($this->deputado)
            ->for($this->municipio)
            ->create();

        $compromisso = Compromisso::factory()
            ->for($this->deputado)
            ->create([
                'status' => 'confirmado',
                'data' => now()->format('Y-m-d'),
                'participantes' => [
                    [
                        'id' => $this->lideranca->id,
                        'nome' => $this->lideranca->nome,
                        'tipo' => 'lideranca',
                    ],
                    [
                        'id' => $lideranca2->id,
                        'nome' => $lideranca2->nome,
                        'tipo' => 'lideranca',
                    ],
                ],
            ]);

        $response = $this->patchJson("/api/compromissos/{$compromisso->id}", [
            'status' => 'concluido',
            'titulo' => $compromisso->titulo,
            'data' => $compromisso->data->format('Y-m-d'),
        ]);

        $response->assertOk();

        // Deve criar 2 ReuniaoLideranca
        $this->assertDatabaseCount('reuniao_liderancas', 2);
    }

    /**
     * ✓ UpdateOrCreate: idempotente (segunda conclusão não duplica)
     */
    public function test_update_or_create_e_idempotente()
    {
        $compromisso = Compromisso::factory()
            ->for($this->deputado)
            ->create([
                'status' => 'confirmado',
                'data' => now()->format('Y-m-d'),
                'participantes' => [
                    [
                        'id' => $this->lideranca->id,
                        'nome' => $this->lideranca->nome,
                        'tipo' => 'lideranca',
                    ],
                ],
            ]);

        // Primeira conclusão
        $this->patchJson("/api/compromissos/{$compromisso->id}", [
            'status' => 'concluido',
            'titulo' => $compromisso->titulo,
            'data' => $compromisso->data->format('Y-m-d'),
        ]);

        $this->assertDatabaseCount('reuniao_liderancas', 1);

        // Segunda conclusão (já estava concluído, mas vamos fazer update sem-op)
        $this->patchJson("/api/compromissos/{$compromisso->id}", [
            'status' => 'concluido',
            'titulo' => 'Novo título',
            'data' => $compromisso->data->format('Y-m-d'),
        ]);

        // Deve continuar com 1 (updateOrCreate não duplica)
        $this->assertDatabaseCount('reuniao_liderancas', 1);
    }

    /**
     * ✓ Validação de regras: participante sem nome é rejeitado
     */
    public function test_rejeita_participante_sem_nome()
    {
        $response = $this->postJson('/api/compromissos', [
            'titulo' => 'Reunião inválida',
            'data' => now()->addDay()->format('Y-m-d'),
            'status' => 'confirmado',
            'participantes' => [
                [
                    'id' => $this->lideranca->id,
                    'tipo' => 'lideranca',
                    // Falta nome
                ],
            ],
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors('participantes.0.nome');
    }

    /**
     * ✓ Validação de regras: tipo inválido é rejeitado
     */
    public function test_rejeita_tipo_de_participante_invalido()
    {
        $response = $this->postJson('/api/compromissos', [
            'titulo' => 'Reunião inválida',
            'data' => now()->addDay()->format('Y-m-d'),
            'status' => 'confirmado',
            'participantes' => [
                [
                    'nome' => 'João',
                    'tipo' => 'tipo_invalido',
                ],
            ],
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors('participantes.0.tipo');
    }
}
