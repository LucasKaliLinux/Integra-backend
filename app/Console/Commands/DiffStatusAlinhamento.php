<?php

namespace App\Console\Commands;

use App\Models\Deputado;
use App\Services\Estrategia\ClassificacaoEstrategicaService as C;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Dry-run da remoção do eixo "alinhamento" do Status Estratégico.
 *
 * Para cada deputado × todos os municípios, calcula o `status_estrategico`
 * COM o eixo de alinhamento (comportamento ANTIGO) e SEM (comportamento NOVO)
 * e conta quantos municípios mudam de faixa, com o breakdown das transições
 * (ex.: forte -> crescimento).
 *
 * SELF-CONTAINED de propósito: embute os DOIS cálculos em vez de chamar o
 * ClassificacaoEstrategicaService (que após a Fase A já não conhece o eixo de
 * alinhamento). Assim roda contra dados reais em homolog/prod independentemente
 * da versão do código já deployada. Reaproveita APENAS as constantes de corte
 * de faixa e de sub-nota do Service (FAIXA_*, pesos, limiares), que não mudam.
 *
 * Uso:
 *   php artisan estrategia:diff-status-alinhamento
 *   php artisan estrategia:diff-status-alinhamento --deputado=1
 */
class DiffStatusAlinhamento extends Command
{
    protected $signature = 'estrategia:diff-status-alinhamento
        {--deputado= : Restringe a um único deputado (id). Padrão: todos os ativos.}';

    protected $description = 'Compara o status_estrategico COM e SEM o eixo de alinhamento e conta quantos municípios mudam de faixa.';

    /** Peso do eixo de alinhamento no cálculo ANTIGO (removido na Fase A). */
    private const PESO_ALINHAMENTO_ANTIGO = 0.20;

    private const CARGOS_DEPUTADO = ['deputado estadual', 'deputado federal'];

    public function handle(): int
    {
        $deputados = Deputado::query()
            ->when($this->option('deputado'), fn ($q, $id) => $q->where('id', $id))
            ->when(! $this->option('deputado'), fn ($q) => $q->where('ativo', true))
            ->get();

        if ($deputados->isEmpty()) {
            $this->warn('Nenhum deputado encontrado.');

            return self::SUCCESS;
        }

        $totalAfetadoGeral = 0;
        $transicoesGerais = [];

        foreach ($deputados as $deputado) {
            [$afetados, $transicoes, $totalMunicipios] = $this->processarDeputado($deputado);

            $totalAfetadoGeral += $afetados;

            foreach ($transicoes as $chave => $qtd) {
                $transicoesGerais[$chave] = ($transicoesGerais[$chave] ?? 0) + $qtd;
            }

            $this->line(sprintf(
                '• [#%d] %s — %d de %d municípios mudam de faixa.',
                $deputado->id,
                $deputado->nome,
                $afetados,
                $totalMunicipios,
            ));

            if ($afetados > 0) {
                foreach ($transicoes as $chave => $qtd) {
                    $this->line(sprintf('    %-28s %d', $chave, $qtd));
                }
            }
        }

        $this->newLine();
        $this->info("TOTAL de municípios que mudam de faixa (todos os deputados): {$totalAfetadoGeral}");

        if (! empty($transicoesGerais)) {
            arsort($transicoesGerais);
            $this->newLine();
            $this->info('Transições agregadas:');
            foreach ($transicoesGerais as $chave => $qtd) {
                $this->line(sprintf('  %-28s %d', $chave, $qtd));
            }
        }

        return self::SUCCESS;
    }

