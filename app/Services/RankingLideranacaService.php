<?php

namespace App\Services;

use App\Models\Deputado;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class RankingLideranacaService
{
    /**
     * Calcula scores de cada liderança do deputado baseado em:
     * - 40% Recência (dias desde última reunião, decay linear 0-60 dias)
     * - 25% Frequência (reuniões em 60 dias, cap em 5)
     * - 10% Taxa de sucesso (reuniões com resultado='sucesso' / total)
     * - 25% Ações (ponderadas por status nos últimos 180 dias, cap em 5)
     *
     * Inclui também nivel_atividade (0–3) derivado de recência e frequência.
     *
     * @return Collection [lideranca_id, pontuacao, pontos_recencia, pontos_frequencia, pontos_sucesso, pontos_acoes, nivel_atividade]
     */
    public function calcularScores(Deputado $deputado): Collection
    {
        $cacheKey = "lideranca_scores_{$deputado->id}";

        return Cache::remember($cacheKey, 3600, function () use ($deputado) {
            $liderancas = $deputado->liderancas()->pluck('id')->toArray();

            if (empty($liderancas)) {
                return collect();
            }

            return collect($liderancas)->map(function ($liderancaId) use ($deputado) {
                $subnotaRecencia = $this->subnotaRecencia($deputado->id, $liderancaId);
                $subnotaFrequencia = $this->subnotaFrequencia($deputado->id, $liderancaId);
                $subnotaTaxaSucesso = $this->subnotaTaxaSucesso($deputado->id, $liderancaId);
                $subnotaAcoes = $this->subnotaAcoes($deputado->id, $liderancaId);

                $pontuacao = (
                    $subnotaRecencia * 0.40 +
                    $subnotaFrequencia * 0.25 +
                    $subnotaTaxaSucesso * 0.10 +
                    $subnotaAcoes * 0.25
                );

                $nivelAtividade = $this->calcularNivelAtividade(
                    $subnotaRecencia,
                    $subnotaFrequencia
                );

                return [
                    'lideranca_id' => $liderancaId,
                    'pontuacao' => round($pontuacao, 2),
                    'pontos_recencia' => round($subnotaRecencia, 2),
                    'pontos_frequencia' => round($subnotaFrequencia, 2),
                    'pontos_sucesso' => round($subnotaTaxaSucesso, 2),
                    'pontos_acoes' => round($subnotaAcoes, 2),
                    'nivel_atividade' => $nivelAtividade,
                ];
            })->sortByDesc('pontuacao');
        });
    }

    /**
     * Define o conjunto de "destaques" (foguinho) do gabinete.
     *
     * Lê das COLUNAS PERSISTIDAS da tabela `liderancas` (atualizadas pelo command
     * diário), NÃO do cache on-demand de `calcularScores`. Isso é deliberado: o
     * conjunto de destaque e a ordenação da listagem precisam vir da MESMA fonte,
     * senão badge e ordem divergem.
     *
     * - Gate A (significado): pontuacao >= 7 E nivel_atividade >= 1.
     * - Gate B (escassez): entre os aprovados, ordena por pontuacao desc e
     *   seleciona no máximo cap = min(8, max(1, floor(total * 0.15))), onde
     *   total = total de lideranças do gabinete.
     *
     * @return array<int,int> Map [lideranca_id => nivel_atividade (1|2|3)]
     */
    public function destaquesDoGabinete(Deputado $deputado): array
    {
        $total = $deputado->liderancas()->count();

        if ($total === 0) {
            return [];
        }

        $cap = (int) min(8, max(1, (int) floor($total * 0.15)));

        return $deputado->liderancas()
            ->where('pontuacao', '>=', 7)
            ->where('nivel_atividade', '>=', 1)
            ->orderByDesc('pontuacao')
            ->limit($cap)
            ->pluck('nivel_atividade', 'id')
            ->map(fn ($nivel) => (int) $nivel)
            ->all();
    }

    /**
     * Subnota de Recência: 40% da nota total.
     * Decay linear 0–60 dias:
     * - 0 dias (hoje) = 10 pontos
     * - 60 dias atrás = 0 pontos
     * - Sem contato = 0 pontos
     *
     * "Contato" = o MAIOR entre a última reunião (reuniao_liderancas) e a última
     * foto da seção "Trabalho" em que a liderança aparece como participante
     * VINCULADO (acao_foto_participantes.lideranca_id). Estende a FONTE da mesma
     * subnota — não é dimensão nova e não entra na frequência (evita dupla
     * contagem/gaming). Participante de nome livre (lideranca_id null) é
     * invisível aqui, pois filtramos pelo FK. O decay 0–60 é idêntico ao anterior.
     */
    private function subnotaRecencia(int $deputadoId, int $liderancaId): float
    {
        $ultimaReuniaoData = DB::table('reuniao_liderancas')
            ->where('deputado_id', $deputadoId)
            ->where('lideranca_id', $liderancaId)
            ->max('data');

        // Última foto em que a liderança é participante VINCULADO. O join a
        // acao_fotos naturalmente exclui lideranca_id null, e o filtro por
        // f.deputado_id é INVARIANTE DE SEGURANÇA: jamais puxar foto de outro
        // gabinete para a recência desta liderança. p.deputado_id (denormalizado,
        // igual por construção) entra para usar o índice (deputado_id, lideranca_id).
        $ultimaFotoData = DB::table('acao_foto_participantes as p')
            ->join('acao_fotos as f', 'f.id', '=', 'p.acao_foto_id')
            ->where('p.deputado_id', $deputadoId)
            ->where('p.lideranca_id', $liderancaId)
            ->where('f.deputado_id', $deputadoId)
            ->max('f.data');

        // Maior das duas datas (ISO 'Y-m-d' → comparação lexicográfica = cronológica).
        $datas = array_filter([$ultimaReuniaoData, $ultimaFotoData]);

        if (empty($datas)) {
            return 0.0;
        }

        $ultimoContato = max($datas);

        // Carbon 3 retorna diffInDays assinado/float; normaliza para inteiro absoluto.
        $diasDesdeContato = (int) abs(now()->diffInDays($ultimoContato));

        // Decay linear 0-60 dias
        if ($diasDesdeContato >= 60) {
            return 0.0;
        }

        return max(0, 10 * (1 - $diasDesdeContato / 60));
    }

    /**
     * Subnota de Frequência: 25% da nota total.
     * Conta reuniões nos últimos 60 dias, cap em 5 (10 pontos).
     */
    private function subnotaFrequencia(int $deputadoId, int $liderancaId): float
    {
        $totalReunioes = DB::table('reuniao_liderancas')
            ->where('deputado_id', $deputadoId)
            ->where('lideranca_id', $liderancaId)
            ->where('data', '>=', now()->subDays(60)->toDateString())
            ->count();

        // Cap em 5 reuniões = 10 pontos
        return min($totalReunioes * 2, 10);
    }

    /**
     * Subnota de Taxa de Sucesso: 10% da nota total.
     * Proporção de reuniões com resultado='sucesso' / total (10 pontos = 100% sucesso).
     */
    private function subnotaTaxaSucesso(int $deputadoId, int $liderancaId): float
    {
        $totalReunioes = DB::table('reuniao_liderancas')
            ->where('deputado_id', $deputadoId)
            ->where('lideranca_id', $liderancaId)
            ->count();

        if ($totalReunioes === 0) {
            return 0.0;
        }

        $reunioesComSucesso = DB::table('reuniao_liderancas')
            ->where('deputado_id', $deputadoId)
            ->where('lideranca_id', $liderancaId)
            ->where('resultado', 'sucesso')
            ->count();

        $taxaSucesso = $reunioesComSucesso / $totalReunioes;

        return $taxaSucesso * 10;
    }

    /**
     * Subnota de Ações: 25% da nota total.
     * Pondera ações dos últimos 180 dias por status:
     * - solicitado = 0.2
     * - em_articulacao = 0.4
     * - aprovada = 0.6
     * - em_execucao = 0.8
     * - concluida = 1.0
     * Cap em 5 ações efetivas (10 pontos).
     */
    private function subnotaAcoes(int $deputadoId, int $liderancaId): float
    {
        // Status mapping com pesos
        $statusPesos = [
            'solicitado' => 0.2,
            'em_articulacao' => 0.4,
            'aprovada' => 0.6,
            'em_execucao' => 0.8,
            'concluida' => 1.0,
        ];

        $acoes = DB::table('acao_lideranca as al')
            ->join('acoes as a', 'al.acao_id', '=', 'a.id')
            ->join('status_acao as sa', 'a.status_id', '=', 'sa.id')
            ->where('a.deputado_id', $deputadoId)
            ->where('al.lideranca_id', $liderancaId)
            ->where('a.updated_at', '>=', now()->subDays(180)->toDateString())
            ->select('sa.slug')
            ->get();

        $totalPonderado = $acoes->reduce(function ($carry, $acao) use ($statusPesos) {
            $peso = $statusPesos[$acao->slug] ?? 0;

            return $carry + $peso;
        }, 0);

        // Cap em 5 ações efetivas = 10 pontos
        return min($totalPonderado * 2, 10);
    }

    /**
     * Calcula nivel_atividade (0–3) a partir de recência e frequência.
     * - 0: sem reunião últimos 60 dias (recencia ≤ 2)
     * - 1: reunião últimos 30 dias (recencia ≤ 4)
     * - 2: reunião últimos 15 dias E ≥2 reuniões em 60 dias (recencia ≤ 6 E frequencia ≥ 2)
     * - 3: reunião últimos 7 dias E ≥3 reuniões em 60 dias (recencia ≤ 8 E frequencia ≥ 3)
     */
    private function calcularNivelAtividade(float $pontos_recencia, float $pontos_frequencia): int
    {
        // Nível 3: recência ≤ 8 (últimos 7 dias aprox.) E frequência ≥ 3 (≥3 reuniões em 60 dias)
        if ($pontos_recencia >= 8 && $pontos_frequencia >= 6) {
            return 3;
        }

        // Nível 2: recência ≤ 6 (últimos 15 dias aprox.) E frequência ≥ 2 (≥2 reuniões em 60 dias)
        if ($pontos_recencia >= 6 && $pontos_frequencia >= 4) {
            return 2;
        }

        // Nível 1: recência ≤ 4 (últimos 30 dias aprox.)
        if ($pontos_recencia >= 4) {
            return 1;
        }

        // Nível 0: sem reunião ou recência muito baixa (> 60 dias)
        return 0;
    }
}
