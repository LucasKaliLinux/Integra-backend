<?php

namespace Database\Seeders;

use App\Models\Municipio;
use Illuminate\Database\Seeder;

/**
 * Seed de dado de REFERÊNCIA (efeméride municipal — emancipação
 * político-administrativa). Não é registrado em DatabaseSeeder::run();
 * roda manualmente uma vez via:
 *
 *   php artisan db:seed --class=MunicipioEmancipacaoSeeder
 *
 * A planilha fonte (`database/seeders/cidades aniversariantes.xlsx`) traz
 * CODIGO_MUNICIPIO com 6 dígitos (sem dígito verificador). `municipios.id_municipio`
 * já é o código IBGE completo de 7 dígitos — o dígito verificador é o último
 * dígito, então `id_municipio DIV 10` recupera o código de 6 dígitos da
 * planilha. Validado empiricamente: bate em 100% das 417 linhas.
 */
class MunicipioEmancipacaoSeeder extends Seeder
{
    public function run(): void
    {
        $dados = require database_path('seeders/data/municipios_emancipacao.php');
        $atualizados = 0;

        foreach ($dados as $linha) {
            $afetadas = Municipio::query()
                ->whereRaw('id_municipio DIV 10 = ?', [$linha['codigo_municipio']])
                ->update([
                    'emancipacao_dia' => $linha['dia'],
                    'emancipacao_mes' => $linha['mes'],
                ]);
            $atualizados += $afetadas;
        }

        $total = count($dados);
        if ($atualizados !== $total) {
            throw new \RuntimeException("Esperava atualizar {$total} municípios, atualizou {$atualizados}.");
        }

        $this->command?->info("MunicipioEmancipacaoSeeder: {$atualizados}/{$total} municípios atualizados.");
    }
}
