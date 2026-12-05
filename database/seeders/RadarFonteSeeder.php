<?php

namespace Database\Seeders;

use App\Models\RadarFonte;
use Illuminate\Database\Seeder;

class RadarFonteSeeder extends Seeder
{
    /**
     * Fontes RSS reais da Bahia para teste do Radar.
     * url_feed informado quando conhecido; vazio exercita a auto-descoberta.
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
                // url_feed vazio de propósito: exercita a auto-descoberta.
                'nome' => 'Bahia Notícias',
                'url_site' => 'https://www.bahianoticias.com.br',
                'url_feed' => null,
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
        ];

        foreach ($fontes as $fonte) {
            RadarFonte::updateOrCreate(
                ['url_site' => $fonte['url_site']],
                $fonte + ['ativo' => true, 'bloqueada' => false],
            );
        }
    }
}
