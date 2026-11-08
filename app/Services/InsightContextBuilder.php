<?php

namespace App\Services;

use App\Models\Acao;
use App\Models\Lideranca;
use App\Models\Municipio;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Monta o DOSSIÊ determinístico de um município (fonte da verdade dos números).
 *
 * Reaproveita a lógica de EstrategiaMunicipioController (overview / eleitoral /
 * estrutura / show). NÃO usa historico() — este agrupa por created_at; aqui as
 * ações são agregadas pelo ano real (acao.ano).
 *
 * A IA NUNCA gera números: todos os valores saem daqui. O service apenas envia
 * este dossiê ao modelo, que produz a leitura qualitativa.
 */
class InsightContextBuilder
{
    private const CARGOS_DEPUTADO = ['deputado estadual', 'deputado federal'];

    /**
     * @return array{status:string, dossie?:array, motivo?:string, faltantes?:array}
     */
    public function build(Municipio $municipio, User $user): array
    {
        $deputado = $user->deputado;
        $titulo = $deputado->titulo_eleitoral;
        $municipioId = $municipio->id_municipio;

        // ---------------------------------------------------------------
        // Eleitoral — série completa + anos sem candidatura
        // ---------------------------------------------------------------
        $serie = $this->serieEleitoral($titulo, $municipioId);
        $eleicoesSemCandidatura = $this->eleicoesSemCandidatura($municipioId, $serie->pluck('ano'));

        $anoEleitoresGlobal = DB::table('eleitores')->max('ano');
        $totalEleitores = (int) (DB::table('eleitores')
            ->where('id_municipio', $municipioId)
            ->where('ano', $anoEleitoresGlobal)
            ->value('total_eleitores') ?? 0);

        [$potencialEleitoral, $crescimento] = $this->potencialEleitoral($serie);

        // ---------------------------------------------------------------
        // Estrutura política — lideranças + situação eleitoral de cada uma
        // ---------------------------------------------------------------
        $lista = $this->estruturaLiderancas($deputado->id, $municipioId);

        $totalLid = $lista->count();
        $aliados = $lista->where('alinhamento', 'aliado')->count();
        $oposicao = $lista->where('alinhamento', 'oposicao')->count();
        $temPolitica = $lista->contains(fn ($l) => $l['is_politico']);

        $alinhamentoPolitico = 'Neutro';
        if ($totalLid > 0) {
            if ($aliados > $oposicao) {
                $alinhamentoPolitico = 'Favorável';
            } elseif ($oposicao > $aliados) {
                $alinhamentoPolitico = 'Desfavorável';
            }
        }

        // ---------------------------------------------------------------
        // Ações — agregadas por acao.ano (nunca created_at)
        // ---------------------------------------------------------------
        $acoesAgg = $this->acoes($deputado->id, $municipioId);

        // ---------------------------------------------------------------
        // Guardrail global: sem lideranças E sem ações -> não chamar IA
        // ---------------------------------------------------------------
        if ($totalLid === 0 && $acoesAgg['total'] === 0) {
            $faltantes = [];
            if ($totalLid === 0) {
                $faltantes[] = 'lideranças';
            }
            if ($acoesAgg['total'] === 0) {
                $faltantes[] = 'ações';
            }

            return [
                'status' => 'dados_insuficientes',
                'motivo' => 'Este município ainda não possui lideranças nem ações cadastradas para o gabinete. Cadastre dados para gerar um insight confiável.',
                'faltantes' => $faltantes,
            ];
        }

        // ---------------------------------------------------------------
        // Potencial de votos (faixa determinística)
        // ---------------------------------------------------------------
        $capitalAliado = (int) $lista
            ->filter(fn ($l) => $l['is_politico'] && $l['alinhamento'] === 'aliado' && $l['eleito'])
            ->sum(fn ($l) => $l['votos'] ?? 0);

        $baseConsolidada = $serie->isNotEmpty() ? (int) $serie->last()['votos'] : 0;
        $baseConsolidadaAno = $serie->isNotEmpty() ? (int) $serie->last()['ano'] : null;

        $referenciaHistorica = null;
        if ($serie->isNotEmpty()) {
            $melhor = $serie->sortByDesc('votos')->first();
            $referenciaHistorica = ['votos' => (int) $melhor['votos'], 'ano' => (int) $melhor['ano']];
        }

        // ---------------------------------------------------------------
        // Confiabilidade — nível calculado por completude
        // ---------------------------------------------------------------
        $confiabilidade = $this->confiabilidade(
            numEleicoes: $serie->count(),
            totalLid: $totalLid,
            temPolitica: $temPolitica,
            numAcoes: $acoesAgg['total'],
            temVotos: $baseConsolidada > 0,
            oposicao: $oposicao,
            detalheValoresZerados: $acoesAgg['tem_valor_zero'],
            eleicoesSemCandidatura: $eleicoesSemCandidatura,
        );

        // ---------------------------------------------------------------
        // Monta o dossiê
        // ---------------------------------------------------------------
        $dossie = [
            'meta' => [
                'gerado_em' => now()->toDateString(),
                'deputado' => ['cargo' => $deputado->cargo, 'uf' => 'BA'],
                'municipio' => [
                    'nome' => $municipio->nome,
                    'uf' => 'BA',
                    'populacao' => (int) ($municipio->populacao ?? 0),
                ],
            ],
            'confiabilidade' => $confiabilidade,
            'eleitoral' => [
                'total_eleitores' => $totalEleitores,
                'ano_eleitores' => (int) $anoEleitoresGlobal,
                'potencial_eleitoral' => $potencialEleitoral,
                'crescimento_percentual_primeira_ultima' => $crescimento,
                'eleicoes_sem_candidatura' => $eleicoesSemCandidatura->all(),
                'serie' => $serie->all(),
            ],
            'estrutura_politica' => [
                'alinhamento_politico' => $alinhamentoPolitico,
                'liderancas' => [
                    'total' => $totalLid,
                    'aliados' => $aliados,
                    'oposicao' => $oposicao,
                ],
                'liderancas_detalhe' => $this->liderancasDetalhe($lista),
            ],
            'acoes' => [
                'total' => $acoesAgg['total'],
                'concluidas' => $acoesAgg['concluidas'],
                'nao_concluidas' => $acoesAgg['nao_concluidas'],
                'investimento_direcionado' => $acoesAgg['investimento_direcionado'],
                'por_categoria' => $acoesAgg['por_categoria'],
                'detalhe' => $acoesAgg['detalhe'],
            ],
        ];

        // Potencial de votos: só entra com base + capital aliado eleito.
        if ($capitalAliado > 0 && $baseConsolidada > 0) {
            $coefMin = (float) config('services.openai.transferencia_min');
            $coefMax = (float) config('services.openai.transferencia_max');

            $dossie['potencial_votos'] = [
                'base_consolidada' => $baseConsolidada,
                'base_consolidada_ano' => $baseConsolidadaAno,
                'referencia_historica' => $referenciaHistorica,
                'capital_aliado_mobilizavel' => $capitalAliado,
                'composicao' => $this->composicaoPotencial($lista, $coefMin, $coefMax),
                'estimativa_faixa' => [
                    'min' => (int) round($baseConsolidada + $coefMin * $capitalAliado),
                    'max' => (int) round($baseConsolidada + $coefMax * $capitalAliado),
                ],
                'coeficiente_transferencia' => sprintf(
                    '%d%% a %d%% do capital político aliado (parâmetro conservador definido pelo sistema, ajustável pelo gabinete)',
                    (int) round($coefMin * 100),
                    (int) round($coefMax * 100),
                ),
                'metodologia' => 'base_consolidada + fração (min–max) do capital_aliado_mobilizavel. É um cenário de mobilização; a transferência de votos é PARCIAL e nunca a soma direta dos votos dos aliados.',
                'nivel_confianca' => $confiabilidade['nivel'],
            ];
        }

        return ['status' => 'ok', 'dossie' => $dossie];
    }

