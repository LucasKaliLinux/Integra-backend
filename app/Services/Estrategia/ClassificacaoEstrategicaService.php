<?php

namespace App\Services\Estrategia;

use App\Models\Acao;
use App\Models\Deputado;
use App\Models\Lideranca;
use App\Models\Municipio;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Fonte única de verdade para o "Status Estratégico" categórico de um
 * município para o deputado autenticado (enum `status_estrategico`) e para os
 * eixos que o compõem (penetração/tendência eleitoral, alinhamento político
 * local, competitividade entre deputados e presença do gabinete).
 *
 * Os cálculos aqui reproduzem — sem reinventar uma terceira fórmula — os já
 * usados em EstrategiaController (penetração eleitoral no ano-base) e
 * EstrategiaMunicipioController (potencial/crescimento eleitoral e alinhamento
 * político). O vocabulário de confiabilidade e o tratamento de anos sem
 * candidatura seguem o padrão determinístico de InsightContextBuilder.
 *
 * A classificação é DETERMINÍSTICA (cálculo direto do banco) — não há nenhuma
 * chamada de IA aqui. Qualquer novo consumidor destes eixos (mapa estratégico,
 * resumo de município, etc.) deve passar por este Service — nunca duplicar a
 * lógica.
 *
 * Degradação graciosa: um município é classificado com QUALQUER eixo
 * disponível. Só cai em `sem_informacoes` quando NENHUM eixo existe (sem
 * histórico eleitoral, sem lideranças e sem ações). O score final é
 * normalizado apenas pelos pesos dos eixos presentes — a ausência de um eixo
 * não penaliza, apenas reduz a confiança do resultado.
 */
class ClassificacaoEstrategicaService
{
    /**
     * Cargos considerados no cálculo eleitoral do deputado — mesmo filtro
     * usado em EstrategiaController e EstrategiaMunicipioController.
     */
    private const CARGOS_DEPUTADO = ['deputado estadual', 'deputado federal'];

    /**
     * Corte mínimo de penetração eleitoral (votos / eleitores) — mesmo valor
     * usado como piso de elegibilidade em EstrategiaController::autoSelect()
     * (CORTE_MINIMO_PENETRACAO). Expresso em fração (0.02 = 2%). Abaixo dele a
     * força eleitoral é considerada "baixa" (sub-nota mínima de penetração).
     */
    public const CORTE_MINIMO_PENETRACAO = 0.02;

    /**
     * Penetração eleitoral (percentual, 0-100) a partir da qual a força é
     * considerada "alta" o bastante para saturar a sub-nota de penetração.
     */
    public const PENETRACAO_ALTA_PERCENTUAL = 10.0;

    /**
     * Crescimento (%) entre a primeira e a última eleição do deputado no
     * município acima do qual a tendência é "Alta". Uma queda igual ou maior
     * (em módulo) é tratada como "queda acentuada": força `critico`
     * independentemente do score (override de regra).
     */
    public const CRESCIMENTO_ALTO_PERCENTUAL = 15.0;

    /**
     * Pesos de cada eixo no score ponderado (Fase 3/4). Calibráveis. Somam
     * 1.0 quando TODOS os eixos estão presentes; o score é sempre normalizado
     * pela soma dos pesos dos eixos efetivamente disponíveis.
     */
    public const PESO_PENETRACAO = 0.30;

    public const PESO_TENDENCIA = 0.25;

    public const PESO_ALINHAMENTO = 0.20;

    public const PESO_COMPETITIVIDADE = 0.15;

    public const PESO_PRESENCA = 0.10;

    /**
     * Faixas de corte do score (0.0–1.0) para o enum de status. Ordem de
     * avaliação decrescente: >= FORTE → forte; >= CRESCIMENTO → crescimento;
     * >= ATENCAO → atencao; abaixo → critico.
     */
    public const FAIXA_FORTE = 0.70;

    public const FAIXA_CRESCIMENTO = 0.45;

    public const FAIXA_ATENCAO = 0.25;

    /**
     * Share de votos (entre deputados do município, no ano-base) a partir do
     * qual a componente de "fatia" da competitividade satura em 1.0.
     */
    public const SHARE_COMPETITIVO_ALTO = 0.15;

