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

    private function criarMunicipio(string $nome): int
    {
        // id_municipio é o código IBGE (coluna sem AUTO_INCREMENT). Insere via
        // query builder — o Model Municipio tem incrementing=true e zeraria a PK.
        $codigo = 2999001;
        DB::table('municipios')->insert([
            'id_municipio' => $codigo,
            'nome' => $nome,
            'populacao' => 1000,
        ]);

        return $codigo;
    }

    private function criarFonte(): RadarFonte
    {
        $fonte = new RadarFonte;
        $fonte->fill([
            'nome' => 'Veículo de Teste',
            'url_site' => 'https://feeds.radar-teste.local',
            'url_feed' => self::FEED_URL,
            'dominio' => 'radar-teste.local',
            'categoria' => 'politica',
            'abrangencia' => 'estadual',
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

        $fonte = $this->criarFonte();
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
}
