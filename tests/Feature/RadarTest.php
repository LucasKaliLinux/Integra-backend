<?php

namespace Tests\Feature;

use App\Models\Deputado;
use App\Models\Noticia;
use App\Models\NoticiaRelevancia;
use App\Models\RadarFonte;
use App\Models\User;
use App\Services\NoticiaIngestService;
use App\Support\SafeHttpException;
use App\Support\SafeHttpGuard;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CriaGabineteDeTeste;
use Tests\TestCase;

class RadarTest extends TestCase
{
    use CriaGabineteDeTeste;
    use DatabaseTransactions;

    private const FEED_URL = 'https://feeds.radar-teste.local/feed';

    protected function setUp(): void
    {
        parent::setUp();

        // Slate limpa: o banco de dev pode conter notícias reais (ex.: do spike do
        // Radar). Como a política regional é GLOBAL, elas apareceriam no feed de
        // qualquer deputado e furariam os assertJsonCount/contagens. Removido
        // DENTRO da transação do teste (DatabaseTransactions faz rollback no fim),
        // então os dados reais do banco são preservados. As relevâncias somem por
        // cascade (FK noticia_id cascadeOnDelete).
        Noticia::query()->delete();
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

    private function criarMunicipio(string $nome, int $codigo = 2999001): int
    {
        // id_municipio é o código IBGE (coluna sem AUTO_INCREMENT). Insere via
        // query builder — o Model Municipio tem incrementing=true e zeraria a PK.
        // Códigos de teste ficam ACIMA do maior IBGE-BA real (2933604) p/ não
        // colidir com os 417 municípios de verdade já carregados no banco.
        DB::table('municipios')->insert([
            'id_municipio' => $codigo,
            'nome' => $nome,
            'populacao' => 1000,
        ]);

        return $codigo;
    }

    private function criarFonte(string $abrangencia = 'estadual'): RadarFonte
    {
        $fonte = new RadarFonte;
        $fonte->fill([
            'nome' => 'Veículo de Teste',
            'url_site' => 'https://feeds.radar-teste.local',
            'url_feed' => self::FEED_URL,
            'dominio' => 'radar-teste.local',
            'categoria' => 'politica',
            'abrangencia' => $abrangencia,
            'ativo' => true,
            'bloqueada' => false,
        ]);
        $fonte->save();

        return $fonte;
    }

    private function rssDeTeste(string $termoMunicipio): string
    {
        // 3 itens: (1) casa pelo município e tem imagem no feed;
        // (2) não casa; (3) contém o termo como SUBSTRING (sem fronteira de
        // palavra) e NÃO deve casar.
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:media="http://search.yahoo.com/mrss/" xmlns:content="http://purl.org/rss/1.0/modules/content/">
  <channel>
    <title>Veículo de Teste</title>
    <item>
      <title>Prefeitura de {$termoMunicipio} anuncia novas obras</title>
      <link>https://radar-teste.local/noticia/obras-em-{$termoMunicipio}</link>
      <description><![CDATA[<p>A cidade recebeu investimentos.</p>]]></description>
      <pubDate>Tue, 01 Dec 2026 10:00:00 +0000</pubDate>
      <media:content url="https://img.radar-teste.local/foto-grande.jpg" type="image/jpeg" />
    </item>
    <item>
      <title>Economia nacional cresce no trimestre</title>
      <link>https://radar-teste.local/noticia/economia-nacional</link>
      <description>Indicadores gerais do país.</description>
      <pubDate>Mon, 01 Dec 2026 09:00:00 +0000</pubDate>
    </item>
    <item>
      <title>{$termoMunicipio}stan declara independência</title>
      <link>https://radar-teste.local/noticia/substring-nao-casa</link>
      <description>Teste de fronteira de palavra.</description>
      <pubDate>Mon, 01 Dec 2026 08:00:00 +0000</pubDate>
    </item>
  </channel>
</rss>
XML;
    }

    public function test_ingestao_casa_por_municipio_com_fronteira_de_palavra_e_puxa_imagem_do_feed(): void
    {
        $deputado = $this->criarDeputado('Deputado Radar');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $codigoMunicipio = $this->criarMunicipio('Zorgnopolis');
        $deputado->municipios()->attach($codigoMunicipio, ['user_id' => $user->id]);

        $fonte = $this->criarFonte();

        Http::fake([
            self::FEED_URL => Http::response($this->rssDeTeste('Zorgnopolis'), 200, [
                'Content-Type' => 'application/rss+xml',
            ]),
        ]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        // Lê 3 itens, mas só 1 casa (município com fronteira de palavra).
        $this->assertSame(3, $stats['itens_lidos']);
        $this->assertSame(1, $stats['itens_casados']);
        $this->assertSame(1, $stats['noticias_novas']);

        $noticia = Noticia::where('radar_fonte_id', $fonte->id)->sole();
        $this->assertStringContainsString('Zorgnopolis', $noticia->titulo);
        $this->assertSame('https://img.radar-teste.local/foto-grande.jpg', $noticia->imagem_url);
        $this->assertSame('politica', $noticia->categoria);

        // Relevância correta: tipo município, termo e deputado certos.
        $relevancia = NoticiaRelevancia::where('noticia_id', $noticia->id)->sole();
        $this->assertSame($deputado->id, $relevancia->deputado_id);
        $this->assertSame('municipio', $relevancia->tipo_match);
        $this->assertSame('Zorgnopolis', $relevancia->termo);

        // O item "Zorgnopolisstan" (substring) não pode ter gerado notícia.
        $this->assertDatabaseMissing('noticias', [
            'url_canonica' => 'https://radar-teste.local/noticia/substring-nao-casa',
        ]);
    }

    public function test_dedupe_por_url_canonica_nao_duplica_noticia(): void
    {
        $deputado = $this->criarDeputado('Deputado Radar');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $codigoMunicipio = $this->criarMunicipio('Zorgnopolis');
        $deputado->municipios()->attach($codigoMunicipio, ['user_id' => $user->id]);

        $fonte = $this->criarFonte();

        Http::fake([
            self::FEED_URL => Http::response($this->rssDeTeste('Zorgnopolis'), 200),
        ]);

        $service = app(NoticiaIngestService::class);
        $service->coletar($fonte->id);
        $segunda = $service->coletar($fonte->id);

        $this->assertSame(0, $segunda['noticias_novas']);
        $this->assertSame(1, $segunda['noticias_atualizadas']);
        $this->assertSame(1, Noticia::where('radar_fonte_id', $fonte->id)->count());
        $this->assertSame(1, NoticiaRelevancia::where('deputado_id', $deputado->id)->count());
    }

    public function test_endpoint_lista_apenas_noticias_do_proprio_deputado(): void
    {
        $deputado = $this->criarDeputado('Deputado Radar');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $codigoMunicipio = $this->criarMunicipio('Zorgnopolis');
        $deputado->municipios()->attach($codigoMunicipio, ['user_id' => $user->id]);

        $outroDeputado = $this->criarDeputado('Outro Deputado');
        $outroUser = User::factory()->create(['deputado_id' => $outroDeputado->id, 'ativo' => true]);

        // Fonte NACIONAL: a notícia NÃO vira política regional, então o único
        // motivo de ela aparecer no feed é a relevância (citação) — isola o teste
        // no escopo por deputado. O compartilhamento de regional tem testes à parte.
        $fonte = $this->criarFonte('nacional');
        Http::fake([
            self::FEED_URL => Http::response($this->rssDeTeste('Zorgnopolis'), 200),
        ]);
        app(NoticiaIngestService::class)->coletar($fonte->id);

        // Dono vê 1 notícia, com o shape esperado.
        $this->actingAs($user, 'sanctum');
        $response = $this->getJson('/api/me/radar');
        $response->assertStatus(200);
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.fonte.nome', 'Veículo de Teste');
        $response->assertJsonPath('data.0.fonte.dominio', 'radar-teste.local');
        $response->assertJsonPath('data.0.relevancia.tipo', 'municipio');
        $response->assertJsonPath('data.0.relevancia.termo', 'Zorgnopolis');
        $this->assertSame('01/12/2026 10:00', $response->json('data.0.publicado_em'));

        // Deputado de outro gabinete NÃO vê a notícia (escopo por deputado).
        $this->actingAs($outroUser, 'sanctum');
        $this->getJson('/api/me/radar')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    public function test_endpoint_exige_autenticacao(): void
    {
        $this->getJson('/api/me/radar')->assertStatus(401);
    }

    // ------------------------------------------------------------------
    // Match de município v2 (nomes ambíguos exigem contexto municipal)
    // ------------------------------------------------------------------

    public function test_municipio_ambiguo_sem_contexto_nao_casa_mas_com_contexto_casa(): void
    {
        $deputado = $this->criarDeputado('Deputado Radar');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $codigoMunicipio = $this->criarMunicipio('Castro Alves');
        $deputado->municipios()->attach($codigoMunicipio, ['user_id' => $user->id]);

        $fonte = $this->criarFonte();

        // Item 1: "Teatro Castro Alves" (sem contexto municipal) -> NÃO casa.
        // Item 2: "Prefeitura de Castro Alves" -> casa.
        $rss = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0">
  <channel>
    <title>Veículo de Teste</title>
    <item>
      <title>Teatro Castro Alves recebe grande show nesta sexta</title>
      <link>https://radar-teste.local/noticia/teatro-castro-alves</link>
      <description>Evento cultural em Salvador.</description>
      <pubDate>Tue, 01 Dec 2026 10:00:00 +0000</pubDate>
    </item>
    <item>
      <title>Prefeitura de Castro Alves anuncia novas obras</title>
      <link>https://radar-teste.local/noticia/prefeitura-castro-alves</link>
      <description>Investimentos na cidade.</description>
      <pubDate>Tue, 01 Dec 2026 09:00:00 +0000</pubDate>
    </item>
  </channel>
</rss>
XML;

        Http::fake([self::FEED_URL => Http::response($rss, 200)]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        $this->assertSame(2, $stats['itens_lidos']);
        $this->assertSame(1, $stats['itens_casados']);
        $this->assertSame(1, $stats['noticias_novas']);

        // O teatro NÃO gerou notícia.
        $this->assertDatabaseMissing('noticias', [
            'url_canonica' => 'https://radar-teste.local/noticia/teatro-castro-alves',
        ]);
        // A prefeitura gerou.
        $this->assertDatabaseHas('noticias', [
            'url_canonica' => 'https://radar-teste.local/noticia/prefeitura-castro-alves',
        ]);

        $relevancia = NoticiaRelevancia::where('deputado_id', $deputado->id)->sole();
        $this->assertSame('municipio', $relevancia->tipo_match);
        $this->assertSame('Castro Alves', $relevancia->termo);
    }

    public function test_municipio_curto_so_casa_com_conector_municipal(): void
    {
        $deputado = $this->criarDeputado('Deputado Radar');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $codigoMunicipio = $this->criarMunicipio('Laje');
        $deputado->municipios()->attach($codigoMunicipio, ['user_id' => $user->id]);

        $fonte = $this->criarFonte();

        // Item 1: "laje de concreto" (sem contexto) -> NÃO casa.
        // Item 2: "Prefeitura de Laje" -> casa (conector municipal).
        $rss = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0">
  <channel>
    <title>Veículo de Teste</title>
    <item>
      <title>Veículo para em cima de laje de concreto na rodovia</title>
      <link>https://radar-teste.local/noticia/laje-concreto</link>
      <description>Acidente sem feridos.</description>
      <pubDate>Tue, 01 Dec 2026 10:00:00 +0000</pubDate>
    </item>
    <item>
      <title>Prefeitura de Laje inaugura nova escola municipal</title>
      <link>https://radar-teste.local/noticia/prefeitura-laje</link>
      <description>Obra entregue nesta semana.</description>
      <pubDate>Tue, 01 Dec 2026 09:00:00 +0000</pubDate>
    </item>
  </channel>
</rss>
XML;

        Http::fake([self::FEED_URL => Http::response($rss, 200)]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        $this->assertSame(2, $stats['itens_lidos']);
        $this->assertSame(1, $stats['itens_casados']);

        $this->assertDatabaseMissing('noticias', [
            'url_canonica' => 'https://radar-teste.local/noticia/laje-concreto',
        ]);
        $this->assertDatabaseHas('noticias', [
            'url_canonica' => 'https://radar-teste.local/noticia/prefeitura-laje',
        ]);
    }

    // ------------------------------------------------------------------
    // Recência
    // ------------------------------------------------------------------

    // ------------------------------------------------------------------
    // Blindagem anti-SSRF (SafeHttpGuard)
    // ------------------------------------------------------------------

    public function test_guard_recusa_loopback_literal(): void
    {
        Http::fake(); // ativa o modo fake; literais ainda são validados.

        $this->expectException(SafeHttpException::class);
        SafeHttpGuard::fetch('http://127.0.0.1/');
    }

    public function test_guard_recusa_endereco_de_metadata(): void
    {
        Http::fake();

        $this->expectException(SafeHttpException::class);
        SafeHttpGuard::fetch('http://169.254.169.254/latest/meta-data/');
    }

    public function test_guard_recusa_host_que_resolve_para_ip_privado(): void
    {
        // Sem Http::fake: 'localhost' resolve para 127.0.0.1 e é bloqueado ANTES
        // de qualquer conexão de rede.
        $this->expectException(SafeHttpException::class);
        SafeHttpGuard::fetch('http://localhost/qualquer');
    }

    public function test_guard_recusa_redirect_para_ip_interno(): void
    {
        // Host externo (fake) responde 302 apontando para endereço interno; o
        // guard revalida o salto e recusa o destino.
        Http::fake([
            'portal-externo.test/*' => Http::response('', 302, [
                'Location' => 'http://169.254.169.254/latest/meta-data/',
            ]),
        ]);

        $this->expectException(SafeHttpException::class);
        SafeHttpGuard::fetch('http://portal-externo.test/artigo');
    }

    public function test_item_com_link_javascript_e_descartado(): void
    {
        $deputado = $this->criarDeputado('Deputado Radar');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $codigoMunicipio = $this->criarMunicipio('Zorgnopolis');
        $deputado->municipios()->attach($codigoMunicipio, ['user_id' => $user->id]);

        $fonte = $this->criarFonte();

        // Item 1: link javascript: (casaria pelo município) -> DESCARTADO.
        // Item 2: link http legítimo -> persistido.
        $rss = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0">
  <channel>
    <title>Veículo de Teste</title>
    <item>
      <title>Prefeitura de Zorgnopolis anuncia obras (payload)</title>
      <link>javascript:alert(document.cookie)</link>
      <description>XSS armazenado.</description>
      <pubDate>Tue, 01 Dec 2026 10:00:00 +0000</pubDate>
    </item>
    <item>
      <title>Prefeitura de Zorgnopolis inaugura escola</title>
      <link>https://radar-teste.local/noticia/zorgnopolis-escola</link>
      <description>Obra legítima.</description>
      <pubDate>Tue, 01 Dec 2026 09:00:00 +0000</pubDate>
    </item>
  </channel>
</rss>
XML;

        Http::fake([self::FEED_URL => Http::response($rss, 200)]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        $this->assertSame(2, $stats['itens_lidos']);
        $this->assertSame(1, $stats['itens_casados']);

        $this->assertDatabaseMissing('noticias', [
            'url_canonica' => 'javascript:alert(document.cookie)',
        ]);
        $this->assertDatabaseHas('noticias', [
            'url_canonica' => 'https://radar-teste.local/noticia/zorgnopolis-escola',
        ]);
    }

    public function test_noticia_antiga_e_cortada_pela_recencia(): void
    {
        config(['radar.recencia_meses' => 12]);

        $deputado = $this->criarDeputado('Deputado Radar');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $codigoMunicipio = $this->criarMunicipio('Zorgnopolis');
        $deputado->municipios()->attach($codigoMunicipio, ['user_id' => $user->id]);

        $fonte = $this->criarFonte();

        $recente = now()->subDays(10)->toRssString();
        $antiga = \Carbon\Carbon::create(2018, 1, 1, 10)->toRssString();

        // Item 1: recente -> entra. Item 2: 2018 -> cortado pela recência.
        $rss = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0">
  <channel>
    <title>Veículo de Teste</title>
    <item>
      <title>Prefeitura de Zorgnopolis anuncia obras recentes</title>
      <link>https://radar-teste.local/noticia/zorgnopolis-recente</link>
      <description>Nova obra.</description>
      <pubDate>{$recente}</pubDate>
    </item>
    <item>
      <title>Prefeitura de Zorgnopolis anunciou obras em 2018</title>
      <link>https://radar-teste.local/noticia/zorgnopolis-2018</link>
      <description>Matéria antiga.</description>
      <pubDate>{$antiga}</pubDate>
    </item>
  </channel>
</rss>
XML;

        Http::fake([self::FEED_URL => Http::response($rss, 200)]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        $this->assertSame(2, $stats['itens_lidos']);
        $this->assertSame(1, $stats['itens_antigos']);
        $this->assertSame(1, $stats['itens_casados']);
        $this->assertSame(1, $stats['noticias_novas']);

        $this->assertDatabaseHas('noticias', [
            'url_canonica' => 'https://radar-teste.local/noticia/zorgnopolis-recente',
        ]);
        $this->assertDatabaseMissing('noticias', [
            'url_canonica' => 'https://radar-teste.local/noticia/zorgnopolis-2018',
        ]);
    }

    // ------------------------------------------------------------------
    // Política regional da Bahia (eh_politica_regional)
    // ------------------------------------------------------------------

    /** Monta um RSS de 1 item (abrangência vem da fonte, não do feed). */
    private function rssItemUnico(string $titulo, string $url, string $pubDate, string $descricao = 'Conteúdo.'): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0">
  <channel>
    <title>Veículo de Teste</title>
    <item>
      <title>{$titulo}</title>
      <link>{$url}</link>
      <description>{$descricao}</description>
      <pubDate>{$pubDate}</pubDate>
    </item>
  </channel>
</rss>
XML;
    }

    public function test_fonte_nacional_com_palavra_politica_nao_vira_regional(): void
    {
        // Deputado sem município casado e nome aleatório: nada casa por relevância.
        $this->criarDeputado('Deputado Radar');
        $fonte = $this->criarFonte('nacional');

        Http::fake([
            self::FEED_URL => Http::response($this->rssItemUnico(
                'Prefeito anuncia novas obras no interior',
                'https://radar-teste.local/noticia/nacional-prefeito',
                now()->subDay()->toRssString(),
            ), 200),
        ]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        // Gate 1 (abrangência nacional) reprova — não casa, não é regional.
        $this->assertSame(0, $stats['itens_casados']);
        $this->assertSame(0, Noticia::where('radar_fonte_id', $fonte->id)->count());
    }

    public function test_fonte_regional_sem_palavra_politica_nao_vira_regional(): void
    {
        $this->criarDeputado('Deputado Radar');
        $fonte = $this->criarFonte('regional');

        Http::fake([
            self::FEED_URL => Http::response($this->rssItemUnico(
                'Chuva forte alaga bairro e deixa moradores ilhados',
                'https://radar-teste.local/noticia/chuva-alaga',
                now()->subDay()->toRssString(),
            ), 200),
        ]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        // Gate 2 (sem palavra política) reprova.
        $this->assertSame(0, $stats['itens_casados']);
        $this->assertSame(0, Noticia::where('radar_fonte_id', $fonte->id)->count());
    }

    public function test_fonte_ba_com_palavra_politica_mas_sem_municipio_ba_nao_vira_regional(): void
    {
        // O ruído que o spike revelou: fonte baiana publicando política NACIONAL /
        // de outro estado. Passa nos gates 1 e 2, mas NÃO nomeia cidade da BA.
        $this->criarDeputado('Deputado Radar');
        $fonte = $this->criarFonte('estadual');

        Http::fake([
            self::FEED_URL => Http::response($this->rssItemUnico(
                'Governador de Alagoas renuncia e Congresso define pauta de ministros',
                'https://radar-teste.local/noticia/alagoas-congresso',
                now()->subDay()->toRssString(),
            ), 200),
        ]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        // Gate 3 (sem município da BA) reprova.
        $this->assertSame(0, $stats['itens_casados']);
        $this->assertSame(0, Noticia::where('radar_fonte_id', $fonte->id)->count());
    }

    public function test_gate3_nome_ambiguo_sem_contexto_municipal_nao_satisfaz(): void
    {
        // "Laje" é município da BA, mas ambíguo: sem contexto municipal por perto,
        // o 3º gate reusa a desambiguação v2 e NÃO conta como citação de cidade.
        $this->criarDeputado('Deputado Radar');
        $this->criarMunicipio('Laje');
        $fonte = $this->criarFonte('estadual');

        Http::fake([
            self::FEED_URL => Http::response($this->rssItemUnico(
                'Deputado comenta obra sobre laje de concreto na estrada estadual',
                'https://radar-teste.local/noticia/laje-ambigua',
                now()->subDay()->toRssString(),
            ), 200),
        ]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        // Gate 2 passa ('deputado'), mas gate 3 falha: "laje" sem contexto.
        $this->assertSame(0, $stats['itens_casados']);
        $this->assertSame(0, Noticia::where('radar_fonte_id', $fonte->id)->count());
    }

    public function test_ajuste1_disputa_partidaria_vira_regional(): void
    {
        $this->criarDeputado('Deputado Radar');
        $this->criarMunicipio('Vitória da Conquista', 2999003);
        $fonte = $this->criarFonte('estadual');

        Http::fake([
            self::FEED_URL => Http::response($this->rssItemUnico(
                'Partido e oposição selam aliança política em Vitória da Conquista',
                'https://radar-teste.local/noticia/disputa-partidaria',
                now()->subDay()->toRssString(),
            ), 200),
        ]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        // Palavras novas (partido/oposição/aliança política) + município BA.
        $this->assertSame(1, $stats['itens_casados']);
        $noticia = Noticia::where('radar_fonte_id', $fonte->id)->sole();
        $this->assertTrue($noticia->eh_politica_regional);
    }

    public function test_ajuste1_pre_candidato_palanque_vira_regional(): void
    {
        $this->criarDeputado('Deputado Radar');
        $this->criarMunicipio('Feira de Santana', 2999004);
        $fonte = $this->criarFonte('estadual');

        Http::fake([
            self::FEED_URL => Http::response($this->rssItemUnico(
                'Pré-candidato lança palanque em Feira de Santana para o pleito',
                'https://radar-teste.local/noticia/pre-candidato-palanque',
                now()->subDay()->toRssString(),
            ), 200),
        ]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        $this->assertSame(1, $stats['itens_casados']);
        $noticia = Noticia::where('radar_fonte_id', $fonte->id)->sole();
        $this->assertTrue($noticia->eh_politica_regional);
    }

    public function test_ajuste2_fonte_estadual_com_ancora_bahia_sem_cidade_vira_regional(): void
    {
        // Política estadual baiana SEM nomear cidade: fonte estadual + palavra
        // política + âncora de estado-BA ("Bahia") -> é regional.
        $this->criarDeputado('Deputado Radar');
        $fonte = $this->criarFonte('estadual');

        Http::fake([
            self::FEED_URL => Http::response($this->rssItemUnico(
                'Governador da Bahia anuncia novo secretariado do governo do estado',
                'https://radar-teste.local/noticia/estadual-bahia',
                now()->subDay()->toRssString(),
            ), 200),
        ]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        $this->assertSame(1, $stats['itens_casados']);
        $noticia = Noticia::where('radar_fonte_id', $fonte->id)->sole();
        $this->assertTrue($noticia->eh_politica_regional);
    }

    public function test_ajuste2_fonte_estadual_so_alagoas_sem_ancora_nao_vira_regional(): void
    {
        // CRÍTICO: veículo BA estadual publicando política de OUTRO estado. Passa
        // gates 1+2, mas "Alagoas" não é município BA nem âncora de estado-BA.
        $this->criarDeputado('Deputado Radar');
        $fonte = $this->criarFonte('estadual');

        Http::fake([
            self::FEED_URL => Http::response($this->rssItemUnico(
                'Governador de Alagoas renúncia ao cargo após disputa partidária',
                'https://radar-teste.local/noticia/so-alagoas',
                now()->subDay()->toRssString(),
            ), 200),
        ]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        $this->assertSame(0, $stats['itens_casados']);
        $this->assertSame(0, Noticia::where('radar_fonte_id', $fonte->id)->count());
    }

    public function test_fonte_regional_com_palavra_politica_persiste_sem_relevancia(): void
    {
        $deputado = $this->criarDeputado('Deputado Radar');
        // Município da BA no banco, porém NÃO acompanhado pelo deputado: satisfaz
        // o 3º gate (regional global) sem gerar relevância do gabinete.
        $this->criarMunicipio('Zorgnopolis');
        $fonte = $this->criarFonte('estadual');

        Http::fake([
            self::FEED_URL => Http::response($this->rssItemUnico(
                'Prefeitura de Zorgnopolis reajusta salário dos vereadores',
                'https://radar-teste.local/noticia/regional-pura',
                now()->subDay()->toRssString(),
            ), 200),
        ]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        $this->assertSame(1, $stats['itens_casados']);
        $this->assertSame(1, $stats['noticias_novas']);

        $noticia = Noticia::where('radar_fonte_id', $fonte->id)->sole();
        $this->assertTrue($noticia->eh_politica_regional);
        // Regional pura NÃO cria relevância por gabinete.
        $this->assertSame(0, NoticiaRelevancia::where('noticia_id', $noticia->id)->count());
        $this->assertSame(0, NoticiaRelevancia::where('deputado_id', $deputado->id)->count());
    }

    public function test_noticia_que_cita_deputado_e_regional_vira_uma_linha_com_flag_e_relevancia(): void
    {
        $deputado = $this->criarDeputado('Deputado Radar');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $codigoMunicipio = $this->criarMunicipio('Zorgnopolis');
        $deputado->municipios()->attach($codigoMunicipio, ['user_id' => $user->id]);

        $fonte = $this->criarFonte('estadual');

        Http::fake([
            self::FEED_URL => Http::response($this->rssItemUnico(
                'Prefeitura de Zorgnopolis anuncia novas obras',
                'https://radar-teste.local/noticia/cita-e-regional',
                now()->subDay()->toRssString(),
            ), 200),
        ]);

        app(NoticiaIngestService::class)->coletar($fonte->id);

        // 1 linha: flag true + relevância normal (dedupe por url_canonica).
        $noticia = Noticia::where('radar_fonte_id', $fonte->id)->sole();
        $this->assertTrue($noticia->eh_politica_regional);
        $this->assertSame(1, NoticiaRelevancia::where('noticia_id', $noticia->id)->count());

        // Aparece UMA vez no feed do deputado.
        $this->actingAs($user, 'sanctum');
        $this->getJson('/api/me/radar')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.eh_politica_regional', true)
            ->assertJsonPath('data.0.relevancia.tipo', 'municipio');
    }

    public function test_feed_mistura_regionais_e_citacoes_com_janelas_e_ordenacao_propria(): void
    {
        config([
            'radar.recencia_meses' => 12,
            'radar.politica_regional_recencia_dias' => 45,
        ]);

        $deputado = $this->criarDeputado('Deputado Radar');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $codigoMunicipio = $this->criarMunicipio('Zorgnopolis');
        $deputado->municipios()->attach($codigoMunicipio, ['user_id' => $user->id]);

        // Município da BA citado pelo item REGIONAL puro (satisfaz o 3º gate),
        // sem ser acompanhado pelo deputado (não vira citação/relevância).
        $this->criarMunicipio('Vilaregional', 2999002);

        $fonte = $this->criarFonte('estadual');

        $hoje = now()->startOfDay();
        $citacaoHoje = $hoje->copy()->addHours(8)->toRssString();   // cedo
        $regionalHoje = $hoje->copy()->addHours(10)->toRssString(); // mais tarde
        $regional60 = now()->subDays(60)->toRssString();            // fora dos 45d
        $citacao300 = now()->subDays(300)->toRssString();           // dentro dos 12m

        $rss = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0">
  <channel>
    <title>Veículo de Teste</title>
    <item>
      <title>Prefeitura de Zorgnopolis entrega escola</title>
      <link>https://radar-teste.local/noticia/citacao-hoje</link>
      <description>Obra.</description>
      <pubDate>{$citacaoHoje}</pubDate>
    </item>
    <item>
      <title>Governador visita obras em Vilaregional</title>
      <link>https://radar-teste.local/noticia/regional-hoje</link>
      <description>Agenda.</description>
      <pubDate>{$regionalHoje}</pubDate>
    </item>
    <item>
      <title>Prefeito inaugura praça em Vilaregional</title>
      <link>https://radar-teste.local/noticia/regional-60dias</link>
      <description>Evento.</description>
      <pubDate>{$regional60}</pubDate>
    </item>
    <item>
      <title>Prefeitura de Zorgnopolis reforma unidade de saúde</title>
      <link>https://radar-teste.local/noticia/citacao-300dias</link>
      <description>Reforma.</description>
      <pubDate>{$citacao300}</pubDate>
    </item>
  </channel>
</rss>
XML;

        Http::fake([self::FEED_URL => Http::response($rss, 200)]);
        app(NoticiaIngestService::class)->coletar($fonte->id);

        $this->actingAs($user, 'sanctum');
        $response = $this->getJson('/api/me/radar')->assertStatus(200);

        // 3 itens: regional de 60 dias cai pela janela de 45 dias.
        $response->assertJsonCount(3, 'data');
        $urls = array_column($response->json('data'), 'url');
        $this->assertNotContains('https://radar-teste.local/noticia/regional-60dias', $urls);

        // Ordenação: mesmo dia -> citação acima do regional (apesar da citação
        // ser mais cedo); depois, a citação antiga (300 dias).
        $this->assertSame('https://radar-teste.local/noticia/citacao-hoje', $urls[0]);
        $this->assertSame('https://radar-teste.local/noticia/regional-hoje', $urls[1]);
        $this->assertSame('https://radar-teste.local/noticia/citacao-300dias', $urls[2]);

        // O regional de hoje aparece sem relevância (não cita o deputado).
        $this->assertNull($response->json('data.1.relevancia'));
        $this->assertTrue($response->json('data.1.eh_politica_regional'));
    }

    public function test_regional_que_cita_outro_deputado_nao_expoe_relevancia_para_terceiro(): void
    {
        $deputadoA = $this->criarDeputado('Deputado A');
        $userA = User::factory()->create(['deputado_id' => $deputadoA->id, 'ativo' => true]);

        $deputadoB = $this->criarDeputado('Deputado B');
        $userB = User::factory()->create(['deputado_id' => $deputadoB->id, 'ativo' => true]);
        $codigoMunicipio = $this->criarMunicipio('Zorgnopolis');
        $deputadoB->municipios()->attach($codigoMunicipio, ['user_id' => $userB->id]);

        $fonte = $this->criarFonte('estadual');

        Http::fake([
            self::FEED_URL => Http::response($this->rssItemUnico(
                'Prefeitura de Zorgnopolis anuncia obras',
                'https://radar-teste.local/noticia/regional-cita-b',
                now()->subDay()->toRssString(),
            ), 200),
        ]);

        app(NoticiaIngestService::class)->coletar($fonte->id);

        // Deputado A: vê a notícia (é regional), mas SEM a relevância do B.
        $this->actingAs($userA, 'sanctum');
        $this->getJson('/api/me/radar')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.eh_politica_regional', true)
            ->assertJsonPath('data.0.relevancia', null);

        // Deputado B: vê a notícia COM a própria relevância (município).
        $this->actingAs($userB, 'sanctum');
        $this->getJson('/api/me/radar')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.relevancia.tipo', 'municipio');
    }

    public function test_resumo_hoje_citacoes_nome_nao_infla_com_regionais(): void
    {
        $deputado = $this->criarDeputado('Deputado Radar');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $this->criarMunicipio('Zorgnopolis');

        $fonte = $this->criarFonte('estadual');

        // Item regional puro (hoje): cria notícia com flag, mas NENHUMA relevância.
        Http::fake([
            self::FEED_URL => Http::response($this->rssItemUnico(
                'Prefeitura de Zorgnopolis reajusta salário dos vereadores',
                'https://radar-teste.local/noticia/regional-hoje-resumo',
                now()->toRssString(),
            ), 200),
        ]);

        app(NoticiaIngestService::class)->coletar($fonte->id);

        $this->actingAs($user, 'sanctum');
        $this->getJson('/api/me/resumo-hoje')
            ->assertStatus(200)
            ->assertJsonPath('citacoes_nome', 0);
    }
}
