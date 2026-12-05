<?php

namespace Tests\Feature\SuperAdmin;

use App\Models\RadarFonte;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RadarFonteControllerTest extends TestCase
{
    use DatabaseTransactions;

    private function autenticarSuperAdmin(): User
    {
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

        $user = User::factory()->create(['ativo' => true]);
        $user->assignRole('super_admin');
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    private function criarFonte(array $attrs = []): RadarFonte
    {
        $fonte = new RadarFonte;
        $fonte->fill(array_merge([
            'nome' => 'Veículo '.uniqid(),
            'url_site' => 'https://exemplo-'.uniqid().'.local',
            'url_feed' => 'https://exemplo.local/feed/',
            'categoria' => 'politica',
            'abrangencia' => 'estadual',
            'ativo' => true,
            'bloqueada' => false,
        ], $attrs));
        $fonte->dominio = 'exemplo.local';
        $fonte->save();

        return $fonte;
    }

    private function rss(string $tituloCanal = 'Jornal da Cidade'): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0">
  <channel>
    <title>{$tituloCanal}</title>
    <item>
      <title>Primeira notícia de teste</title>
      <link>https://jornal-teste.local/noticia/1</link>
      <description>Resumo 1</description>
      <pubDate>Tue, 01 Dec 2026 10:00:00 +0000</pubDate>
    </item>
    <item>
      <title>Segunda notícia de teste</title>
      <link>https://jornal-teste.local/noticia/2</link>
      <description>Resumo 2</description>
      <pubDate>Mon, 30 Nov 2026 09:00:00 +0000</pubDate>
    </item>
  </channel>
</rss>
XML;
    }

    public function test_index_lista_pagina_e_filtra_por_ativo_e_busca(): void
    {
        $this->autenticarSuperAdmin();

        $this->criarFonte(['nome' => 'Portal Alfa', 'ativo' => true]);
        $this->criarFonte(['nome' => 'Portal Beta', 'ativo' => false]);

        $resp = $this->getJson('/api/super-admin/radar/fontes');
        $resp->assertOk()
            ->assertJsonStructure([
                'data' => [['id', 'nome', 'url_site', 'url_feed', 'dominio', 'ativo', 'bloqueada', 'noticias_count']],
                'meta', 'links',
            ]);

        // Filtro por ativo=false.
        $this->getJson('/api/super-admin/radar/fontes?ativo=false')
            ->assertOk()
            ->assertJsonFragment(['nome' => 'Portal Beta'])
            ->assertJsonMissing(['nome' => 'Portal Alfa']);

        // Busca por nome.
        $this->getJson('/api/super-admin/radar/fontes?search=Alfa')
            ->assertOk()
            ->assertJsonFragment(['nome' => 'Portal Alfa'])
            ->assertJsonMissing(['nome' => 'Portal Beta']);
    }

    public function test_store_com_url_feed_explicito_nao_faz_descoberta(): void
    {
        $this->autenticarSuperAdmin();
        Http::fake(); // garante que nenhuma chamada externa acontece.

        $resp = $this->postJson('/api/super-admin/radar/fontes', [
            'nome' => 'Diário Regional',
            'url_site' => 'https://www.diarioregional.local',
            'url_feed' => 'https://www.diarioregional.local/feed/',
            'abrangencia' => 'regional',
        ]);

        $resp->assertCreated()
            ->assertJsonPath('data.nome', 'Diário Regional')
            ->assertJsonPath('data.dominio', 'diarioregional.local')
            ->assertJsonPath('data.url_feed', 'https://www.diarioregional.local/feed/');

        Http::assertNothingSent();
        $this->assertDatabaseHas('radar_fontes', [
            'url_site' => 'https://www.diarioregional.local',
            'dominio' => 'diarioregional.local',
        ]);
    }

    public function test_store_sem_feed_usa_autodescoberta_e_preenche_nome(): void
    {
        $this->autenticarSuperAdmin();

        $site = 'https://jornal-teste.local';
        $html = '<html><head><link rel="alternate" type="application/rss+xml" href="https://jornal-teste.local/feed/"></head><body></body></html>';

        Http::fake([
            'https://jornal-teste.local/feed/' => Http::response($this->rss('Jornal da Cidade'), 200),
            'https://jornal-teste.local' => Http::response($html, 200),
        ]);

        $resp = $this->postJson('/api/super-admin/radar/fontes', [
            'url_site' => $site,
        ]);

        $resp->assertCreated()
            ->assertJsonPath('data.nome', 'Jornal da Cidade')
            ->assertJsonPath('data.dominio', 'jornal-teste.local')
            ->assertJsonPath('data.url_feed', 'https://jornal-teste.local/feed/');
    }

    public function test_preview_devolve_nome_e_titulos_sem_salvar(): void
    {
        $this->autenticarSuperAdmin();

        Http::fake([
            'https://jornal-teste.local/feed/' => Http::response($this->rss('Jornal da Cidade'), 200),
        ]);

        $resp = $this->postJson('/api/super-admin/radar/fontes/preview', [
            'url_site' => 'https://jornal-teste.local',
            'url_feed' => 'https://jornal-teste.local/feed/',
        ]);

        $resp->assertOk()
            ->assertJsonPath('nome', 'Jornal da Cidade')
            ->assertJsonPath('dominio', 'jornal-teste.local')
            ->assertJsonFragment(['Primeira notícia de teste']);

        $this->assertDatabaseMissing('radar_fontes', ['dominio' => 'jornal-teste.local']);
    }

    public function test_preview_feed_invalido_retorna_422(): void
    {
        $this->autenticarSuperAdmin();

        Http::fake([
            'https://sem-feed.local/feed/' => Http::response('<html>sem feed</html>', 200),
        ]);

        $this->postJson('/api/super-admin/radar/fontes/preview', [
            'url_site' => 'https://sem-feed.local',
            'url_feed' => 'https://sem-feed.local/feed/',
        ])->assertStatus(422);
    }

    public function test_update_altera_campos_e_recalcula_dominio(): void
    {
        $this->autenticarSuperAdmin();
        $fonte = $this->criarFonte();

        $this->putJson("/api/super-admin/radar/fontes/{$fonte->id}", [
            'nome' => 'Nome Atualizado',
            'url_site' => 'https://www.novodominio.local',
        ])->assertOk()
            ->assertJsonPath('data.nome', 'Nome Atualizado')
            ->assertJsonPath('data.dominio', 'novodominio.local');
    }

    public function test_toggle_alterna_ativo_e_bloqueada(): void
    {
        $this->autenticarSuperAdmin();
        $fonte = $this->criarFonte(['ativo' => true, 'bloqueada' => false]);

        $this->patchJson("/api/super-admin/radar/fontes/{$fonte->id}/toggle", ['campo' => 'ativo'])
            ->assertOk()
            ->assertJsonPath('data.ativo', false);

        $this->patchJson("/api/super-admin/radar/fontes/{$fonte->id}/toggle", ['campo' => 'bloqueada'])
            ->assertOk()
            ->assertJsonPath('data.bloqueada', true);

        $this->patchJson("/api/super-admin/radar/fontes/{$fonte->id}/toggle", ['campo' => 'invalido'])
            ->assertStatus(422);
    }

    public function test_destroy_remove_a_fonte(): void
    {
        $this->autenticarSuperAdmin();
        $fonte = $this->criarFonte();

        $this->deleteJson("/api/super-admin/radar/fontes/{$fonte->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Fonte removida com sucesso.');

        $this->assertDatabaseMissing('radar_fontes', ['id' => $fonte->id]);
    }

    public function test_store_valida_url_site(): void
    {
        $this->autenticarSuperAdmin();

        $this->postJson('/api/super-admin/radar/fontes', ['url_site' => 'nao-e-url'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('url_site');
    }

    public function test_store_sem_feed_nao_vaza_detalhe_interno_no_erro(): void
    {
        $this->autenticarSuperAdmin();

        // Tudo responde HTML sem feed -> auto-descoberta falha -> 422.
        Http::fake(['*' => Http::response('<html>sem feed aqui</html>', 200)]);

        $resp = $this->postJson('/api/super-admin/radar/fontes', [
            'url_site' => 'https://sem-feed-algum.local',
        ]);

        $resp->assertStatus(422)
            ->assertJsonPath('message', 'Não foi possível descobrir o feed desta fonte. Informe a URL do feed manualmente.');
        $this->assertArrayNotHasKey('detalhe', $resp->json());
    }

    public function test_preview_nao_vaza_detalhe_interno_no_erro(): void
    {
        $this->autenticarSuperAdmin();

        Http::fake([
            'https://sem-feed.local/feed/' => Http::response('<html>sem feed</html>', 200),
        ]);

        $resp = $this->postJson('/api/super-admin/radar/fontes/preview', [
            'url_site' => 'https://sem-feed.local',
            'url_feed' => 'https://sem-feed.local/feed/',
        ]);

        $resp->assertStatus(422)
            ->assertJsonPath('message', 'Não foi possível validar o feed desta fonte.');
        $this->assertArrayNotHasKey('detalhe', $resp->json());
    }

    public function test_busca_escapa_curingas_do_like(): void
    {
        $this->autenticarSuperAdmin();

        $this->criarFonte(['nome' => 'Portal Alfa']);
        $this->criarFonte(['nome' => 'Portal Beta']);

        // "%" deve ser tratado como literal — não pode casar tudo.
        $this->getJson('/api/super-admin/radar/fontes?search=%25')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_nega_acesso_a_usuario_sem_role_super_admin(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $user = User::factory()->create(['ativo' => true]);
        $user->assignRole('admin');
        $this->actingAs($user, 'sanctum');

        $this->getJson('/api/super-admin/radar/fontes')->assertStatus(403);
    }

    public function test_exige_autenticacao(): void
    {
        $this->getJson('/api/super-admin/radar/fontes')->assertStatus(401);
    }
}
