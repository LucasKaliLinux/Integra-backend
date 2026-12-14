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

    public function test_municipio_sem_conteudo_politico_nao_casa(): void
    {
        // v3: a cidade monitorada SOZINHA não basta — sem palavra política o item
        // é ruído local (acidente/futebol/obituário) e NÃO deve casar.
        $deputado = $this->criarDeputado('Deputado Radar');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $codigoMunicipio = $this->criarMunicipio('Zorgnopolis');
        $deputado->municipios()->attach($codigoMunicipio, ['user_id' => $user->id]);

        $fonte = $this->criarFonte();

        // Item 1: ruído (cidade sem política) -> NÃO casa.
        // Item 2: mesma cidade, mas com "prefeitura" -> casa.
        $rss = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0">
  <channel>
    <title>Veículo de Teste</title>
    <item>
      <title>Homem sofre fratura após acidente de moto em Zorgnopolis</title>
      <link>https://radar-teste.local/noticia/acidente-zorgnopolis</link>
      <description>Vítima levada ao hospital.</description>
      <pubDate>Tue, 01 Dec 2026 10:00:00 +0000</pubDate>
    </item>
    <item>
      <title>Prefeitura de Zorgnopolis anuncia novas obras</title>
      <link>https://radar-teste.local/noticia/obras-zorgnopolis</link>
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

        // O acidente (sem política) NÃO gerou notícia.
        $this->assertDatabaseMissing('noticias', [
            'url_canonica' => 'https://radar-teste.local/noticia/acidente-zorgnopolis',
        ]);
        // A obra da prefeitura gerou.
        $this->assertDatabaseHas('noticias', [
            'url_canonica' => 'https://radar-teste.local/noticia/obras-zorgnopolis',
        ]);
    }

    public function test_match_por_nome_nao_exige_palavra_politica(): void
    {
        // O portão político vale SÓ para município. Citação direta ao nome do
        // deputado é relevante por si só, mesmo sem palavra política no texto.
        $deputado = $this->criarDeputado('Deputado Radar');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);

        $fonte = $this->criarFonte('nacional'); // nacional: isola do ramo regional.

        Http::fake([
            self::FEED_URL => Http::response($this->rssItemUnico(
                "{$deputado->nome} participa de corrida de rua no domingo",
                'https://radar-teste.local/noticia/nome-sem-politica',
                now()->subDay()->toRssString(),
            ), 200),
        ]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        $this->assertSame(1, $stats['itens_casados']);
        $relevancia = NoticiaRelevancia::where('deputado_id', $deputado->id)->sole();
        $this->assertSame('nome', $relevancia->tipo_match);
    }

    public function test_nome_urna_casa_como_tipo_match_nome(): void
    {
        // A imprensa cita o deputado pelo nome de URNA ("Rogério Andrade"), não
        // pelo nome de cartório. O nome de urna é indexado como 'nome' e deve
        // casar sozinho, com tipo_match = 'nome' (conta na linha-resumo).
        $deputado = $this->criarDeputado('Andre Rogerio De Araujo Andrade');
        $deputado->nome_urna = 'Zarvoxano Urnabonfim';
        $deputado->save();

        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);

        $fonte = $this->criarFonte('nacional'); // nacional: isola do ramo regional.

        Http::fake([
            self::FEED_URL => Http::response($this->rssItemUnico(
                'Zarvoxano Urnabonfim é eleito presidente de comissão na Casa',
                'https://radar-teste.local/noticia/nome-urna-casa',
                now()->subDay()->toRssString(),
            ), 200),
        ]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        $this->assertSame(1, $stats['itens_casados']);
        $relevancia = NoticiaRelevancia::where('deputado_id', $deputado->id)->sole();
        $this->assertSame('nome', $relevancia->tipo_match);
        $this->assertSame('Zarvoxano Urnabonfim', $relevancia->termo);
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

    // ------------------------------------------------------------------
    // Escada de imagem — degrau og:image (budget + deadline + preservação)
    // ------------------------------------------------------------------

    /** Página de artigo mínima com og:image (alvo do degrau 3 da escada). */
    private function paginaComOgImage(string $imagem): string
    {
        return '<html><head><meta property="og:image" content="'.$imagem.'" /></head><body>x</body></html>';
    }

    public function test_regional_pura_com_feed_pelado_puxa_og_image_do_artigo(): void
    {
        // Antes o degrau 3 era pulado para regional pura; agora roda (gateado por
        // budget). Feed sem imagem, mas a página do artigo tem og:image.
        $this->criarDeputado('Deputado Radar');
        $this->criarMunicipio('Zorgnopolis');
        $fonte = $this->criarFonte('estadual');

        $artigo = 'https://radar-teste.local/noticia/regional-og';

        Http::fake([
            self::FEED_URL => Http::response($this->rssItemUnico(
                'Prefeitura de Zorgnopolis reajusta salário dos vereadores',
                $artigo,
                now()->subDay()->toRssString(),
            ), 200),
            $artigo => Http::response(
                $this->paginaComOgImage('https://img.radar-teste.local/og-foto.jpg'),
                200,
            ),
        ]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        $this->assertSame(1, $stats['itens_casados']);
        $this->assertSame(1, $stats['og_image_fetches']);
        $this->assertSame(1, $stats['com_imagem']);

        $noticia = Noticia::where('radar_fonte_id', $fonte->id)->sole();
        $this->assertTrue($noticia->eh_politica_regional);
        $this->assertSame('https://img.radar-teste.local/og-foto.jpg', $noticia->imagem_url);
    }

    public function test_budget_esgotado_deixa_proximo_regional_sem_imagem(): void
    {
        config(['radar.og_image_budget' => 1]);

        $this->criarDeputado('Deputado Radar');
        $this->criarMunicipio('Zorgnopolis');
        $fonte = $this->criarFonte('estadual');

        // Dois itens regionais puros, ambos com feed pelado -> ambos precisariam
        // do degrau og:image. Com budget = 1, só o PRIMEIRO consegue imagem.
        $rss = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0">
  <channel>
    <title>Veículo de Teste</title>
    <item>
      <title>Prefeitura de Zorgnopolis reajusta salário dos vereadores</title>
      <link>https://radar-teste.local/noticia/reg-1</link>
      <description>Primeira.</description>
      <pubDate>Tue, 01 Dec 2026 10:00:00 +0000</pubDate>
    </item>
    <item>
      <title>Prefeitura de Zorgnopolis convoca vereadores para sessão</title>
      <link>https://radar-teste.local/noticia/reg-2</link>
      <description>Segunda.</description>
      <pubDate>Tue, 01 Dec 2026 09:00:00 +0000</pubDate>
    </item>
  </channel>
</rss>
XML;

        Http::fake([
            self::FEED_URL => Http::response($rss, 200),
            'https://radar-teste.local/noticia/reg-1' => Http::response(
                $this->paginaComOgImage('https://img.radar-teste.local/foto-1.jpg'), 200),
            'https://radar-teste.local/noticia/reg-2' => Http::response(
                $this->paginaComOgImage('https://img.radar-teste.local/foto-2.jpg'), 200),
        ]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        $this->assertSame(2, $stats['itens_casados']);
        $this->assertSame(2, $stats['noticias_novas']);
        // Budget = 1: apenas 1 tentativa de og:image.
        $this->assertSame(1, $stats['og_image_fetches']);
        $this->assertSame(1, $stats['com_imagem']);
        $this->assertSame(1, $stats['sem_imagem']);

        $reg1 = Noticia::where('url_canonica', 'https://radar-teste.local/noticia/reg-1')->sole();
        $reg2 = Noticia::where('url_canonica', 'https://radar-teste.local/noticia/reg-2')->sole();
        $this->assertSame('https://img.radar-teste.local/foto-1.jpg', $reg1->imagem_url);
        $this->assertNull($reg2->imagem_url);
    }

    public function test_falha_de_og_image_em_recoleta_preserva_imagem_existente(): void
    {
        // Fix crítico: uma falha transitória do og:image (portal fora do ar) NÃO
        // pode zerar uma imagem boa já gravada.
        $this->criarDeputado('Deputado Radar');
        $this->criarMunicipio('Zorgnopolis');
        $fonte = $this->criarFonte('estadual');

        $artigo = 'https://radar-teste.local/noticia/preserva';
        $feed = $this->rssItemUnico(
            'Prefeitura de Zorgnopolis reajusta salário dos vereadores',
            $artigo,
            now()->subDay()->toRssString(),
        );

        // Run 1: a página tem og:image -> grava a imagem boa.
        Http::fake([
            self::FEED_URL => Http::response($feed, 200),
            $artigo => Http::response($this->paginaComOgImage('https://img.radar-teste.local/boa.jpg'), 200),
        ]);
        $run1 = app(NoticiaIngestService::class)->coletar($fonte->id);
        $this->assertSame(1, $run1['og_image_fetches']);
        $noticia = Noticia::where('url_canonica', $artigo)->sole();
        $this->assertSame('https://img.radar-teste.local/boa.jpg', $noticia->imagem_url);

        // Run 2: portal fora do ar (HTTP 500). Como a notícia já tem imagem, o
        // degrau og:image nem é tentado (budget intacto) e o coalesce preserva.
        Http::fake([
            self::FEED_URL => Http::response($feed, 200),
            $artigo => Http::response('erro', 500),
        ]);
        $run2 = app(NoticiaIngestService::class)->coletar($fonte->id);

        $this->assertSame(0, $run2['og_image_fetches']);
        $this->assertSame(1, $run2['noticias_atualizadas']);
        $noticia->refresh();
        $this->assertSame('https://img.radar-teste.local/boa.jpg', $noticia->imagem_url);
    }

    public function test_noticia_com_imagem_nao_gasta_budget_nem_troca_a_foto(): void
    {
        $this->criarDeputado('Deputado Radar');
        $this->criarMunicipio('Zorgnopolis');
        $fonte = $this->criarFonte('estadual');

        $artigo = 'https://radar-teste.local/noticia/ja-tem-imagem';

        // Notícia já gravada COM imagem.
        $noticia = new Noticia;
        $noticia->radar_fonte_id = $fonte->id;
        $noticia->eh_politica_regional = true;
        $noticia->fill([
            'titulo' => 'Prefeitura de Zorgnopolis',
            'url_canonica' => $artigo,
            'fonte_nome' => $fonte->nome,
            'fonte_dominio' => $fonte->dominio,
            'imagem_url' => 'https://img.radar-teste.local/existente.jpg',
            'categoria' => 'politica',
            'publicado_em' => now()->subDay(),
        ]);
        $noticia->save();

        // Feed pelado + og:image NOVA disponível na página (não deve ser buscada).
        Http::fake([
            self::FEED_URL => Http::response($this->rssItemUnico(
                'Prefeitura de Zorgnopolis reajusta salário dos vereadores',
                $artigo,
                now()->subDay()->toRssString(),
            ), 200),
            $artigo => Http::response($this->paginaComOgImage('https://img.radar-teste.local/nova.jpg'), 200),
        ]);

        $stats = app(NoticiaIngestService::class)->coletar($fonte->id);

        // Já tinha imagem: degrau og:image não foi tentado (budget intacto)...
        $this->assertSame(0, $stats['og_image_fetches']);
        // ...e a foto NÃO foi trocada pela nova do portal.
        $noticia->refresh();
        $this->assertSame('https://img.radar-teste.local/existente.jpg', $noticia->imagem_url);
    }

    // ------------------------------------------------------------------
    // Recasamento (noticias:recasar) — re-aplica a régua ao que já foi gravado
    // ------------------------------------------------------------------

    /** Grava direto uma notícia + relevância (simula coleta de uma régua antiga). */
    private function semearNoticia(RadarFonte $fonte, string $titulo, string $url, int $deputadoId, string $status = 'auto'): Noticia
    {
        $noticia = new Noticia;
        $noticia->radar_fonte_id = $fonte->id;
        $noticia->eh_politica_regional = false;
        $noticia->fill([
            'titulo' => $titulo,
            'url_canonica' => $url,
            'fonte_nome' => $fonte->nome,
            'fonte_dominio' => $fonte->dominio,
            'categoria' => 'politica',
            'publicado_em' => now()->subDay(),
        ]);
        $noticia->save();

        $rel = new NoticiaRelevancia;
        $rel->noticia_id = $noticia->id;
        $rel->deputado_id = $deputadoId;
        $rel->tipo_match = 'municipio';
        $rel->termo = 'Zorgnopolis';
        $rel->score = 40;
        $rel->status = $status;
        $rel->publicado_em = $noticia->publicado_em;
        $rel->save();

        return $noticia;
    }

    public function test_recasar_remove_relevancia_auto_sem_politica_e_poda_orfa(): void
    {
        $deputado = $this->criarDeputado('Deputado Radar');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $codigoMunicipio = $this->criarMunicipio('Zorgnopolis');
        $deputado->municipios()->attach($codigoMunicipio, ['user_id' => $user->id]);

        // Fonte NACIONAL: a notícia não vira regional, então depois do recasamento
        // ela fica órfã (sem relevância, sem flag) e deve ser podada.
        $fonte = $this->criarFonte('nacional');

        $lixo = $this->semearNoticia(
            $fonte,
            'Homem sofre acidente de moto em Zorgnopolis',
            'https://radar-teste.local/noticia/recasar-lixo',
            $deputado->id,
        );

        $stats = app(NoticiaIngestService::class)->recasar();

        $this->assertSame(1, $stats['relevancias_removidas']);
        $this->assertSame(1, $stats['orfas_podadas']);
        $this->assertDatabaseMissing('noticias', ['id' => $lixo->id]);
        $this->assertDatabaseMissing('noticia_relevancias', ['noticia_id' => $lixo->id]);
    }

    public function test_recasar_preserva_relevancia_curada_por_humano(): void
    {
        $deputado = $this->criarDeputado('Deputado Radar');
        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);
        $codigoMunicipio = $this->criarMunicipio('Zorgnopolis');
        $deputado->municipios()->attach($codigoMunicipio, ['user_id' => $user->id]);

        $fonte = $this->criarFonte('nacional');

        // Mesma notícia-ruído, mas com relevância CONFIRMADA por um humano.
        $curada = $this->semearNoticia(
            $fonte,
            'Homem sofre acidente de moto em Zorgnopolis',
            'https://radar-teste.local/noticia/recasar-curada',
            $deputado->id,
            'confirmada',
        );

        $stats = app(NoticiaIngestService::class)->recasar();

        // Nada removido/podado: a régua não toca em curadoria humana.
        $this->assertSame(0, $stats['relevancias_removidas']);
        $this->assertSame(0, $stats['orfas_podadas']);
        $this->assertDatabaseHas('noticias', ['id' => $curada->id]);
        $this->assertDatabaseHas('noticia_relevancias', [
            'noticia_id' => $curada->id,
            'status' => 'confirmada',
        ]);
    }
}