    /**
     * @return array{0:int, 1:array<string,int>, 2:int}
     */
    private function processarDeputado(Deputado $deputado): array
    {
        $linhas = $this->agregar($deputado);

        $afetados = 0;
        $transicoes = [];

        foreach ($linhas as $row) {
            [$potencial, $crescimento] = $this->potencialECrescimento(
                (int) $row->total_anos_eleicao,
                $row->votos_primeiro_ano !== null ? (float) $row->votos_primeiro_ano : null,
                $row->votos_ultimo_ano !== null ? (float) $row->votos_ultimo_ano : null,
            );

            $percentual = ($row->votos_ano_base !== null && $row->total_eleitores_ano_base !== null && (float) $row->total_eleitores_ano_base > 0)
                ? round(((float) $row->votos_ano_base / (float) $row->total_eleitores_ano_base) * 100, 2)
                : null;

            $liderancasTotal = (int) $row->liderancas_total;
            $aliados = (int) $row->liderancas_aliados;
            $oposicao = (int) $row->liderancas_oposicao;
            $acoesTotal = (int) $row->acoes_total;

            $rank = $row->deputados_acima !== null ? (int) $row->deputados_acima + 1 : null;

            // Sub-notas comuns a ambos os cálculos.
            $sinalPenetracao = $this->subnotaPenetracao($percentual);
            $sinalTendencia = $this->subnotaTendencia($crescimento);
            $sinalCompetitividade = $this->subnotaCompetitividade(
                $row->n_deputados_ano_base !== null ? (int) $row->n_deputados_ano_base : null,
                $row->votos_ano_base !== null ? (float) $row->votos_ano_base : null,
                $row->total_votos_deputados_ano_base !== null ? (float) $row->total_votos_deputados_ano_base : null,
                $rank,
            );
            $sinalPresenca = $this->subnotaPresenca($acoesTotal);

            // Eixos comuns.
            $eixosBase = [
                ['peso' => C::PESO_PENETRACAO, 'sinal' => $sinalPenetracao],
                ['peso' => C::PESO_TENDENCIA, 'sinal' => $sinalTendencia],
                ['peso' => C::PESO_COMPETITIVIDADE, 'sinal' => $sinalCompetitividade],
                ['peso' => C::PESO_PRESENCA, 'sinal' => $sinalPresenca],
            ];

            // ANTIGO: adiciona o eixo de alinhamento.
            $eixosAntigo = $eixosBase;
            $eixosAntigo[] = [
                'peso' => self::PESO_ALINHAMENTO_ANTIGO,
                'sinal' => $this->subnotaAlinhamento($liderancasTotal, $aliados, $oposicao),
            ];

            $statusAntigo = $this->derivarStatus($eixosAntigo, $crescimento, (int) $row->total_anos_eleicao, $liderancasTotal, $acoesTotal);
            $statusNovo = $this->derivarStatus($eixosBase, $crescimento, (int) $row->total_anos_eleicao, $liderancasTotal, $acoesTotal);

            if ($statusAntigo !== $statusNovo) {
                $afetados++;
                $chave = "{$statusAntigo} -> {$statusNovo}";
                $transicoes[$chave] = ($transicoes[$chave] ?? 0) + 1;
            }
        }

        arsort($transicoes);

        return [$afetados, $transicoes, $linhas->count()];
    }