    /**
     * Série eleitoral completa do deputado no município.
     */
    private function serieEleitoral(string $titulo, int $municipioId)
    {
        return DB::table('votacao as v')
            ->leftJoin('eleitores as e', function ($join) {
                $join->on('e.id_municipio', '=', 'v.id_municipio')
                    ->on('e.ano', '=', 'v.ano');
            })
            ->select([
                'v.ano',
                DB::raw('SUM(v.votos) as votos'),
                DB::raw('MAX(e.total_eleitores) as eleitores'),
            ])
            ->where('v.titulo_eleitoral_candidato', $titulo)
            ->where('v.id_municipio', $municipioId)
            ->whereIn('v.cargo', self::CARGOS_DEPUTADO)
            ->groupBy('v.ano')
            ->orderBy('v.ano', 'ASC')
            ->get()
            ->map(fn ($r) => [
                'ano' => (int) $r->ano,
                'votos' => (int) $r->votos,
                'eleitores' => (int) ($r->eleitores ?? 0),
                'percentual' => $r->eleitores > 0
                    ? round($r->votos / $r->eleitores * 100, 2)
                    : null,
            ])
            ->values();
    }

    /**
     * Anos com eleição no município (para os cargos do deputado) em que ele
     * NÃO concorreu — não devem ser lidos como queda de votos.
     */
    private function eleicoesSemCandidatura(int $municipioId, $anosComCandidatura)
    {
        $anosEleicao = DB::table('votacao')
            ->where('id_municipio', $municipioId)
            ->whereIn('cargo', self::CARGOS_DEPUTADO)
            ->distinct()
            ->pluck('ano')
            ->map(fn ($a) => (int) $a);

        return $anosEleicao->diff($anosComCandidatura)->sort()->values();
    }

