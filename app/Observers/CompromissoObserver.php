<?php

namespace App\Observers;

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

        $novoStatus = $compromisso->status;

        if ($novoStatus === 'concluido') {
            $this->criarReunioesLideranca($compromisso);
        } elseif ($novoStatus === 'cancelado') {
            $this->deletarReunioesLideranca($compromisso);
        }
    }

    /**
     * Extrai lideranças dos participantes e cria ReuniaoLideranca para cada uma.
     */
    private function criarReunioesLideranca(Compromisso $compromisso): void
    {
        $participantes = $compromisso->participantes ?? [];
        if (! is_array($participantes)) {
            return;
        }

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
            }
        }
    }

    /**
     * Deleta ReuniaoLideranca vinculadas ao compromisso quando ele é cancelado.
     */
    private function deletarReunioesLideranca(Compromisso $compromisso): void
    {
        ReuniaoLideranca::where('compromisso_id', $compromisso->id)->delete();
    }
}