    /**
     * Calcula o status estratégico de TODOS os municípios do universo
     * (tabela `municipios`) para o deputado autenticado, em lote — uma única
     * passada de queries agregadas (leftJoinSub/groupBy), sem N+1.
     *
     * @return Collection<int, array<string, mixed>> indexada por id_municipio
     */
    public function calcularEmLote(Deputado $deputado): Collection
    {
        $anoBase = $this->resolverAnoBase($deputado);

        $subAnos = DB::table('votacao')
            ->select(
                'id_municipio',
                DB::raw('MIN(ano) as ano_min'),
                DB::raw('MAX(ano) as ano_max'),
                DB::raw('COUNT(DISTINCT ano) as total_anos')
            )
            ->where('titulo_eleitoral_candidato', $deputado->titulo_eleitoral)
            ->whereIn('cargo', self::CARGOS_DEPUTADO)
            ->groupBy('id_municipio');

        // Votos do deputado no primeiro e no último ano em que ele teve
        // votação registrada em cada município. Como `subAnos` filtra por
        // titulo do deputado, ano_min/ano_max são anos em que ELE concorreu —
        // logo o crescimento já é medido entre eleições COM candidatura,
        // descontando estruturalmente anos sem candidatura (padrão de
        // InsightContextBuilder::eleicoesSemCandidatura()), sem inflar o custo
        // do lote de ~417 municípios com uma série completa por município.
        $votosPrimeiroAno = DB::table('votacao as v')
            ->joinSub($subAnos, 'a', function ($join) {
                $join->on('v.id_municipio', '=', 'a.id_municipio')
                    ->on('v.ano', '=', 'a.ano_min');
            })
            ->where('v.titulo_eleitoral_candidato', $deputado->titulo_eleitoral)
            ->whereIn('v.cargo', self::CARGOS_DEPUTADO)
            ->groupBy('v.id_municipio')
            ->select('v.id_municipio', DB::raw('SUM(v.votos) as votos'));

        $votosUltimoAno = DB::table('votacao as v')
            ->joinSub($subAnos, 'a', function ($join) {
                $join->on('v.id_municipio', '=', 'a.id_municipio')
                    ->on('v.ano', '=', 'a.ano_max');
            })
            ->where('v.titulo_eleitoral_candidato', $deputado->titulo_eleitoral)
            ->whereIn('v.cargo', self::CARGOS_DEPUTADO)
            ->groupBy('v.id_municipio')
            ->select('v.id_municipio', DB::raw('SUM(v.votos) as votos'));

        $subLiderancas = Lideranca::query()
            ->select(
                'id_municipio',
                DB::raw('COUNT(*) as total'),
                DB::raw("SUM(CASE WHEN alinhamento = 'aliado' THEN 1 ELSE 0 END) as aliados"),
                DB::raw("SUM(CASE WHEN alinhamento = 'oposicao' THEN 1 ELSE 0 END) as oposicao")
            )
            ->where('deputado_id', $deputado->id)
            ->groupBy('id_municipio');

        // Presença do gabinete (Fase 4): agregados de ações por município que
        // antes só existiam em overview()/show(). Também fornece o acoesTotal
        // usado pelo guardrail de sem_informacoes (Fase 1).
        [$statusConcluidaId, $statusDirecionadosIds] = $this->idsStatusAcao();
        $subAcoes = DB::table('acoes')
            ->select(
                'id_municipio',
                DB::raw('COUNT(*) as acoes_total'),
                DB::raw('SUM(CASE WHEN status_id = '.(int) $statusConcluidaId.' THEN 1 ELSE 0 END) as acoes_concluidas'),
                DB::raw('SUM(CASE WHEN status_id IN ('.$this->inList($statusDirecionadosIds).') THEN valor ELSE 0 END) as investimento_direcionado')
            )
            ->where('deputado_id', $deputado->id)
            ->groupBy('id_municipio');

        $query = Municipio::query()
            ->from('municipios as m')
            ->leftJoinSub($subAnos, 'an', 'an.id_municipio', '=', 'm.id_municipio')
            ->leftJoinSub($votosPrimeiroAno, 'vp', 'vp.id_municipio', '=', 'm.id_municipio')
            ->leftJoinSub($votosUltimoAno, 'vu', 'vu.id_municipio', '=', 'm.id_municipio')
            ->leftJoinSub($subLiderancas, 'la', 'la.id_municipio', '=', 'm.id_municipio')
            ->leftJoinSub($subAcoes, 'ac', 'ac.id_municipio', '=', 'm.id_municipio')
            ->select([
                'm.id_municipio',
                'm.nome',
                DB::raw('IFNULL(an.total_anos, 0) as total_anos_eleicao'),
                DB::raw('vp.votos as votos_primeiro_ano'),
                DB::raw('vu.votos as votos_ultimo_ano'),
                DB::raw('IFNULL(la.total, 0) as liderancas_total'),
                DB::raw('IFNULL(la.aliados, 0) as liderancas_aliados'),
                DB::raw('IFNULL(la.oposicao, 0) as liderancas_oposicao'),
                DB::raw('IFNULL(ac.acoes_total, 0) as acoes_total'),
                DB::raw('IFNULL(ac.acoes_concluidas, 0) as acoes_concluidas'),
                DB::raw('IFNULL(ac.investimento_direcionado, 0) as investimento_direcionado'),
                // Tem alguma liderança com registro em liderancas_politicas —
                // ponto de confiabilidade "tem_lideranca_politica" (mesma
                // heurística de InsightContextBuilder::confiabilidade()).
                DB::raw('EXISTS (SELECT 1 FROM liderancas l JOIN liderancas_politicas lp ON lp.lideranca_id = l.id WHERE l.deputado_id = '.(int) $deputado->id.' AND l.id_municipio = m.id_municipio) as tem_lideranca_politica'),
                // EXISTS (não JOIN) de propósito: user_municipios tem UNIQUE em
                // [user_id, id_municipio], não [deputado_id, id_municipio] — um
                // JOIN duplicaria a linha do município quando mais de um usuário
                // do mesmo deputado o selecionou (mesmo cuidado documentado em
                // AniversarioMunicipioController).
                DB::raw('EXISTS (SELECT 1 FROM user_municipios um WHERE um.id_municipio = m.id_municipio AND um.deputado_id = '.(int) $deputado->id.') as na_estrategia'),
            ]);

        if ($anoBase) {
            $subVotosAnoBase = $this->subVotosPorMunicipio($deputado, $anoBase);
            $subEleitoresAnoBase = DB::table('eleitores')
                ->select('id_municipio', 'total_eleitores')
                ->where('ano', $anoBase);

            // Competitividade (Fase 4): votos por (município, deputado) no
            // ano-base — base para total de votos de deputados, contagem de
            // deputados e rank do deputado autenticado no município.
            $depMuni = DB::table('votacao')
                ->select('id_municipio', 'titulo_eleitoral_candidato', DB::raw('SUM(votos) as v'))
                ->whereIn('cargo', self::CARGOS_DEPUTADO)
                ->where('ano', $anoBase)
                ->groupBy('id_municipio', 'titulo_eleitoral_candidato');

            $muniStats = DB::query()
                ->fromSub($depMuni, 'dm')
                ->select('id_municipio', DB::raw('SUM(v) as total_votos_deputados'), DB::raw('COUNT(*) as n_deputados'))
                ->groupBy('id_municipio');

            // Rank do deputado = 1 + nº de deputados com mais votos que ele no
            // município (junção da linha dele contra as demais linhas de deputados).
            $rankCalc = DB::query()
                ->fromSub($subVotosAnoBase, 's')
                ->leftJoinSub($depMuni, 'o', function ($join) {
                    $join->on('o.id_municipio', '=', 's.id_municipio')
                        ->on('o.v', '>', 's.votos');
                })
                ->select('s.id_municipio', DB::raw('COUNT(o.titulo_eleitoral_candidato) as deputados_acima'))
                ->groupBy('s.id_municipio');

            $query->leftJoinSub($subVotosAnoBase, 'v', 'v.id_municipio', '=', 'm.id_municipio')
                ->leftJoinSub($subEleitoresAnoBase, 'e', 'e.id_municipio', '=', 'm.id_municipio')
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

        return $query->get()
            ->map(fn ($row) => $this->montarLinha($row))
            ->keyBy('id_municipio');
    }

    /**
     * Calcula o status estratégico de UM único município — usado por endpoints
     * que já carregam outros dados daquele município (overview, resumo do mapa)
     * e não precisam pagar o custo do lote inteiro.
     *
     * @return array<string, mixed>
     */
    public function calcularParaMunicipio(Deputado $deputado, int $idMunicipio): array
    {
        $anoBase = $this->resolverAnoBase($deputado);

        $percentualVotos = null;
        $votosAnoBase = null;
        $nDeputados = null;
        $totalVotosDeputados = null;
        $rank = null;

        if ($anoBase) {
            $votosAnoBase = (float) DB::table('votacao')
                ->where('titulo_eleitoral_candidato', $deputado->titulo_eleitoral)
                ->where('id_municipio', $idMunicipio)
                ->where('ano', $anoBase)
                ->whereIn('cargo', self::CARGOS_DEPUTADO)
                ->sum('votos');

            $totalEleitoresAnoBase = DB::table('eleitores')
                ->where('id_municipio', $idMunicipio)
                ->where('ano', $anoBase)
                ->value('total_eleitores');

            if ($totalEleitoresAnoBase) {
                $percentualVotos = round(($votosAnoBase / (float) $totalEleitoresAnoBase) * 100, 2);
            }

            // Competitividade: votos por deputado no município no ano-base.
            $depMuni = DB::table('votacao')
                ->select('titulo_eleitoral_candidato', DB::raw('SUM(votos) as v'))
                ->where('id_municipio', $idMunicipio)
                ->where('ano', $anoBase)
                ->whereIn('cargo', self::CARGOS_DEPUTADO)
                ->groupBy('titulo_eleitoral_candidato')
                ->get();

            $nDeputados = $depMuni->count();
            $totalVotosDeputados = (float) $depMuni->sum('v');
            $rank = 1 + $depMuni->where('v', '>', $votosAnoBase)->count();
        }

        $evolucaoVotos = DB::table('votacao')
            ->select('ano', DB::raw('SUM(votos) as total_votos'))
            ->where('titulo_eleitoral_candidato', $deputado->titulo_eleitoral)
            ->where('id_municipio', $idMunicipio)
            ->whereIn('cargo', self::CARGOS_DEPUTADO)
            ->groupBy('ano')
            ->orderBy('ano', 'ASC')
            ->get();

        $liderancas = Lideranca::where('deputado_id', $deputado->id)
            ->where('id_municipio', $idMunicipio)
            ->select(
                DB::raw('COUNT(*) as total'),
                DB::raw("SUM(CASE WHEN alinhamento = 'aliado' THEN 1 ELSE 0 END) as aliados"),
                DB::raw("SUM(CASE WHEN alinhamento = 'oposicao' THEN 1 ELSE 0 END) as oposicao")
            )
            ->first();

        $temPolitica = DB::table('liderancas as l')
            ->join('liderancas_politicas as lp', 'lp.lideranca_id', '=', 'l.id')
            ->where('l.deputado_id', $deputado->id)
            ->where('l.id_municipio', $idMunicipio)
            ->exists();

        // Presença do gabinete (ações).
        [$statusConcluidaId, $statusDirecionadosIds] = $this->idsStatusAcao();
        $acoesTotal = (int) Acao::where('deputado_id', $deputado->id)
            ->where('id_municipio', $idMunicipio)
            ->count();
        $acoesConcluidas = (int) Acao::where('deputado_id', $deputado->id)
            ->where('id_municipio', $idMunicipio)
            ->where('status_id', $statusConcluidaId)
            ->count();
        $investimento = (float) Acao::where('deputado_id', $deputado->id)
            ->where('id_municipio', $idMunicipio)
            ->whereIn('status_id', $statusDirecionadosIds)
            ->sum('valor');

        $naEstrategia = DB::table('user_municipios')
            ->where('id_municipio', $idMunicipio)
            ->where('deputado_id', $deputado->id)
            ->exists();

        $resultado = $this->montarResultado(
            totalAnosEleicao: $evolucaoVotos->count(),
            votosPrimeiroAno: $evolucaoVotos->first()?->total_votos !== null ? (float) $evolucaoVotos->first()->total_votos : null,
            votosUltimoAno: $evolucaoVotos->last()?->total_votos !== null ? (float) $evolucaoVotos->last()->total_votos : null,
            percentualVotos: $percentualVotos,
            liderancasTotal: (int) ($liderancas->total ?? 0),
            liderancasAliados: (int) ($liderancas->aliados ?? 0),
            liderancasOposicao: (int) ($liderancas->oposicao ?? 0),
            temPolitica: $temPolitica,
            acoesTotal: $acoesTotal,
            acoesConcluidas: $acoesConcluidas,
            investimentoDirecionado: $investimento,
            votosAnoBase: $votosAnoBase,
            totalVotosDeputados: $totalVotosDeputados,
            nDeputados: $nDeputados,
            rank: $rank,
            naEstrategia: $naEstrategia,
        );

        return ['id_municipio' => $idMunicipio] + $resultado;
    }

    /**
     * Resolve o ano-base (ano eleitoral mais recente com dados de votação para
     * o deputado autenticado), em cache por 1h. Mesma chave de cache usada em
     * EstrategiaController::resolverAnoBase() — de propósito, para as duas
     * classes compartilharem a mesma entrada de cache.
     */
    private function resolverAnoBase(Deputado $deputado): ?int
    {
        return Cache::remember("ano_base_{$deputado->titulo_eleitoral}", 3600, function () use ($deputado) {
            return DB::table('votacao')
                ->where('titulo_eleitoral_candidato', $deputado->titulo_eleitoral)
                ->whereIn('cargo', self::CARGOS_DEPUTADO)
                ->max('ano');
        });
    }

    /**
     * Subquery com o total de votos do deputado por município, no ano-base
     * informado — mesma lógica de EstrategiaController::subVotosQuery().
     */
    private function subVotosPorMunicipio(Deputado $deputado, int $anoBase)
    {
        return DB::table('votacao')
            ->select('id_municipio', DB::raw('SUM(votos) as votos'))
            ->where('titulo_eleitoral_candidato', $deputado->titulo_eleitoral)
            ->where('ano', $anoBase)
            ->whereIn('cargo', self::CARGOS_DEPUTADO)
            ->groupBy('id_municipio');
    }

    /**
     * IDs de status_acao para a "concluída" e para os status que caracterizam
     * investimento direcionado — mesmo conjunto de slugs usado em
     * EstrategiaMunicipioController e InsightContextBuilder.
     *
     * @return array{0:int|null,1:array<int,int>}
     */
    private function idsStatusAcao(): array
    {
        $concluida = DB::table('status_acao')->where('slug', 'concluida')->value('id');
        $direcionados = DB::table('status_acao')
            ->whereIn('slug', ['aprovada', 'em_execucao', 'concluida'])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return [$concluida !== null ? (int) $concluida : 0, $direcionados];
    }

    /**
     * Lista de inteiros seguros (já convertidos) para embutir numa cláusula
     * IN(...) de DB::raw. Vazia vira `0` (nenhum id casa).
     *
     * @param  array<int,int>  $ids
     */
    private function inList(array $ids): string
    {
        return empty($ids) ? '0' : implode(',', array_map('intval', $ids));
    }

    /**
     * Classifica o alinhamento político local a partir da contagem de
     * lideranças aliadas vs. oposição — idêntico ao que
     * EstrategiaMunicipioController::overview() calculava inline.
     */
    private function classificarAlinhamento(int $total, int $aliados, int $oposicao): string
    {
        if ($total > 0) {
            if ($aliados > $oposicao) {
                return 'Favorável';
            }

            if ($oposicao > $aliados) {
                return 'Desfavorável';
            }
        }

        return 'Neutro';
    }

    /**
     * Classifica o potencial eleitoral e calcula o crescimento percentual entre
     * a primeira e a última eleição do deputado no município — idêntico ao que
     * EstrategiaMunicipioController::overview() calculava inline. Como primeiro
     * e último ano vêm SEMPRE de eleições em que o deputado concorreu, anos sem
     * candidatura já ficam de fora (não são lidos como queda de votos).
     *
     * @return array{0: string, 1: float|null} [potencial_eleitoral, crescimento_percentual]
     */
    private function derivarPotencialECrescimento(int $totalAnos, ?float $primeiro, ?float $ultimo): array
    {
        if ($totalAnos === 0) {
            return ['Sem histórico', null];
        }

        if ($totalAnos === 1) {
            return ['Indefinido', null];
        }

        $crescimentoPercentual = ($primeiro !== null && $primeiro > 0)
            ? round((($ultimo - $primeiro) / $primeiro) * 100, 2)
            : null;

        if ($crescimentoPercentual !== null && $crescimentoPercentual > self::CRESCIMENTO_ALTO_PERCENTUAL) {
            $potencial = 'Alto';
        } elseif ($crescimentoPercentual !== null && $crescimentoPercentual > 0) {
            $potencial = 'Médio';
        } else {
            $potencial = 'Baixo';
        }

        return [$potencial, $crescimentoPercentual];
    }

    // ------------------------------------------------------------------
    // Sub-notas por eixo (0.0–1.0) ou null quando o eixo está ausente.
    // A ausência (null) é o que dá a degradação graciosa: o eixo apenas não
    // entra no score em vez de forçar uma penalização.
    // ------------------------------------------------------------------

    private function subnotaPenetracao(?float $percentual): ?float
    {
        if ($percentual === null) {
            return null;
        }

        if ($percentual >= self::PENETRACAO_ALTA_PERCENTUAL) {
            return 1.0;
        }

        $corte = self::CORTE_MINIMO_PENETRACAO * 100;

        if ($percentual < $corte) {
            return 0.1;
        }

        return round(0.1 + (($percentual - $corte) / (self::PENETRACAO_ALTA_PERCENTUAL - $corte)) * 0.9, 4);
    }

    private function subnotaTendencia(?float $crescimento): ?float
    {
        if ($crescimento === null) {
            return null;
        }

        if ($crescimento > self::CRESCIMENTO_ALTO_PERCENTUAL) {
            return 1.0;
        }

        if ($crescimento > 0) {
            return 0.6;
        }

        if ($crescimento > -self::CRESCIMENTO_ALTO_PERCENTUAL) {
            return 0.4;
        }

        return 0.0;
    }

    private function subnotaAlinhamento(int $liderancasTotal, string $alinhamento): ?float
    {
        if ($liderancasTotal === 0) {
            return null;
        }

        return match ($alinhamento) {
            'Favorável' => 1.0,
            'Desfavorável' => 0.0,
            default => 0.5,
        };
    }

    private function subnotaCompetitividade(?int $nDeputados, ?float $votos, ?float $totalVotos, ?int $rank): ?float
    {
        // Sem competição real (só o deputado no município) ou sem votos no
        // ano-base: o eixo não é informativo — fica ausente.
        if ($nDeputados === null || $nDeputados <= 1 || $votos === null || $totalVotos === null || $totalVotos <= 0 || $rank === null) {
            return null;
        }

        $share = $votos / $totalVotos;

        $rankScore = $rank === 1 ? 1.0 : ($rank <= 3 ? 0.7 : ($rank <= 10 ? 0.35 : 0.1));
        $shareScore = min(1.0, $share / self::SHARE_COMPETITIVO_ALTO);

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
     * Monta a lista de eixos {eixo, valor, peso, sinal}. `sinal` é a sub-nota
     * (0.0–1.0) ou null quando o eixo está ausente. Usada tanto para o score
     * (calcularScore) quanto para o campo `fatores` do contrato.
     *
     * @return array<int, array{eixo:string, valor:mixed, peso:float, sinal:float|null}>
     */
    private function montarEixos(
        ?float $percentualVotos,
        ?float $crescimentoPercentual,
        int $liderancasTotal,
        string $alinhamentoPolitico,
        ?int $nDeputados,
        ?float $votosAnoBase,
        ?float $totalVotosDeputados,
        ?int $rank,
        int $acoesTotal,
    ): array {
        return [
            [
                'eixo' => 'penetracao',
                'valor' => $percentualVotos,
                'peso' => self::PESO_PENETRACAO,
                'sinal' => $this->subnotaPenetracao($percentualVotos),
            ],
            [
                'eixo' => 'tendencia',
                'valor' => $crescimentoPercentual,
                'peso' => self::PESO_TENDENCIA,
                'sinal' => $this->subnotaTendencia($crescimentoPercentual),
            ],
            [
                'eixo' => 'alinhamento',
                'valor' => $liderancasTotal > 0 ? $alinhamentoPolitico : null,
                'peso' => self::PESO_ALINHAMENTO,
                'sinal' => $this->subnotaAlinhamento($liderancasTotal, $alinhamentoPolitico),
            ],
            [
                'eixo' => 'competitividade',
                'valor' => $rank,
                'peso' => self::PESO_COMPETITIVIDADE,
                'sinal' => $this->subnotaCompetitividade($nDeputados, $votosAnoBase, $totalVotosDeputados, $rank),
            ],
            [
                'eixo' => 'presenca',
                'valor' => $acoesTotal,
                'peso' => self::PESO_PRESENCA,
                'sinal' => $this->subnotaPresenca($acoesTotal),
            ],
        ];
    }

    /**
     * Score ponderado (0.0–1.0) a partir dos eixos presentes. A normalização
     * pela soma dos pesos dos eixos disponíveis é o que dá a degradação
     * graciosa: eixos ausentes não penalizam.
     *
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

        if ($somaPesos <= 0) {
            return null;
        }

        return $somaPonderada / $somaPesos;
    }

    /**
     * Deriva o `status_estrategico` (enum) a partir do score ponderado, com
     * dois overrides de regra que precedem o score:
     *  - guardrail sem_informacoes: nenhum eixo disponível (sem histórico
     *    eleitoral E sem lideranças E sem ações);
     *  - queda_acentuada: queda eleitoral >= CRESCIMENTO_ALTO_PERCENTUAL força
     *    `critico`, independente do score (sinal de perda de terreno).
     *
     * @param  array<int, array{peso:float, sinal:float|null}>  $eixos
     */
    private function derivarStatus(
        array $eixos,
        ?float $crescimentoPercentual,
        int $totalAnosEleicao,
        int $liderancasTotal,
        int $acoesTotal,
    ): string {
        // Guardrail: nenhum eixo tem base mínima para avaliar.
        if ($totalAnosEleicao === 0 && $liderancasTotal === 0 && $acoesTotal === 0) {
            return 'sem_informacoes';
        }

        // Override: queda eleitoral acentuada é sempre crítico.
        if ($crescimentoPercentual !== null && $crescimentoPercentual <= -self::CRESCIMENTO_ALTO_PERCENTUAL) {
            return 'critico';
        }

        $score = $this->calcularScore($eixos);

        // Há base de dados (guardrail passou), mas nenhum eixo resultou numa
        // métrica computável — fallback conservador para revisão manual.
        if ($score === null) {
            return 'atencao';
        }

        if ($score >= self::FAIXA_FORTE) {
            return 'forte';
        }

        if ($score >= self::FAIXA_CRESCIMENTO) {
            return 'crescimento';
        }

        if ($score >= self::FAIXA_ATENCAO) {
            return 'atencao';
        }

        return 'critico';
    }

    /**
     * Nível de confiabilidade (alta/media/baixa) por completude — heurística de
     * pontos PORTADA de InsightContextBuilder::confiabilidade() (máx. 8 pontos:
     * >=6 alta, 3–5 media, <3 baixa).
     */
    private function montarConfiabilidade(
        int $numEleicoes,
        int $totalLid,
        bool $temPolitica,
        int $numAcoes,
        bool $temVotos,
    ): string {
        $pontos = 0;
        $pontos += $numEleicoes >= 2 ? 2 : ($numEleicoes === 1 ? 1 : 0);
        $pontos += $totalLid >= 3 ? 2 : ($totalLid >= 1 ? 1 : 0);
        $pontos += $temPolitica ? 1 : 0;
        $pontos += $numAcoes >= 3 ? 2 : ($numAcoes >= 1 ? 1 : 0);
        $pontos += $temVotos ? 1 : 0;

        return $pontos >= 6 ? 'alta' : ($pontos >= 3 ? 'media' : 'baixa');
    }

    /**
     * Lista de eixos ausentes (dados que, se cadastrados, refinariam a
     * classificação). Vocabulário estável para a UI.
     *
     * @return array<int, string>
     */
    private function montarDadosFaltantes(int $totalAnosEleicao, int $liderancasTotal, int $acoesTotal): array
    {
        $faltantes = [];

        if ($liderancasTotal === 0) {
            $faltantes[] = 'liderancas';
        }

        if ($acoesTotal === 0) {
            $faltantes[] = 'acoes';
        }

        if ($totalAnosEleicao === 0) {
            $faltantes[] = 'historico_eleitoral';
        }

        return $faltantes;
    }

    /**
     * Sugestão curta e acionável para o gabinete a partir do status e dos
     * dados faltantes.
     *
     * @param  array<int, string>  $dadosFaltantes
     */
    private function montarSugestao(string $status, array $dadosFaltantes): string
    {
        $rotulos = [
            'forte' => 'Forte',
            'crescimento' => 'Crescimento',
            'atencao' => 'Atenção',
            'critico' => 'Crítico',
            'sem_informacoes' => 'Sem informações',
        ];

        if ($status === 'sem_informacoes') {
            return 'Sem dados suficientes; cadastre lideranças e ações ou aguarde dados eleitorais para classificar este município.';
        }

        $rotulo = $rotulos[$status] ?? $status;

        if (empty($dadosFaltantes)) {
            return "Classificado como {$rotulo} com base em dados completos.";
        }

        $amigaveis = [
            'liderancas' => 'lideranças',
            'acoes' => 'ações',
            'historico_eleitoral' => 'histórico eleitoral',
        ];

        $lista = implode(' e ', array_map(fn ($f) => $amigaveis[$f] ?? $f, $dadosFaltantes));

        return "Classificado como {$rotulo}; cadastre {$lista} para refinar a análise.";
    }

    /**
     * Monta a linha de resultado do LOTE a partir de uma linha crua da query
     * agregada.
     *
     * @return array<string, mixed>
     */
    private function montarLinha(object $row): array
    {
        $resultado = $this->montarResultado(
            totalAnosEleicao: (int) $row->total_anos_eleicao,
            votosPrimeiroAno: $row->votos_primeiro_ano !== null ? (float) $row->votos_primeiro_ano : null,
            votosUltimoAno: $row->votos_ultimo_ano !== null ? (float) $row->votos_ultimo_ano : null,
            percentualVotos: ($row->votos_ano_base !== null && $row->total_eleitores_ano_base !== null && (float) $row->total_eleitores_ano_base > 0)
                ? round(((float) $row->votos_ano_base / (float) $row->total_eleitores_ano_base) * 100, 2)
                : null,
            liderancasTotal: (int) $row->liderancas_total,
            liderancasAliados: (int) $row->liderancas_aliados,
            liderancasOposicao: (int) $row->liderancas_oposicao,
            temPolitica: (bool) $row->tem_lideranca_politica,
            acoesTotal: (int) $row->acoes_total,
            acoesConcluidas: (int) $row->acoes_concluidas,
            investimentoDirecionado: (float) $row->investimento_direcionado,
            votosAnoBase: $row->votos_ano_base !== null ? (float) $row->votos_ano_base : null,
            totalVotosDeputados: $row->total_votos_deputados_ano_base !== null ? (float) $row->total_votos_deputados_ano_base : null,
            nDeputados: $row->n_deputados_ano_base !== null ? (int) $row->n_deputados_ano_base : null,
            rank: $row->deputados_acima !== null ? (int) $row->deputados_acima + 1 : null,
            naEstrategia: (bool) $row->na_estrategia,
        );

        return ['id_municipio' => (int) $row->id_municipio, 'nome' => $row->nome] + $resultado;
    }

    /**
     * Coração da classificação: a partir dos valores crus dos eixos, monta o
     * array de contrato ADITIVO compartilhado por lote e município único.
     *
     * Campos históricos (não podem sumir/renomear): percentual_votos,
     * crescimento_percentual, potencial_eleitoral, alinhamento_politico,
     * liderancas_total, liderancas_aliados, liderancas_oposicao, na_estrategia,
     * status_estrategico. Campos novos (Fase 2): confianca, fatores,
     * dados_faltantes, sugestao.
     *
     * @return array<string, mixed>
     */
    private function montarResultado(
        int $totalAnosEleicao,
        ?float $votosPrimeiroAno,
        ?float $votosUltimoAno,
        ?float $percentualVotos,
        int $liderancasTotal,
        int $liderancasAliados,
        int $liderancasOposicao,
        bool $temPolitica,
        int $acoesTotal,
        int $acoesConcluidas,
        float $investimentoDirecionado,
        ?float $votosAnoBase,
        ?float $totalVotosDeputados,
        ?int $nDeputados,
        ?int $rank,
        bool $naEstrategia,
    ): array {
        [$potencialEleitoral, $crescimentoPercentual] = $this->derivarPotencialECrescimento(
            $totalAnosEleicao,
            $votosPrimeiroAno,
            $votosUltimoAno,
        );

        $alinhamentoPolitico = $this->classificarAlinhamento($liderancasTotal, $liderancasAliados, $liderancasOposicao);

        $eixos = $this->montarEixos(
            percentualVotos: $percentualVotos,
            crescimentoPercentual: $crescimentoPercentual,
            liderancasTotal: $liderancasTotal,
            alinhamentoPolitico: $alinhamentoPolitico,
            nDeputados: $nDeputados,
            votosAnoBase: $votosAnoBase,
            totalVotosDeputados: $totalVotosDeputados,
            rank: $rank,
            acoesTotal: $acoesTotal,
        );

        $statusEstrategico = $this->derivarStatus(
            $eixos,
            $crescimentoPercentual,
            $totalAnosEleicao,
            $liderancasTotal,
            $acoesTotal,
        );

        $confianca = $this->montarConfiabilidade(
            numEleicoes: $totalAnosEleicao,
            totalLid: $liderancasTotal,
            temPolitica: $temPolitica,
            numAcoes: $acoesTotal,
            temVotos: $votosUltimoAno !== null && $votosUltimoAno > 0,
        );

        $dadosFaltantes = $this->montarDadosFaltantes($totalAnosEleicao, $liderancasTotal, $acoesTotal);

        // `fatores` expõe apenas os eixos que efetivamente contribuíram para o
        // score (os presentes) — os ausentes já ficam em `dados_faltantes`.
        $fatores = array_values(array_filter($eixos, fn ($e) => $e['sinal'] !== null));

        return [
            'percentual_votos' => $percentualVotos,
            'crescimento_percentual' => $crescimentoPercentual,
            'potencial_eleitoral' => $potencialEleitoral,
            'alinhamento_politico' => $alinhamentoPolitico,
            'liderancas_total' => $liderancasTotal,
            'liderancas_aliados' => $liderancasAliados,
            'liderancas_oposicao' => $liderancasOposicao,
            'na_estrategia' => $naEstrategia,
            'status_estrategico' => $statusEstrategico,
            // Campos novos (aditivos) — não vazam para o mapa (Resource fixo).
            'confianca' => $confianca,
            'fatores' => $fatores,
            'dados_faltantes' => $dadosFaltantes,
            'sugestao' => $this->montarSugestao($statusEstrategico, $dadosFaltantes),
        ];
    }
}