    /**
     * @return array{0:string,1:float|null} [rótulo, crescimento %]
     */
    private function potencialEleitoral($serie): array
    {
        if ($serie->count() >= 2) {
            $primeiro = $serie->first();
            $ultimo = $serie->last();

            $crescimento = $primeiro['votos'] > 0
                ? round((($ultimo['votos'] - $primeiro['votos']) / $primeiro['votos']) * 100, 2)
                : null;

            if ($crescimento > 15) {
                $label = 'Alto';
            } elseif ($crescimento > 0) {
                $label = 'Médio';
            } else {
                $label = 'Baixo';
            }

            return [$label, $crescimento];
        }

        if ($serie->count() === 1) {
            return ['Indefinido', null];
        }

        return ['Sem histórico', null];
    }

    /**
     * Lista de lideranças do município com situação eleitoral (reusa a lógica
     * de EstrategiaMunicipioController::estrutura).
     */
    private function estruturaLiderancas(int $deputadoId, int $municipioId)
    {
        $liderancas = Lideranca::where('deputado_id', $deputadoId)
            ->with(['funcao:id,nome', 'classificacao:id,slug'])
            ->where('id_municipio', $municipioId)
            ->select(['id', 'nome', 'funcao_id', 'classificacao_id', 'alinhamento'])
            ->orderBy('id') // ordem estável (determinismo do hash)
            ->get();

        if ($liderancas->isEmpty()) {
            return collect();
        }

        $dadosPoliticos = DB::table('liderancas_politicas as lp')
            ->join('votacao as v', function ($join) {
                $join->on('v.sequencial_candidato', '=', 'lp.sequencial_candidato')
                    ->on('v.ano', '=', 'lp.ano');
            })
            ->join('cargos_lideranca as cl', function ($join) {
                $join->on('cl.id', '=', DB::raw(
                    '(SELECT funcao_id FROM liderancas WHERE id = lp.lideranca_id LIMIT 1)'
                ));
            })
            ->whereIn('lp.lideranca_id', $liderancas->pluck('id'))
            ->select([
                'lp.lideranca_id',
                'lp.resultado',
                'cl.slug as cargo_slug',
                'v.votos',
                'v.sigla_partido',
            ])
            ->get()
            ->keyBy('lideranca_id');

        return $liderancas->map(function ($l) use ($dadosPoliticos) {
            $politico = $dadosPoliticos->get($l->id);

            return [
                'id' => $l->id,
                'nome' => $l->nome,
                'cargo' => $l->funcao->nome ?? 'Sem cargo',
                'alinhamento' => $l->alinhamento,
                'is_politico' => $politico !== null,
                'eleito' => $politico?->resultado === 'eleito',
                'votos' => $politico ? (int) $politico->votos : null,
                'partido' => $politico?->sigla_partido ?? null,
                'cargo_slug' => $politico?->cargo_slug ?? null,
            ];
        })->values();
    }

