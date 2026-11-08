<?php

namespace Tests\Feature;

use App\Models\CargoLideranca;
use App\Models\ClassificacaoLideranca;
use App\Models\Deputado;
use App\Models\User;
use App\Services\Estrategia\ClassificacaoEstrategicaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CriaGabineteDeTeste;
use Tests\TestCase;

/**
 * Cobre os dois novos endpoints do Mapa Estratégico (GET .../mapa e
 * GET .../{municipio}/resumo-mapa) e a classificação `status_estrategico`
 * compartilhada por ClassificacaoEstrategicaService — os mesmos limiares
 * usados também pelo overview() refatorado.
 */
class EstrategiaMapaEstrategicoTest extends TestCase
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

    private function criarUsuarioGabinete(Deputado $deputado, bool $comRoleAdmin = false): User
    {
        $user = User::factory()->create([
            'deputado_id' => $deputado->id,
            'ativo' => true,
        ]);

        if ($comRoleAdmin) {
            Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
            $user->assignRole('admin');
        }

        return $user;
    }

    private function inserirMunicipio(int $idMunicipio, ?int $emancipacaoDia = null, ?int $emancipacaoMes = null): void
    {
        DB::table('municipios')->insert([
            'id_municipio' => $idMunicipio,
            'nome' => 'Município Teste '.$idMunicipio,
            'populacao' => 50000,
            'emancipacao_dia' => $emancipacaoDia,
            'emancipacao_mes' => $emancipacaoMes,
        ]);
    }

    private function inserirEleitores(int $idMunicipio, int $ano, int $totalEleitores): void
    {
        DB::table('eleitores')->insert([
            'id_municipio' => $idMunicipio,
            'ano' => $ano,
            'total_eleitores' => $totalEleitores,
        ]);
    }

    private function inserirVotacao(Deputado $deputado, int $idMunicipio, int $ano, int $votos): void
    {
        DB::table('votacao')->insert([
            'ano' => $ano,
            'turno' => 1,
            'tipo_eleicao' => 'ordinaria',
            'id_eleicao' => $idMunicipio * 100 + $ano,
            'id_municipio' => $idMunicipio,
            'cargo' => 'deputado estadual',
            'sigla_partido' => 'AAA',
            'sequencial_candidato' => $idMunicipio * 100 + $ano,
            'titulo_eleitoral_candidato' => $deputado->titulo_eleitoral,
            'numero_candidato' => 12345,
            'votos' => $votos,
            'resultado' => 'eleito',
        ]);
    }

    private function inserirLideranca(Deputado $deputado, User $user, int $idMunicipio, string $alinhamento): void
    {
        $classificacao = ClassificacaoLideranca::where('slug', 'pessoal')->firstOrFail();
        $funcao = CargoLideranca::where('classificacao_id', $classificacao->id)
            ->where('slug', 'apoiador')
            ->firstOrFail();

        DB::table('liderancas')->insert([
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'id_municipio' => $idMunicipio,
            'classificacao_id' => $classificacao->id,
            'funcao_id' => $funcao->id,
            'nome' => 'Liderança Teste '.uniqid(),
            'alinhamento' => $alinhamento,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function inserirAcao(Deputado $deputado, User $user, int $idMunicipio, string $statusSlug = 'concluida', float $valor = 1000.0): void
    {
        $statusId = DB::table('status_acao')->where('slug', $statusSlug)->value('id');

        DB::table('acoes')->insert([
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'id_municipio' => $idMunicipio,
            'orgao_governo_id' => DB::table('orgaos_governo')->value('id'),
            'categoria_investimento_id' => DB::table('categorias_investimento')->value('id'),
            'tipo_acao_id' => DB::table('tipos_acao')->value('id'),
            'titulo' => 'Ação Teste '.uniqid(),
            'valor' => $valor,
            'ano' => 2023,
            'status_id' => $statusId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Insere votação de um "deputado" concorrente (outro titulo eleitoral) no
     * mesmo município/ano — usado para exercitar o eixo de competitividade.
     */
    private function inserirVotacaoConcorrente(int $idMunicipio, int $ano, int $votos, int $sequencial): void
    {
        DB::table('votacao')->insert([
            'ano' => $ano,
            'turno' => 1,
            'tipo_eleicao' => 'ordinaria',
            'id_eleicao' => $sequencial,
            'id_municipio' => $idMunicipio,
            'cargo' => 'deputado estadual',
            'sigla_partido' => 'BBB',
            'sequencial_candidato' => $sequencial,
            'titulo_eleitoral_candidato' => (string) $sequencial,
            'numero_candidato' => 54321,
            'votos' => $votos,
            'resultado' => 'eleito',
        ]);
    }

    /**
     * Extrai os nomes dos eixos presentes em `fatores`.
     *
     * @return array<int, string>
     */
    private function eixosDosFatores(array $fatores): array
    {
        return array_map(fn ($f) => $f['eixo'], $fatores);
    }

    private function itemDoMapa(array $mapa, int $idMunicipio): ?array
    {
        foreach ($mapa as $item) {
            if ($item['id_municipio'] === $idMunicipio) {
                return $item;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Limiares de classificação (status_estrategico)
    // ------------------------------------------------------------------

    public function test_status_forte_quando_penetracao_alta_e_alinhamento_favoravel(): void
    {
        $deputado = $this->criarDeputado('Deputado Forte');
        $user = $this->criarUsuarioGabinete($deputado);
        $idMunicipio = 9830001;

        $this->inserirMunicipio($idMunicipio);
        $this->inserirVotacao($deputado, $idMunicipio, 2022, 150); // 15% de penetração
        $this->inserirEleitores($idMunicipio, 2022, 1000);
        $this->inserirLideranca($deputado, $user, $idMunicipio, 'aliado');
        $this->inserirLideranca($deputado, $user, $idMunicipio, 'aliado');

        $this->actingAs($user, 'sanctum');

        $mapa = $this->getJson('/api/me/estrategia/municipios/mapa')->assertOk()->json();
        $item = $this->itemDoMapa($mapa, $idMunicipio);

        $this->assertNotNull($item);
        $this->assertSame('forte', $item['status_estrategico']);

        // O overview() (refatorado para usar o mesmo Service) precisa
        // concordar com o mapa — mesma fonte de verdade.
        $overview = $this->getJson("/api/me/estrategia/municipios/{$idMunicipio}/overview")->assertOk()->json();
        $this->assertSame('forte', $overview['status_estrategico']);
        $this->assertSame('Favorável', $overview['alinhamento_politico']);
    }

    public function test_status_crescimento_quando_tendencia_positiva_sem_forca_consolidada(): void
    {
        $deputado = $this->criarDeputado('Deputado Crescimento');
        $user = $this->criarUsuarioGabinete($deputado);
        $idMunicipio = 9830002;

        $this->inserirMunicipio($idMunicipio);
        $this->inserirVotacao($deputado, $idMunicipio, 2018, 100);
        $this->inserirVotacao($deputado, $idMunicipio, 2022, 150); // crescimento de 50%
        $this->inserirEleitores($idMunicipio, 2022, 3000); // 5% de penetração (abaixo dos 10% de "forte")
        $this->inserirLideranca($deputado, $user, $idMunicipio, 'aliado');
        $this->inserirLideranca($deputado, $user, $idMunicipio, 'oposicao'); // alinhamento Neutro

        $this->actingAs($user, 'sanctum');

        $mapa = $this->getJson('/api/me/estrategia/municipios/mapa')->assertOk()->json();
        $item = $this->itemDoMapa($mapa, $idMunicipio);

        $this->assertSame('crescimento', $item['status_estrategico']);
    }

    public function test_status_atencao_quando_alinhamento_desfavoravel_sem_sinal_critico(): void
    {
        $deputado = $this->criarDeputado('Deputado Atencao');
        $user = $this->criarUsuarioGabinete($deputado);
        $idMunicipio = 9830003;

        $this->inserirMunicipio($idMunicipio);
        $this->inserirVotacao($deputado, $idMunicipio, 2022, 150); // única eleição = Indefinido, sem crescimento
        $this->inserirEleitores($idMunicipio, 2022, 3000); // 5% de penetração (nem alta, nem abaixo do corte de 2%)
        $this->inserirLideranca($deputado, $user, $idMunicipio, 'aliado');
        $this->inserirLideranca($deputado, $user, $idMunicipio, 'oposicao');
        $this->inserirLideranca($deputado, $user, $idMunicipio, 'oposicao'); // Desfavorável

        $this->actingAs($user, 'sanctum');

        $mapa = $this->getJson('/api/me/estrategia/municipios/mapa')->assertOk()->json();
        $item = $this->itemDoMapa($mapa, $idMunicipio);

        $this->assertSame('atencao', $item['status_estrategico']);
    }

    public function test_status_critico_quando_penetracao_baixa_e_alinhamento_desfavoravel(): void
    {
        $deputado = $this->criarDeputado('Deputado Critico Penetracao');
        $user = $this->criarUsuarioGabinete($deputado);
        $idMunicipio = 9830004;

        $this->inserirMunicipio($idMunicipio);
        $this->inserirVotacao($deputado, $idMunicipio, 2022, 10); // 1% de penetração, abaixo do corte de 2%
        $this->inserirEleitores($idMunicipio, 2022, 1000);
        $this->inserirLideranca($deputado, $user, $idMunicipio, 'oposicao');
        $this->inserirLideranca($deputado, $user, $idMunicipio, 'oposicao');

        $this->actingAs($user, 'sanctum');

        $mapa = $this->getJson('/api/me/estrategia/municipios/mapa')->assertOk()->json();
        $item = $this->itemDoMapa($mapa, $idMunicipio);

        $this->assertSame('critico', $item['status_estrategico']);
    }

    public function test_status_critico_quando_queda_eleitoral_acentuada(): void
    {
        $deputado = $this->criarDeputado('Deputado Critico Queda');
        $user = $this->criarUsuarioGabinete($deputado);
        $idMunicipio = 9830005;

        $this->inserirMunicipio($idMunicipio);
        $this->inserirVotacao($deputado, $idMunicipio, 2018, 1000);
        $this->inserirVotacao($deputado, $idMunicipio, 2022, 700); // queda de 30% (> 15% de threshold)
        $this->inserirEleitores($idMunicipio, 2022, 2000);
        $this->inserirLideranca($deputado, $user, $idMunicipio, 'aliado');
        $this->inserirLideranca($deputado, $user, $idMunicipio, 'oposicao'); // Neutro — não é o alinhamento que decide aqui

        $this->actingAs($user, 'sanctum');

        $mapa = $this->getJson('/api/me/estrategia/municipios/mapa')->assertOk()->json();
        $item = $this->itemDoMapa($mapa, $idMunicipio);

        $this->assertSame('critico', $item['status_estrategico']);
    }

    public function test_status_sem_informacoes_quando_nenhum_eixo_disponivel(): void
    {
        // Guardrail (Fase 1): só cai em sem_informacoes quando NENHUM eixo
        // existe — sem histórico eleitoral, sem lideranças E sem ações.
        $deputado = $this->criarDeputado('Deputado Sem Nada');
        $user = $this->criarUsuarioGabinete($deputado);
        $idMunicipio = 9830006;

        $this->inserirMunicipio($idMunicipio);
        // Nenhuma votação, nenhuma liderança, nenhuma ação para o deputado.

        $this->actingAs($user, 'sanctum');

        $mapa = $this->getJson('/api/me/estrategia/municipios/mapa')->assertOk()->json();
        $item = $this->itemDoMapa($mapa, $idMunicipio);

        $this->assertSame('sem_informacoes', $item['status_estrategico']);
    }

    public function test_status_classifica_por_penetracao_mesmo_sem_liderancas(): void
    {
        // Aceite da Fase 1: município com histórico eleitoral mas SEM lideranças
        // NÃO pode mais cair em sem_informacoes — é classificado por penetração.
        $deputado = $this->criarDeputado('Deputado Sem Lideranca');
        $user = $this->criarUsuarioGabinete($deputado);
        $idMunicipio = 9830007;

        $this->inserirMunicipio($idMunicipio);
        $this->inserirVotacao($deputado, $idMunicipio, 2022, 100); // 10% de penetração
        $this->inserirEleitores($idMunicipio, 2022, 1000);
        // Sem nenhuma liderança cadastrada.

        $this->actingAs($user, 'sanctum');

        $mapa = $this->getJson('/api/me/estrategia/municipios/mapa')->assertOk()->json();
        $item = $this->itemDoMapa($mapa, $idMunicipio);

        $this->assertNotSame('sem_informacoes', $item['status_estrategico']);
        // Penetração de 10% (satura a sub-nota) é o único eixo presente -> forte.
        $this->assertSame('forte', $item['status_estrategico']);
    }

    // ------------------------------------------------------------------
    // Escopo por deputado
    // ------------------------------------------------------------------

    public function test_mapa_isola_status_e_selecao_por_deputado(): void
    {
        $deputadoA = $this->criarDeputado('Deputado A Mapa');
        $userA = $this->criarUsuarioGabinete($deputadoA);

        $deputadoB = $this->criarDeputado('Deputado B Mapa');
        $userB = $this->criarUsuarioGabinete($deputadoB);

        $idMunicipio = 9830010;
        $this->inserirMunicipio($idMunicipio);

        // Só o deputado A tem dados e selecionou o município na estratégia.
        $this->inserirVotacao($deputadoA, $idMunicipio, 2022, 150);
        $this->inserirEleitores($idMunicipio, 2022, 1000);
        $this->inserirLideranca($deputadoA, $userA, $idMunicipio, 'aliado');
        $this->inserirLideranca($deputadoA, $userA, $idMunicipio, 'aliado');

        DB::table('user_municipios')->insert([
            'user_id' => $userA->id,
            'deputado_id' => $deputadoA->id,
            'id_municipio' => $idMunicipio,
        ]);

        $this->actingAs($userA, 'sanctum');
        $mapaA = $this->getJson('/api/me/estrategia/municipios/mapa')->assertOk()->json();
        $itemA = $this->itemDoMapa($mapaA, $idMunicipio);

        $this->assertSame('forte', $itemA['status_estrategico']);
        $this->assertTrue($itemA['na_estrategia']);

        $this->actingAs($userB, 'sanctum');
        $mapaB = $this->getJson('/api/me/estrategia/municipios/mapa')->assertOk()->json();
        $itemB = $this->itemDoMapa($mapaB, $idMunicipio);

        // Deputado B não tem nenhum dado próprio no mesmo município global —
        // não pode herdar o status nem a seleção do deputado A.
        $this->assertNotNull($itemB);
        $this->assertSame('sem_informacoes', $itemB['status_estrategico']);
        $this->assertFalse($itemB['na_estrategia']);
    }

    public function test_resumo_mapa_nao_vaza_dados_de_outro_deputado(): void
    {
        $deputadoA = $this->criarDeputado('Deputado A Resumo');
        $userA = $this->criarUsuarioGabinete($deputadoA);

        $deputadoB = $this->criarDeputado('Deputado B Resumo');
        $userB = $this->criarUsuarioGabinete($deputadoB);

        $idMunicipio = 9830011;
        $this->inserirMunicipio($idMunicipio);

        $this->inserirVotacao($deputadoA, $idMunicipio, 2022, 150);
        $this->inserirEleitores($idMunicipio, 2022, 1000);
        $this->inserirLideranca($deputadoA, $userA, $idMunicipio, 'aliado');
        $this->inserirLideranca($deputadoA, $userA, $idMunicipio, 'aliado');
        $this->inserirLideranca($deputadoA, $userA, $idMunicipio, 'aliado');

        $this->actingAs($userA, 'sanctum');
        $resumoA = $this->getJson("/api/me/estrategia/municipios/{$idMunicipio}/resumo-mapa")->assertOk()->json();
        $this->assertSame(3, $resumoA['total_liderancas']);
        $this->assertSame('forte', $resumoA['status_estrategico']);

        $this->actingAs($userB, 'sanctum');
        $resumoB = $this->getJson("/api/me/estrategia/municipios/{$idMunicipio}/resumo-mapa")->assertOk()->json();
        $this->assertSame(0, $resumoB['total_liderancas']);
        $this->assertSame(0, $resumoB['total_acoes']);
        $this->assertSame('sem_informacoes', $resumoB['status_estrategico']);
    }

    public function test_resumo_mapa_municipio_inexistente_retorna_404(): void
    {
        $deputado = $this->criarDeputado('Deputado 404');
        $user = $this->criarUsuarioGabinete($deputado);

        $this->actingAs($user, 'sanctum');

        $this->getJson('/api/me/estrategia/municipios/9999999/resumo-mapa')
            ->assertStatus(404);
    }

    public function test_resumo_mapa_retorna_estrutura_esperada_com_aniversario(): void
    {
        $deputado = $this->criarDeputado('Deputado Estrutura Resumo');
        $user = $this->criarUsuarioGabinete($deputado);
        $idMunicipio = 9830012;

        $hoje = now();
        $this->inserirMunicipio($idMunicipio, (int) $hoje->format('d'), (int) $hoje->format('m'));

        $this->actingAs($user, 'sanctum');

        $response = $this->getJson("/api/me/estrategia/municipios/{$idMunicipio}/resumo-mapa");

        $response->assertOk();
        $response->assertJsonStructure([
            'id_municipio',
            'nome',
            'populacao',
            'total_eleitores',
            'total_liderancas',
            'total_acoes',
            'status_estrategico',
            'proxima_data_aniversario',
            'dias_ate_aniversario',
        ]);
        $this->assertSame(0, $response->json('dias_ate_aniversario'));
        $this->assertSame('sem_informacoes', $response->json('status_estrategico'));
    }

    // ------------------------------------------------------------------
    // Cache e invalidação
    // ------------------------------------------------------------------

    public function test_cache_do_mapa_e_invalidado_ao_criar_lideranca(): void
    {
        $deputado = $this->criarDeputado('Deputado Cache Mapa');
        $user = $this->criarUsuarioGabinete($deputado, comRoleAdmin: true);
        $idMunicipio = 9830020;

        $this->inserirMunicipio($idMunicipio);
        $this->inserirVotacao($deputado, $idMunicipio, 2022, 30); // 3% de penetração (sub-nota baixa)
        $this->inserirEleitores($idMunicipio, 2022, 1000);
        // Sem lideranças ainda: único eixo é a penetração baixa -> critico.

        $this->actingAs($user, 'sanctum');

        $mapaAntes = $this->getJson('/api/me/estrategia/municipios/mapa')->assertOk()->json();
        $this->assertSame('critico', $this->itemDoMapa($mapaAntes, $idMunicipio)['status_estrategico']);

        $classificacao = ClassificacaoLideranca::where('slug', 'pessoal')->firstOrFail();
        $funcao = CargoLideranca::where('classificacao_id', $classificacao->id)->where('slug', 'apoiador')->firstOrFail();

        // Cria a liderança pelo endpoint real (não inserção direta) para
        // exercitar o wiring de CacheHelper::invalidarMapaEstrategico
        // adicionado em LiderancaController::store().
        $this->postJson('/api/liderancas', [
            'id_municipio' => $idMunicipio,
            'classificacao_id' => $classificacao->id,
            'funcao_id' => $funcao->id,
            'nome' => 'Liderança Nova',
            'alinhamento' => 'aliado',
        ])->assertCreated();

        $mapaDepois = $this->getJson('/api/me/estrategia/municipios/mapa')->assertOk()->json();

        // Se a invalidação não tivesse acontecido, o mapa continuaria
        // mostrando o valor cacheado antigo (critico) em vez de refletir a
        // nova liderança aliada, que soma o eixo de alinhamento favorável e
        // eleva o score para a faixa de crescimento.
        $this->assertSame('crescimento', $this->itemDoMapa($mapaDepois, $idMunicipio)['status_estrategico']);
    }

    public function test_mapa_responde_estrutura_esperada_por_item(): void
    {
        $deputado = $this->criarDeputado('Deputado Estrutura Mapa');
        $user = $this->criarUsuarioGabinete($deputado);
        $idMunicipio = 9830021;

        $this->inserirMunicipio($idMunicipio);

        $this->actingAs($user, 'sanctum');

        $response = $this->getJson('/api/me/estrategia/municipios/mapa');

        $response->assertOk();
        $response->assertJsonStructure([
            '*' => ['id_municipio', 'nome', 'status_estrategico', 'na_estrategia'],
        ]);
    }

    public function test_mapa_nao_vaza_campos_novos_do_service(): void
    {
        // O contrato do mapa (MapaEstrategicoResource) tem exatamente 4 chaves.
        // Os campos aditivos do service (confianca/fatores/dados_faltantes/
        // sugestao) NÃO podem vazar para o mapa.
        $deputado = $this->criarDeputado('Deputado Contrato Mapa');
        $user = $this->criarUsuarioGabinete($deputado);
        $idMunicipio = 9830030;

        $this->inserirMunicipio($idMunicipio);
        $this->inserirVotacao($deputado, $idMunicipio, 2022, 150);
        $this->inserirEleitores($idMunicipio, 2022, 1000);
        $this->inserirLideranca($deputado, $user, $idMunicipio, 'aliado');

        $this->actingAs($user, 'sanctum');

        $item = $this->itemDoMapa($this->getJson('/api/me/estrategia/municipios/mapa')->assertOk()->json(), $idMunicipio);

        $this->assertSame(
            ['id_municipio', 'nome', 'status_estrategico', 'na_estrategia'],
            array_keys($item)
        );
    }

    // ------------------------------------------------------------------
    // Fase 2 — confiança, dados faltantes e fatores
    // ------------------------------------------------------------------

    public function test_confianca_alta_e_sem_dados_faltantes_quando_municipio_completo(): void
    {
        $deputado = $this->criarDeputado('Deputado Completo');
        $user = $this->criarUsuarioGabinete($deputado);
        $idMunicipio = 9830040;

        $this->inserirMunicipio($idMunicipio);
        $this->inserirVotacao($deputado, $idMunicipio, 2018, 100);
        $this->inserirVotacao($deputado, $idMunicipio, 2022, 150);
        $this->inserirEleitores($idMunicipio, 2022, 1000);
        $this->inserirLideranca($deputado, $user, $idMunicipio, 'aliado');
        $this->inserirLideranca($deputado, $user, $idMunicipio, 'aliado');
        $this->inserirLideranca($deputado, $user, $idMunicipio, 'aliado');
        $this->inserirAcao($deputado, $user, $idMunicipio, 'concluida');
        $this->inserirAcao($deputado, $user, $idMunicipio, 'concluida');
        $this->inserirAcao($deputado, $user, $idMunicipio, 'em_execucao');

        $this->actingAs($user, 'sanctum');

        $overview = $this->getJson("/api/me/estrategia/municipios/{$idMunicipio}/overview")->assertOk()->json();

        $this->assertSame('alta', $overview['confianca']);
        $this->assertSame([], $overview['dados_faltantes']);
        $this->assertNotEmpty($overview['sugestao']);
        // Todos os eixos disponíveis contribuíram (menos competitividade, que
        // exige mais de um deputado no município).
        $eixos = $this->eixosDosFatores($overview['fatores']);
        $this->assertContains('penetracao', $eixos);
        $this->assertContains('tendencia', $eixos);
        $this->assertContains('alinhamento', $eixos);
        $this->assertContains('presenca', $eixos);
    }

    public function test_confianca_reduzida_e_dados_faltantes_quando_faltam_liderancas_e_acoes(): void
    {
        $deputado = $this->criarDeputado('Deputado Incompleto');
        $user = $this->criarUsuarioGabinete($deputado);
        $idMunicipio = 9830041;

        $this->inserirMunicipio($idMunicipio);
        $this->inserirVotacao($deputado, $idMunicipio, 2022, 150);
        $this->inserirEleitores($idMunicipio, 2022, 1000);
        // Sem lideranças, sem ações.

        $this->actingAs($user, 'sanctum');

        $overview = $this->getJson("/api/me/estrategia/municipios/{$idMunicipio}/overview")->assertOk()->json();

        $this->assertNotSame('alta', $overview['confianca']);
        $this->assertContains('liderancas', $overview['dados_faltantes']);
        $this->assertContains('acoes', $overview['dados_faltantes']);
        $this->assertNotContains('historico_eleitoral', $overview['dados_faltantes']);
    }

    // ------------------------------------------------------------------
    // Fase 3 — score ponderado
    // ------------------------------------------------------------------

    public function test_queda_acentuada_forca_critico_mesmo_com_penetracao_media(): void
    {
        $deputado = $this->criarDeputado('Deputado Queda Score');
        $user = $this->criarUsuarioGabinete($deputado);
        $idMunicipio = 9830050;

        $this->inserirMunicipio($idMunicipio);
        $this->inserirVotacao($deputado, $idMunicipio, 2018, 250);
        $this->inserirVotacao($deputado, $idMunicipio, 2022, 200); // queda de 20% (>15%)
        $this->inserirEleitores($idMunicipio, 2022, 4000); // 5% de penetração (média)
        $this->inserirLideranca($deputado, $user, $idMunicipio, 'aliado');

        $this->actingAs($user, 'sanctum');

        $item = $this->itemDoMapa($this->getJson('/api/me/estrategia/municipios/mapa')->assertOk()->json(), $idMunicipio);

        $this->assertSame('critico', $item['status_estrategico']);
    }

    public function test_penetracao_alta_sem_liderancas_nao_e_sem_informacoes(): void
    {
        $deputado = $this->criarDeputado('Deputado Penetracao 12');
        $user = $this->criarUsuarioGabinete($deputado);
        $idMunicipio = 9830051;

        $this->inserirMunicipio($idMunicipio);
        $this->inserirVotacao($deputado, $idMunicipio, 2022, 120); // 12% de penetração
        $this->inserirEleitores($idMunicipio, 2022, 1000);
        // Sem lideranças.

        $this->actingAs($user, 'sanctum');

        $item = $this->itemDoMapa($this->getJson('/api/me/estrategia/municipios/mapa')->assertOk()->json(), $idMunicipio);

        $this->assertContains($item['status_estrategico'], ['forte', 'crescimento']);
    }

    // ------------------------------------------------------------------
    // Fase 4 — competitividade e presença
    // ------------------------------------------------------------------

    public function test_competitividade_entra_como_fator_com_multiplos_deputados(): void
    {
        $deputado = $this->criarDeputado('Deputado Competitivo');
        $user = $this->criarUsuarioGabinete($deputado);
        $idMunicipio = 9830060;

        $this->inserirMunicipio($idMunicipio);
        $this->inserirVotacao($deputado, $idMunicipio, 2022, 400); // deputado autenticado
        $this->inserirEleitores($idMunicipio, 2022, 1000);
        // Dois deputados concorrentes no mesmo município/ano.
        $this->inserirVotacaoConcorrente($idMunicipio, 2022, 300, 777001);
        $this->inserirVotacaoConcorrente($idMunicipio, 2022, 100, 777002);

        $this->actingAs($user, 'sanctum');

        $overview = $this->getJson("/api/me/estrategia/municipios/{$idMunicipio}/overview")->assertOk()->json();

        $this->assertContains('competitividade', $this->eixosDosFatores($overview['fatores']));
    }

    public function test_competitividade_ausente_quando_deputado_e_o_unico(): void
    {
        $deputado = $this->criarDeputado('Deputado Sozinho');
        $user = $this->criarUsuarioGabinete($deputado);
        $idMunicipio = 9830061;

        $this->inserirMunicipio($idMunicipio);
        $this->inserirVotacao($deputado, $idMunicipio, 2022, 400);
        $this->inserirEleitores($idMunicipio, 2022, 1000);

        $this->actingAs($user, 'sanctum');

        $overview = $this->getJson("/api/me/estrategia/municipios/{$idMunicipio}/overview")->assertOk()->json();

        $this->assertNotContains('competitividade', $this->eixosDosFatores($overview['fatores']));
    }

    public function test_presenca_entra_como_fator_quando_ha_acoes(): void
    {
        $deputado = $this->criarDeputado('Deputado Presenca');
        $user = $this->criarUsuarioGabinete($deputado);
        $idMunicipio = 9830062;

        $this->inserirMunicipio($idMunicipio);
        $this->inserirVotacao($deputado, $idMunicipio, 2022, 150);
        $this->inserirEleitores($idMunicipio, 2022, 1000);
        $this->inserirAcao($deputado, $user, $idMunicipio, 'concluida');
        $this->inserirAcao($deputado, $user, $idMunicipio, 'em_execucao');

        $this->actingAs($user, 'sanctum');

        $overview = $this->getJson("/api/me/estrategia/municipios/{$idMunicipio}/overview")->assertOk()->json();

        $this->assertContains('presenca', $this->eixosDosFatores($overview['fatores']));
        $this->assertNotContains('acoes', $overview['dados_faltantes']);
    }

    public function test_municipio_com_apenas_acoes_e_classificado_e_nao_sem_informacoes(): void
    {
        $deputado = $this->criarDeputado('Deputado So Acoes');
        $user = $this->criarUsuarioGabinete($deputado);
        $idMunicipio = 9830063;

        $this->inserirMunicipio($idMunicipio);
        // Sem votação, sem lideranças — só ações.
        $this->inserirAcao($deputado, $user, $idMunicipio, 'concluida');
        $this->inserirAcao($deputado, $user, $idMunicipio, 'em_execucao');

        $this->actingAs($user, 'sanctum');

        $item = $this->itemDoMapa($this->getJson('/api/me/estrategia/municipios/mapa')->assertOk()->json(), $idMunicipio);

        $this->assertNotSame('sem_informacoes', $item['status_estrategico']);
    }

    // ------------------------------------------------------------------
    // Fase 4 — teste de caracterização (reclassificação em massa)
    // ------------------------------------------------------------------

    public function test_caracterizacao_reclassifica_municipios_antes_sem_informacoes(): void
    {
        $deputado = $this->criarDeputado('Deputado Caracterizacao');
        $user = $this->criarUsuarioGabinete($deputado);

        // Perfis controlados:
        $mBoth = 9830070;     // história + lideranças -> classificado (antes e depois)
        $mHist = 9830071;     // só história          -> antes sem_info, depois classificado
        $mLid = 9830072;      // só lideranças        -> antes sem_info, depois classificado
        $mAcoes = 9830073;    // só ações             -> antes sem_info, depois classificado
        $mNada = 9830074;     // nada                 -> sem_info nos dois

        foreach ([$mBoth, $mHist, $mLid, $mAcoes, $mNada] as $id) {
            $this->inserirMunicipio($id);
        }

        $this->inserirVotacao($deputado, $mBoth, 2022, 150);
        $this->inserirEleitores($mBoth, 2022, 1000);
        $this->inserirLideranca($deputado, $user, $mBoth, 'aliado');

        $this->inserirVotacao($deputado, $mHist, 2022, 150);
        $this->inserirEleitores($mHist, 2022, 1000);

        $this->inserirLideranca($deputado, $user, $mLid, 'aliado');

        $this->inserirAcao($deputado, $user, $mAcoes, 'concluida');

        $service = app(ClassificacaoEstrategicaService::class);
        $lote = $service->calcularEmLote($deputado);

        $meusIds = [$mBoth, $mHist, $mLid, $mAcoes, $mNada];

        $antesSemInfo = 0; // reimplementa o guardrail ANTIGO (AND de eixos)
        $depoisSemInfo = 0;
        $movidos = 0;

        foreach ($meusIds as $id) {
            $linha = $lote[$id];

            // Guardrail antigo: sem história OU sem lideranças -> sem_informacoes.
            $semHistorico = $linha['potencial_eleitoral'] === 'Sem histórico';
            $statusAntigo = ($semHistorico || $linha['liderancas_total'] === 0)
                ? 'sem_informacoes'
                : $linha['status_estrategico'];

            if ($statusAntigo === 'sem_informacoes') {
                $antesSemInfo++;
            }

            if ($linha['status_estrategico'] === 'sem_informacoes') {
                $depoisSemInfo++;
            }

            if ($statusAntigo === 'sem_informacoes' && $linha['status_estrategico'] !== 'sem_informacoes') {
                $movidos++;
            }
        }

        // Antes: 4 dos 5 seriam sem_informacoes (todos menos mBoth).
        $this->assertSame(4, $antesSemInfo);
        // Depois: só o município totalmente vazio permanece sem_informacoes.
        $this->assertSame(1, $depoisSemInfo);
        $this->assertSame('sem_informacoes', $lote[$mNada]['status_estrategico']);
        // 3 municípios com pelo menos um eixo saíram de sem_informacoes.
        $this->assertSame(3, $movidos);
    }
}
