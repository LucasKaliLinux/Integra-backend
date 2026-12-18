<?php

namespace App\Observers;

use App\Helpers\CacheHelper;
use App\Models\Compromisso;
use App\Models\ReuniaoLideranca;

class CompromissoObserver
{
    /**
     * Mantém a coluna desnormalizada `busca` atualizada em toda gravação
     * (create/update). O nome do município é embutido; renome de município é
     * raríssimo e coberto pelo backfill `busca:reindex`.
     */
    public function saving(Compromisso $compromisso): void
    {
        $compromisso->busca = $compromisso->montarTextoBusca();
    }

    /**
     * Ao criar um compromisso já 'concluido' (ex.: registro retroativo de uma
     * reunião que já aconteceu), gera as ReuniaoLideranca de imediato.
     */
    public function created(Compromisso $compromisso): void
    {
        $this->sincronizarReunioesPorStatus($compromisso->status, $compromisso);
    }

    /**
     * Ao atualizar um compromisso: se o status muda para 'concluido',
     * cria automaticamente ReuniaoLideranca para cada liderança nos participantes.
     * Se muda para 'cancelado', deleta as reuniões vinculadas.
     */
    public function updated(Compromisso $compromisso): void
    {
        // Detecta mudança de status
        if (! $compromisso->isDirty('status')) {
            return;
        }

        $this->sincronizarReunioesPorStatus($compromisso->status, $compromisso);
    }

    /**
     * Despacha a criação/remoção de ReuniaoLideranca conforme o status.
     * Reaproveitado por created() e updated().
     */
    private function sincronizarReunioesPorStatus(?string $status, Compromisso $compromisso): void
    {
        if ($status === 'concluido') {
            $this->criarReunioesLideranca($compromisso);
        } elseif ($status === 'cancelado') {
            $this->deletarReunioesLideranca($compromisso);
        }
    }

    /**
     * Extrai lideranças dos participantes e cria ReuniaoLideranca para cada uma.
     *
     * Público para permitir o backfill dos compromissos já concluídos
     * (ver tinker: Compromisso::where('status','concluido')->...).
     */
    public function criarReunioesLideranca(Compromisso $compromisso): void
    {
        $participantes = $compromisso->participantes ?? [];
        if (! is_array($participantes)) {
            return;
        }

        $criou = false;

        foreach ($participantes as $p) {
            if ($p['tipo'] === 'lideranca' && ! empty($p['id'])) {
                ReuniaoLideranca::updateOrCreate(
                    [
                        'deputado_id' => $compromisso->deputado_id,
                        'compromisso_id' => $compromisso->id,
                        'lideranca_id' => $p['id'],
                    ],
                    [
                        'data' => $compromisso->data,
                        'tipo' => 'reunião',
                        'resultado' => 'sucesso',
                    ]
                );
                $criou = true;
            }
        }

        // Reunião nova altera recência/frequência/sucesso: invalida o cache de scores.
        if ($criou) {
            CacheHelper::invalidarScoresLideranca($compromisso->deputado_id);
        }
    }

    /**
     * Deleta ReuniaoLideranca vinculadas ao compromisso quando ele é cancelado.
     */
    private function deletarReunioesLideranca(Compromisso $compromisso): void
    {
        $deletadas = ReuniaoLideranca::where('compromisso_id', $compromisso->id)->delete();

        if ($deletadas > 0) {
            CacheHelper::invalidarScoresLideranca($compromisso->deputado_id);
        }
    }
}