    /**
     * Detalhe das lideranças para o dossiê, com pseudonimização opcional (LGPD).
     */
    private function liderancasDetalhe($lista): array
    {
        $pseudonimizar = (bool) config('services.openai.pseudonimizar', false);

        return $lista
            // Ordena por votos desc com desempate estável por id (determinismo).
            ->sort(fn ($a, $b) => [$b['votos'] ?? 0, $a['id']] <=> [$a['votos'] ?? 0, $b['id']])
            ->map(function ($l) use ($pseudonimizar) {
                return [
                    'cargo' => $l['cargo'],
                    'nome' => $this->nomeParaDossie($l, $pseudonimizar),
                    'alinhamento' => $l['alinhamento'],
                    'eleito' => $l['eleito'],
                    'votos' => $l['votos'],
                    'partido' => $l['partido'],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Decomposição do capital aliado mobilizável: contribuição individual de
     * cada liderança aliada eleita e política (mesmo filtro do capitalAliado)
     * para a faixa do potencial. Permite que a IA componha cenários somando ou
     * removendo componentes já calculados, sem fazer aritmética própria.
     *
     * Ordenação determinística (votos desc, desempate por id asc): o hash de
     * cache preserva a ordem de listas, então a ordem precisa ser estável.
     */
    private function composicaoPotencial($lista, float $coefMin, float $coefMax): array
    {
        $pseudonimizar = (bool) config('services.openai.pseudonimizar', false);

        return $lista
            ->filter(fn ($l) => $l['is_politico'] && $l['alinhamento'] === 'aliado' && $l['eleito'])
            ->sort(fn ($a, $b) => [$b['votos'] ?? 0, $a['id']] <=> [$a['votos'] ?? 0, $b['id']])
            ->map(function ($l) use ($pseudonimizar, $coefMin, $coefMax) {
                $votos = (int) ($l['votos'] ?? 0);

                return [
                    'nome' => $this->nomeParaDossie($l, $pseudonimizar),
                    'cargo' => $l['cargo'],
                    'votos' => $votos,
                    'contribuicao_min' => (int) round($coefMin * $votos),
                    'contribuicao_max' => (int) round($coefMax * $votos),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Nome exibido no dossiê, com pseudonimização opcional (LGPD) — mesma
     * regra para liderancas_detalhe e potencial_votos.composicao.
     */
    private function nomeParaDossie(array $l, bool $pseudonimizar): string
    {
        if (! $pseudonimizar) {
            return $l['nome'];
        }

        $rotuloAlinhamento = $l['alinhamento'] === 'oposicao' ? 'de oposição' : 'aliado';
        $cargo = $l['cargo'] !== 'Sem cargo' ? $l['cargo'] : 'Liderança';

        return trim("{$cargo} {$rotuloAlinhamento}");
    }

    /**
     * Agregados de ações por acao.ano (não created_at).
     */
    private function acoes(int $deputadoId, int $municipioId): array
    {
        $statusDirecionados = DB::table('status_acao')
            ->whereIn('slug', ['aprovada', 'em_execucao', 'concluida'])
            ->pluck('id');
        $statusConcluida = DB::table('status_acao')->where('slug', 'concluida')->value('id');
        $statusNaoConcluidos = DB::table('status_acao')
            ->whereIn('slug', ['solicitado', 'em_articulacao', 'aprovada', 'em_execucao'])
            ->pluck('id');

        $investimento = (float) (Acao::where('deputado_id', $deputadoId)
            ->where('id_municipio', $municipioId)
            ->whereIn('status_id', $statusDirecionados)
            ->sum('valor') ?? 0);

        $concluidas = Acao::where('deputado_id', $deputadoId)
            ->where('id_municipio', $municipioId)
            ->where('status_id', $statusConcluida)
            ->count();

        $naoConcluidas = Acao::where('deputado_id', $deputadoId)
            ->where('id_municipio', $municipioId)
            ->whereIn('status_id', $statusNaoConcluidos)
            ->count();

        $acoes = Acao::where('deputado_id', $deputadoId)
            ->where('id_municipio', $municipioId)
            ->with([
                'categoriaInvestimento:id,nome',
                'orgao:id,sigla',
                'tipoAcao:id,nome',
                'status:id,nome',
            ])
            ->select(['id', 'titulo', 'ano', 'valor', 'categoria_investimento_id', 'orgao_governo_id', 'tipo_acao_id', 'status_id'])
            // Desempate por id fixa QUAIS 15 ações entram no detalhe e a ordem.
            ->orderByDesc('ano')
            ->orderByDesc('id')
            ->get();

        $porCategoria = $acoes
            ->groupBy(fn ($a) => $a->categoriaInvestimento?->nome ?? 'Sem categoria')
            ->map(fn ($g, $cat) => [
                'categoria' => $cat,
                'total' => $g->count(),
                'valor' => (float) $g->sum('valor'),
            ])
            ->values()
            ->all();

        // Limita o detalhe para conter custo/token (as 15 ações mais recentes).
        $detalhe = $acoes->take(15)->map(fn ($a) => [
            'titulo' => $a->titulo,
            'ano' => (int) $a->ano,
            'categoria' => $a->categoriaInvestimento?->nome ?? 'Sem categoria',
            'orgao' => $a->orgao?->sigla ?? 'N/A',
            'tipo' => $a->tipoAcao?->nome ?? 'N/A',
            'valor' => (float) $a->valor,
            'status' => $a->status?->nome ?? 'N/A',
        ])->values()->all();

        return [
            'total' => $acoes->count(),
            'concluidas' => $concluidas,
            'nao_concluidas' => $naoConcluidas,
            'investimento_direcionado' => $investimento,
            'por_categoria' => $porCategoria,
            'detalhe' => $detalhe,
            'tem_valor_zero' => $acoes->contains(fn ($a) => (float) $a->valor === 0.0),
        ];
    }

    /**
     * Nível de confiabilidade (alta/media/baixa) por completude do dossiê.
     *
     * Heurística de pontos (máx. 8): >=6 alta, 3–5 media, <3 baixa.
     */
    private function confiabilidade(
        int $numEleicoes,
        int $totalLid,
        bool $temPolitica,
        int $numAcoes,
        bool $temVotos,
        int $oposicao,
        bool $detalheValoresZerados,
        $eleicoesSemCandidatura,
    ): array {
        $pontos = 0;
        $pontos += $numEleicoes >= 2 ? 2 : ($numEleicoes === 1 ? 1 : 0);
        $pontos += $totalLid >= 3 ? 2 : ($totalLid >= 1 ? 1 : 0);
        $pontos += $temPolitica ? 1 : 0;
        $pontos += $numAcoes >= 3 ? 2 : ($numAcoes >= 1 ? 1 : 0);
        $pontos += $temVotos ? 1 : 0;

        $nivel = $pontos >= 6 ? 'alta' : ($pontos >= 3 ? 'media' : 'baixa');

        $lacunas = [];
        if ($numAcoes < 3) {
            $lacunas[] = 'menos de 3 ações registradas';
        }
        if ($detalheValoresZerados) {
            $lacunas[] = 'há ação com valor R$ 0';
        }
        if ($oposicao === 0) {
            $lacunas[] = 'nenhuma liderança de oposição mapeada';
        }
        if ($eleicoesSemCandidatura->isNotEmpty()) {
            $lacunas[] = 'deputado não concorreu em '.$eleicoesSemCandidatura->implode(', ');
        }
        if ($totalLid < 3) {
            $lacunas[] = 'poucas lideranças cadastradas';
        }

        return [
            'nivel' => $nivel,
            'fatores' => [
                'tem_serie_eleitoral' => $numEleicoes > 0,
                'num_eleicoes_com_candidatura' => $numEleicoes,
                'tem_liderancas' => $totalLid > 0,
                'num_liderancas' => $totalLid,
                'tem_lideranca_politica' => $temPolitica,
                'tem_acoes' => $numAcoes > 0,
                'num_acoes' => $numAcoes,
                'tem_votos' => $temVotos,
                'observacao_usuario_presente' => false,
            ],
            'lacunas' => $lacunas,
        ];
    }
}
