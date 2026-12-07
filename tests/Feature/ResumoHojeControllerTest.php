<?php

namespace Tests\Feature;

use App\Models\Acao;
use App\Models\CargoLideranca;
use App\Models\CategoriaInvestimento;
use App\Models\Deputado;
use App\Models\Lideranca;
use App\Models\Municipio;
use App\Models\Noticia;
use App\Models\NoticiaRelevancia;
use App\Models\OrgaoGoverno;
use App\Models\RadarFonte;
use App\Models\StatusAcao;
use App\Models\TipoAcao;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CriaGabineteDeTeste;
use Tests\TestCase;

class ResumoHojeControllerTest extends TestCase
{
    use CriaGabineteDeTeste;
    use DatabaseTransactions;

    private ?RadarFonte $fonte = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Isola do dado real seedado (MunicipioEmancipacaoSeeder): cada teste
        // define só as emancipações que precisa. Revertido pelo rollback da
        // transação de teste.
        Municipio::query()->update([
            'emancipacao_dia' => null,
            'emancipacao_mes' => null,
        ]);
    }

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

    private function criarAcao(Deputado $deputado, User $user, ?Carbon $updatedAt = null): Acao
    {
        $acao = Acao::create([
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'id_municipio' => Municipio::query()->value('id_municipio'),
            'orgao_governo_id' => OrgaoGoverno::query()->value('id'),
            'categoria_investimento_id' => CategoriaInvestimento::query()->value('id'),
            'tipo_acao_id' => TipoAcao::query()->value('id'),
            'status_id' => StatusAcao::query()->value('id'),
            'titulo' => 'Ação de teste',
            'valor' => 1000,
            'ano' => 2027,
        ]);

        if ($updatedAt !== null) {
            // Força a data de movimentação sem disparar os timestamps do Eloquent.
            DB::table('acoes')->where('id', $acao->id)->update([
                'created_at' => $updatedAt,
                'updated_at' => $updatedAt,
            ]);
        }

        return $acao;
    }

    private function criarLideranca(Deputado $deputado, User $user, string $dataNascimento): Lideranca
    {
        $cargo = CargoLideranca::query()->first();

        return Lideranca::create([
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'id_municipio' => Municipio::query()->value('id_municipio'),
            'classificacao_id' => $cargo->classificacao_id,
            'funcao_id' => $cargo->id,
            'nome' => 'Fulano '.uniqid(),
            'telefone' => '11999990000',
            'data_nascimento' => $dataNascimento,
            'alinhamento' => 'aliado',
        ]);
    }

    private function fonte(): RadarFonte
    {
        if ($this->fonte === null) {
            $this->fonte = new RadarFonte;
            $this->fonte->fill([
                'nome' => 'Veículo de Teste',
                'url_site' => 'https://noticia.test',
                'url_feed' => 'https://noticia.test/feed',
                'dominio' => 'noticia.test',
                'categoria' => 'politica',
                'abrangencia' => 'estadual',
                'ativo' => true,
                'bloqueada' => false,
            ]);
            $this->fonte->save();
        }

        return $this->fonte;
    }

    private function criarCitacao(Deputado $deputado, string $tipoMatch, Carbon $publicadoEm, string $status = 'auto'): void
    {
        $noticia = new Noticia;
        $noticia->fill([
            'titulo' => 'Notícia '.uniqid(),
            'url_canonica' => 'https://noticia.test/'.uniqid(),
            'fonte_nome' => 'Veículo',
            'fonte_dominio' => 'noticia.test',
            'publicado_em' => $publicadoEm,
        ]);
        $noticia->radar_fonte_id = $this->fonte()->id;
        $noticia->save();

        $rel = new NoticiaRelevancia;
        $rel->noticia_id = $noticia->id;
        $rel->deputado_id = $deputado->id;
        $rel->tipo_match = $tipoMatch;
        $rel->termo = 'termo';
        $rel->score = 10;
        $rel->status = $status;
        $rel->publicado_em = $publicadoEm;
        $rel->save();
    }

    public function test_conta_cada_metrica_de_hoje_e_ignora_outros_dias(): void
    {
        $hoje = now();
        $deputado = $this->criarDeputado('Deputado Resumo');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);

        // --- Compromissos: 2 hoje, 1 ontem (não conta) ---------------------
        DB::table('compromissos')->insert([
            ['deputado_id' => $deputado->id, 'user_id' => $user->id, 'titulo' => 'C1', 'data' => $hoje->toDateString(), 'status' => 'confirmado', 'created_at' => now(), 'updated_at' => now()],
            ['deputado_id' => $deputado->id, 'user_id' => $user->id, 'titulo' => 'C2', 'data' => $hoje->toDateString(), 'status' => 'aguardando', 'created_at' => now(), 'updated_at' => now()],
            ['deputado_id' => $deputado->id, 'user_id' => $user->id, 'titulo' => 'C3', 'data' => $hoje->copy()->subDay()->toDateString(), 'status' => 'confirmado', 'created_at' => now(), 'updated_at' => now()],
        ]);

        // --- Aniversários: 1 liderança hoje + 1 município (user_municipios) hoje.
        // Liderança de outro dia e município de outro dia não contam.
        $this->criarLideranca($deputado, $user, Carbon::create(1984, $hoje->month, $hoje->day)->toDateString());
        $this->criarLideranca($deputado, $user, $hoje->copy()->addDay()->format('Y-m-d'));

        $municipios = Municipio::query()->orderBy('id_municipio')->limit(2)->get();
        $muniHoje = $municipios[0];
        $muniOutroDia = $municipios[1];

        Municipio::where('id_municipio', $muniHoje->id_municipio)
            ->update(['emancipacao_dia' => $hoje->day, 'emancipacao_mes' => $hoje->month]);
        Municipio::where('id_municipio', $muniOutroDia->id_municipio)
            ->update(['emancipacao_dia' => $hoje->copy()->addDay()->day, 'emancipacao_mes' => $hoje->copy()->addDay()->month]);

        $deputado->municipios()->sync([
            $muniHoje->id_municipio => ['user_id' => $user->id],
            $muniOutroDia->id_municipio => ['user_id' => $user->id],
        ]);

        // --- Citações do nome: 1 hoje. Nome antigo, município hoje e descartada
        // hoje NÃO contam.
        $this->criarCitacao($deputado, 'nome', $hoje->copy());
        $this->criarCitacao($deputado, 'nome', $hoje->copy()->subDays(3));
        $this->criarCitacao($deputado, 'municipio', $hoje->copy());
        $this->criarCitacao($deputado, 'nome', $hoje->copy(), 'descartada');

        // --- Processos: 1 ação movimentada hoje, 1 há 2 dias (não conta) ----
        $this->criarAcao($deputado, $user);
        $this->criarAcao($deputado, $user, $hoje->copy()->subDays(2));

        $this->actingAs($user, 'sanctum');

        $response = $this->getJson('/api/me/resumo-hoje');

        $response->assertOk()->assertExactJson([
            'compromissos' => 2,
            'aniversarios' => 2,
            'citacoes_nome' => 1,
            'processos' => 1,
        ]);
    }

    public function test_nao_vaza_contadores_de_outro_deputado(): void
    {
        $hoje = now();

        $deputado = $this->criarDeputado('Deputado Dono');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);

        $outro = $this->criarDeputado('Outro Deputado');
        $outroUser = User::factory()->create(['deputado_id' => $outro->id, 'ativo' => true]);

        // Tudo de HOJE, mas pertencente ao OUTRO deputado.
        DB::table('compromissos')->insert([
            'deputado_id' => $outro->id, 'user_id' => $outroUser->id, 'titulo' => 'Alheio', 'data' => $hoje->toDateString(), 'status' => 'confirmado', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->criarLideranca($outro, $outroUser, Carbon::create(1984, $hoje->month, $hoje->day)->toDateString());
        $this->criarCitacao($outro, 'nome', $hoje->copy());
        $this->criarAcao($outro, $outroUser);

        // Município com emancipação HOJE, porém em user_municipios do OUTRO
        // deputado — não pode aparecer para o nosso usuário.
        $municipio = Municipio::query()->orderBy('id_municipio')->first();
        Municipio::where('id_municipio', $municipio->id_municipio)
            ->update(['emancipacao_dia' => $hoje->day, 'emancipacao_mes' => $hoje->month]);
        $outro->municipios()->sync([
            $municipio->id_municipio => ['user_id' => $outroUser->id],
        ]);

        $this->actingAs($user, 'sanctum');

        $this->getJson('/api/me/resumo-hoje')
            ->assertOk()
            ->assertExactJson([
                'compromissos' => 0,
                'aniversarios' => 0,
                'citacoes_nome' => 0,
                'processos' => 0,
            ]);
    }

    public function test_sem_dados_hoje_retorna_tudo_zero(): void
    {
        $deputado = $this->criarDeputado('Deputado Vazio');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);

        $this->actingAs($user, 'sanctum');

        $this->getJson('/api/me/resumo-hoje')
            ->assertOk()
            ->assertExactJson([
                'compromissos' => 0,
                'aniversarios' => 0,
                'citacoes_nome' => 0,
                'processos' => 0,
            ]);
    }

    public function test_exige_autenticacao(): void
    {
        $this->getJson('/api/me/resumo-hoje')->assertStatus(401);
    }
}