    /**
     * Replica a query agregada do lote (ClassificacaoEstrategicaService::
     * calcularEmLote), acrescentando as colunas aliados/oposicao necessárias
     * para reconstruir o eixo de alinhamento ANTIGO.
     */
    private function agregar(Deputado $deputado)
    {
        $anoBase = DB::table('votacao')
            ->where('titulo_eleitoral_candidato', $deputado->titulo_eleitoral)
            ->whereIn('cargo', self::CARGOS_DEPUTADO)
            ->max('ano');

        $subAnos = DB::table('votacao')
            ->select('id_municipio', DB::raw('MIN(ano) as ano_min'), DB::raw('MAX(ano) as ano_max'), DB::raw('COUNT(DISTINCT ano) as total_anos'))
            ->where('titulo_eleitoral_candidato', $deputado->titulo_eleitoral)
            ->whereIn('cargo', self::CARGOS_DEPUTADO)
            ->groupBy('id_municipio');

        $votosPrimeiroAno = DB::table('votacao as v')
            ->joinSub($subAnos, 'a', fn ($j) => $j->on('v.id_municipio', '=', 'a.id_municipio')->on('v.ano', '=', 'a.ano_min'))
            ->where('v.titulo_eleitoral_candidato', $deputado->titulo_eleitoral)
            ->whereIn('v.cargo', self::CARGOS_DEPUTADO)
            ->groupBy('v.id_municipio')
            ->select('v.id_municipio', DB::raw('SUM(v.votos) as votos'));

        $votosUltimoAno = DB::table('votacao as v')
            ->joinSub($subAnos, 'a', fn ($j) => $j->on('v.id_municipio', '=', 'a.id_municipio')->on('v.ano', '=', 'a.ano_max'))
            ->where('v.titulo_eleitoral_candidato', $deputado->titulo_eleitoral)
            ->whereIn('v.cargo', self::CARGOS_DEPUTADO)
            ->groupBy('v.id_municipio')
            ->select('v.id_municipio', DB::raw('SUM(v.votos) as votos'));

        $subLiderancas = DB::table('liderancas')
            ->select(
                'id_municipio',
                DB::raw('COUNT(*) as total'),
                DB::raw("SUM(CASE WHEN alinhamento = 'aliado' THEN 1 ELSE 0 END) as aliados"),
                DB::raw("SUM(CASE WHEN alinhamento = 'oposicao' THEN 1 ELSE 0 END) as oposicao")
            )
            ->where('deputado_id', $deputado->id)
            ->groupBy('id_municipio');

        $subAcoes = DB::table('acoes')
            ->select('id_municipio', DB::raw('COUNT(*) as acoes_total'))
            ->where('deputado_id', $deputado->id)
            ->groupBy('id_municipio');

        $query = DB::table('municipios as m')
            ->leftJoinSub($subAnos, 'an', 'an.id_municipio', '=', 'm.id_municipio')
            ->leftJoinSub($votosPrimeiroAno, 'vp', 'vp.id_municipio', '=', 'm.id_municipio')
            ->leftJoinSub($votosUltimoAno, 'vu', 'vu.id_municipio', '=', 'm.id_municipio')
            ->leftJoinSub($subLiderancas, 'la', 'la.id_municipio', '=', 'm.id_municipio')
            ->leftJoinSub($subAcoes, 'ac', 'ac.id_municipio', '=', 'm.id_municipio')
            ->select([
                'm.id_municipio',
                DB::raw('IFNULL(an.total_anos, 0) as total_anos_eleicao'),
                DB::raw('vp.votos as votos_primeiro_ano'),
                DB::raw('vu.votos as votos_ultimo_ano'),
                DB::raw('IFNULL(la.total, 0) as liderancas_total'),
                DB::raw('IFNULL(la.aliados, 0) as liderancas_aliados'),
                DB::raw('IFNULL(la.oposicao, 0) as liderancas_oposicao'),
                DB::raw('IFNULL(ac.acoes_total, 0) as acoes_total'),
            ]);

        if ($anoBase) {
            $subVotos = DB::table('votacao')
                ->select('id_municipio', DB::raw('SUM(votos) as votos'))
                ->where('titulo_eleitoral_candidato', $deputado->titulo_eleitoral)
                ->where('ano', $anoBase)
                ->whereIn('cargo', self::CARGOS_DEPUTADO)
                ->groupBy('id_municipio');

            $subEleitores = DB::table('eleitores')->select('id_municipio', 'total_eleitores')->where('ano', $anoBase);

            $depMuni = DB::table('votacao')
                ->select('id_municipio', 'titulo_eleitoral_candidato', DB::raw('SUM(votos) as v'))
                ->whereIn('cargo', self::CARGOS_DEPUTADO)
                ->where('ano', $anoBase)
                ->groupBy('id_municipio', 'titulo_eleitoral_candidato');

            $muniStats = DB::query()->fromSub($depMuni, 'dm')
                ->select('id_municipio', DB::raw('SUM(v) as total_votos_deputados'), DB::raw('COUNT(*) as n_deputados'))
                ->groupBy('id_municipio');

            $rankCalc = DB::query()->fromSub($subVotos, 's')
                ->leftJoinSub($depMuni, 'o', fn ($j) => $j->on('o.id_municipio', '=', 's.id_municipio')->on('o.v', '>', 's.votos'))
                ->select('s.id_municipio', DB::raw('COUNT(o.titulo_eleitoral_candidato) as deputados_acima'))
                ->groupBy('s.id_municipio');

            $query->leftJoinSub($subVotos, 'v', 'v.id_municipio', '=', 'm.id_municipio')
                ->leftJoinSub($subEleitores, 'e', 'e.id_municipio', '=', 'm.id_municipio')
                ->leftJoinSub($muniStats, 'ms', 'ms.id_municipio', '=', 'm.id_municipio')
                ->leftJoinSub($rankCalc, 'rk', 'rk.id_municipio', '=', 'm.id_municipio')
                ->addSelect([
                    DB::raw('v.votos as votos_ano_base'),
                    DB::raw('e.total_eleitores as total_eleitores_ano_base'),
                    DB::raw('ms.total_votos_deputados as total_votos_deputados_ano_base'),
                    DB::raw('ms.n_deputados as n_deputados_ano_base'),
                    DB::raw('rk.deputados_acima as deputados_acima'),
                ]);
        } else {
            $query->addSelect([
                DB::raw('NULL as votos_ano_base'),
                DB::raw('NULL as total_eleitores_ano_base'),
                DB::raw('NULL as total_votos_deputados_ano_base'),
                DB::raw('NULL as n_deputados_ano_base'),
                DB::raw('NULL as deputados_acima'),
            ]);
        }

        return $query->get();
    }

