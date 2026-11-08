<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Contrato da resposta de um insight já gerado.
 *
 * Expõe DUAS camadas:
 *  - `insight`  -> saída qualitativa da IA (payload.ia).
 *  - `contexto` -> fatos determinísticos calculados pelo backend (payload.dossie),
 *                  renderizados direto pelo frontend (Situação Atual, números do
 *                  potencial de votos, fatores/lacunas de confiabilidade).
 */
class InsightResource extends JsonResource
{
    /**
     * Sem wrapper `data`: o contrato deste endpoint é um envelope plano com
     * `status` sempre no topo, uniforme com os estados nao_gerado /
     * dados_insuficientes / cooldown / erro retornados pelo controller.
     */
    public static $wrap = null;

    /**
     * Sinaliza que o dossiê mudou desde a geração (o insight continua sendo
     * servido; o frontend só exibe um aviso "regenere"). Setado pelo controller.
     */
    public bool $dadosDesatualizados = false;

    public function toArray(Request $request): array
    {
        $dossie = $this->payload['dossie'] ?? [];
        $ia = $this->payload['ia'] ?? [];

        return [
            'status' => 'gerado',
            'dados_desatualizados' => $this->dadosDesatualizados,
            'gerado_em' => $this->generated_at?->format('d/m/Y H:i'),
            'modelo' => $this->modelo,
            'versao_prompt' => $this->versao_prompt,
            'hash_dossie' => $this->hash_dossie,
            'observacao' => $this->observacao_usuario,
            'insight' => [
                'resumo' => $ia['resumo'] ?? '',
                'parecer' => $ia['parecer'] ?? '',
                'confiabilidade' => $ia['confiabilidade'] ?? null,
                'potencial_votos' => $ia['potencial_votos'] ?? null,
                'pontos_fortes' => $ia['pontos_fortes'] ?? [],
                'pontos_fracos' => $ia['pontos_fracos'] ?? [],
                'oportunidades' => $ia['oportunidades'] ?? [],
                'riscos' => $ia['riscos'] ?? [],
                'recomendacoes' => $ia['recomendacoes'] ?? [],
                'fatores_chave' => $ia['fatores_chave'] ?? [],
                'cenarios' => $ia['cenarios'] ?? null,
            ],
            'contexto' => [
                'situacao_atual' => [
                    'alinhamento_politico' => data_get($dossie, 'estrutura_politica.alinhamento_politico'),
                    'potencial_eleitoral' => data_get($dossie, 'eleitoral.potencial_eleitoral'),
                    'investimento_direcionado' => (float) data_get($dossie, 'acoes.investimento_direcionado', 0),
                    'acoes_total' => (int) data_get($dossie, 'acoes.total', 0),
                    'liderancas' => data_get($dossie, 'estrutura_politica.liderancas'),
                ],
                'confiabilidade' => data_get($dossie, 'confiabilidade'),
                'potencial_votos' => data_get($dossie, 'potencial_votos'),
            ],
        ];
    }
}
