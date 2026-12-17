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
     * @return Collection [lideranca_id, pontuacao, pontos_recencia, pontos_frequencia, pontos_sucesso, pontos_acoes]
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

                return [
                    'lideranca_id' => $liderancaId,
                    'pontuacao' => round($pontuacao, 2),
                    'pontos_recencia' => round($subnotaRecencia, 2),
                    'pontos_frequencia' => round($subnotaFrequencia, 2),
                    'pontos_sucesso' => round($subnotaTaxaSucesso, 2),
                    'pontos_acoes' => round($subnotaAcoes, 2),
                ];
            })->sortByDesc('pontuacao');
        });
    }

    /**
     * Subnota de Recência: 40% da nota total.
     * Decay linear 0–60 dias:
     * - 0 dias (hoje) = 10 pontos
     * - 60 dias atrás = 0 pontos
     * - Sem reunião = 0 pontos
     */
    private function subnotaRecencia(int $deputadoId, int $liderancaId): float
    {
        $ultimaReuniaoData = DB::table('reuniao_liderancas')
            ->where('deputado_id', $deputadoId)
            ->where('lideranca_id', $liderancaId)
            ->max('data');

        if (! $ultimaReuniaoData) {
            return 0.0;
        }

        $diasDesdeReuniao = now()->diffInDays($ultimaReuniaoData);

        // Decay linear 0-60 dias
        if ($diasDesdeReuniao >= 60) {
            return 0.0;
        }

        return max(0, 10 * (1 - $diasDesdeReuniao / 60));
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
}