    // ------------------------------------------------------------------
    // Sub-notas e derivação — espelham ClassificacaoEstrategicaService.
    // ------------------------------------------------------------------

    /** @return array{0:string,1:float|null} */
    private function potencialECrescimento(int $totalAnos, ?float $primeiro, ?float $ultimo): array
    {
        if ($totalAnos === 0) {
            return ['Sem histórico', null];
        }
        if ($totalAnos === 1) {
            return ['Indefinido', null];
        }

        $crescimento = ($primeiro !== null && $primeiro > 0)
            ? round((($ultimo - $primeiro) / $primeiro) * 100, 2)
            : null;

        return ['', $crescimento];
    }

    private function subnotaPenetracao(?float $percentual): ?float
    {
        if ($percentual === null) {
            return null;
        }
        if ($percentual >= C::PENETRACAO_ALTA_PERCENTUAL) {
            return 1.0;
        }
        $corte = C::CORTE_MINIMO_PENETRACAO * 100;
        if ($percentual < $corte) {
            return 0.1;
        }

        return round(0.1 + (($percentual - $corte) / (C::PENETRACAO_ALTA_PERCENTUAL - $corte)) * 0.9, 4);
    }

    private function subnotaTendencia(?float $crescimento): ?float
    {
        if ($crescimento === null) {
            return null;
        }
        if ($crescimento > C::CRESCIMENTO_ALTO_PERCENTUAL) {
            return 1.0;
        }
        if ($crescimento > 0) {
            return 0.6;
        }
        if ($crescimento > -C::CRESCIMENTO_ALTO_PERCENTUAL) {
            return 0.4;
        }

        return 0.0;
    }

    /** Eixo ANTIGO de alinhamento (Favorável/Desfavorável/Neutro). */
    private function subnotaAlinhamento(int $liderancasTotal, int $aliados, int $oposicao): ?float
    {
        if ($liderancasTotal === 0) {
            return null;
        }
        if ($aliados > $oposicao) {
            return 1.0;
        }
        if ($oposicao > $aliados) {
            return 0.0;
        }

        return 0.5;
    }

    private function subnotaCompetitividade(?int $nDeputados, ?float $votos, ?float $totalVotos, ?int $rank): ?float
    {
        if ($nDeputados === null || $nDeputados <= 1 || $votos === null || $totalVotos === null || $totalVotos <= 0 || $rank === null) {
            return null;
        }
        $share = $votos / $totalVotos;
        $rankScore = $rank === 1 ? 1.0 : ($rank <= 3 ? 0.7 : ($rank <= 10 ? 0.35 : 0.1));
        $shareScore = min(1.0, $share / C::SHARE_COMPETITIVO_ALTO);

        return round(($rankScore + $shareScore) / 2, 4);
    }

    private function subnotaPresenca(int $acoesTotal): ?float
    {
        if ($acoesTotal === 0) {
            return null;
        }
        if ($acoesTotal >= 10) {
            return 1.0;
        }
        if ($acoesTotal >= 5) {
            return 0.7;
        }

        return 0.4;
    }

    /**
     * @param  array<int, array{peso:float, sinal:float|null}>  $eixos
     */
    private function calcularScore(array $eixos): ?float
    {
        $somaPesos = 0.0;
        $somaPonderada = 0.0;
        foreach ($eixos as $eixo) {
            if ($eixo['sinal'] === null) {
                continue;
            }
            $somaPesos += $eixo['peso'];
            $somaPonderada += $eixo['sinal'] * $eixo['peso'];
        }

        return $somaPesos <= 0 ? null : $somaPonderada / $somaPesos;
    }

    /**
     * @param  array<int, array{peso:float, sinal:float|null}>  $eixos
     */
    private function derivarStatus(array $eixos, ?float $crescimento, int $totalAnos, int $liderancasTotal, int $acoesTotal): string
    {
        if ($totalAnos === 0 && $liderancasTotal === 0 && $acoesTotal === 0) {
            return 'sem_informacoes';
        }
        if ($crescimento !== null && $crescimento <= -C::CRESCIMENTO_ALTO_PERCENTUAL) {
            return 'critico';
        }

        $score = $this->calcularScore($eixos);
        if ($score === null) {
            return 'atencao';
        }
        if ($score >= C::FAIXA_FORTE) {
            return 'forte';
        }
        if ($score >= C::FAIXA_CRESCIMENTO) {
            return 'crescimento';
        }
        if ($score >= C::FAIXA_ATENCAO) {
            return 'atencao';
        }

        return 'critico';
    }
}
