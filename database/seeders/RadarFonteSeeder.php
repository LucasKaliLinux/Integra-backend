<?php

namespace Database\Seeders;

use App\Models\RadarFonte;
use Illuminate\Database\Seeder;

class RadarFonteSeeder extends Seeder
{
    /**
     * Fontes RSS da Bahia para o Radar — espelho das cadastradas no ambiente
     * local. Idempotente: updateOrCreate por url_site (seguro re-rodar; serve
     * para semear homolog/prod onde não há painel admin para cadastrar à mão).
     */
    public function run(): void
    {
        $fontes = [
            [
                'nome' => 'Jornal Grande Bahia',
                'url_site' => 'https://www.jornalgrandebahia.com.br',
                'url_feed' => 'https://www.jornalgrandebahia.com.br/feed/',
                'dominio' => 'jornalgrandebahia.com.br',
                'categoria' => 'geral',
                'abrangencia' => 'estadual',
            ],
            [
                'nome' => 'Política ao Ponto',
                'url_site' => 'https://politicaaoponto.com.br',
                'url_feed' => 'https://politicaaoponto.com.br/feed/',
                'dominio' => 'politicaaoponto.com.br',
                'categoria' => 'politica',
                'abrangencia' => 'estadual',
            ],
            [
                'nome' => 'Bahia Notícias',
                'url_site' => 'https://www.bahianoticias.com.br',
                'url_feed' => 'https://www.bahianoticias.com.br/principal/rss.xml',
                'dominio' => 'bahianoticias.com.br',
                'categoria' => 'geral',
                'abrangencia' => 'estadual',
            ],
            [
                'nome' => 'G1 Bahia',
                'url_site' => 'https://g1.globo.com/ba',
                'url_feed' => 'https://g1.globo.com/rss/g1/bahia/',
                'dominio' => 'g1.globo.com',
                'categoria' => 'geral',
                'abrangencia' => 'estadual',
            ],
            [
                'nome' => 'I75',
                'url_site' => 'https://i75.com.br/',
                'url_feed' => 'https://i75.com.br/feed/',
                'dominio' => 'i75.com.br',
                'categoria' => null,
                'abrangencia' => null,
            ],
            [
                'nome' => 'Recôncavo no Ar',
                'url_site' => 'https://reconcavonoar.com.br/',
                'url_feed' => 'https://reconcavonoar.com.br/feed/',
                'dominio' => 'reconcavonoar.com.br',
                'categoria' => null,
                'abrangencia' => null,
            ],
            [
                'nome' => 'TMC',
                'url_site' => 'https://tmc.com.br/',
                'url_feed' => 'https://tmc.com.br/feed/',
                'dominio' => 'tmc.com.br',
                'categoria' => null,
                'abrangencia' => null,
            ],
            [
                'nome' => 'Blog do Valente',
                'url_site' => 'https://blogdovalente.com.br/',
                'url_feed' => 'https://blogdovalente.com.br/feed/',
                'dominio' => 'blogdovalente.com.br',
                'categoria' => null,
                'abrangencia' => null,
            ],
            [
                'nome' => 'A TARDE',
                'url_site' => 'https://atarde.com.br/',
                'url_feed' => 'https://atarde.com.br/rss',
                'dominio' => 'atarde.com.br',
                'categoria' => null,
                'abrangencia' => null,
            ],
        ];

        foreach ($fontes as $fonte) {
            RadarFonte::updateOrCreate(
                ['url_site' => $fonte['url_site']],
                $fonte + ['ativo' => true, 'bloqueada' => false],
            );
        }
    }
}
