<?php

namespace App\Http\Resources;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Enums\RevisaoInterna;
use App\Models\Gabinete;
use App\Services\Gabinete\PlanoCatalogo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Contrato do gabinete exposto ao frontend (via /me e onboarding).
 *
 * `status` é SINTETIZADO, não é mais um espelho direto da coluna física — o
 * schema encolheu (Fase C da refatoração da máquina de estados) mas o
 * contrato consumido por `Frontend/src/lib/onboarding.ts` continua o mesmo:
 * `trial_expirado`, `suspenso`, `suspenso_admin` e `suspenso_revisao`
 * seguem existindo na saída, agora derivados de `trialExpirado()` e
 * `suspensao` em vez de valores persistidos.
 */
class GabineteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->statusExposto(),
            'plano' => $this->plano instanceof GabinetePlano ? $this->plano->value : null,
            'trial_ends_at' => $this->trial_ends_at?->format('d/m/Y H:i'),
            // Dias inteiros restantes do trial (arredonda p/ cima, min 0); null
            // fora do trial. Frontend usa direto — sem parsear a string acima.
            'trial_dias_restantes' => $this->resource->trialDiasRestantes(),
            // Trial é one-shot por gabinete: true = ainda pode pedir demonstração;
            // false = já usou (frontend esconde/desabilita o card Trial).
            'trial_disponivel' => $this->resource->trialDisponivel(),
            'revisao_interna' => $this->revisao_interna instanceof RevisaoInterna
                ? $this->revisao_interna->value
                : null,
            // Capabilities resolvidas do plano (respeitando status e suspensão).
            // O frontend troca `temRecursoPro` por `recursos.includes('insight')`.
            'recursos' => PlanoCatalogo::recursos($this->resource),
            // Só aparece quando o deputado é eager-loaded (ex.: filas do super_admin).
            'deputado' => $this->whenLoaded('deputado', fn () => [
                'id' => $this->deputado->id,
                'nome' => $this->deputado->nome,
                'partido' => $this->deputado->partido,
                'cargo' => $this->deputado->cargo,
            ]),
        ];
    }

    /**
     * Sintetiza o `status` exposto ao frontend a partir do estado REAL do
     * gabinete (coluna `status` + overlay `suspensao` + `trialExpirado()`),
     * SEM reimplementar cálculo algum — delega a trialExpirado() (mesmo
     * método usado por EnsurePlanoAtivo) e apenas traduz `suspensao` para as
     * strings que o contrato antigo já usava.
     *
     * Precedência: suspensão vence (era terminal antes da Fase A/C também);
     * depois trial expirado em tempo real; por fim, o status bruto.
     *
     * `suspensao === 'billing'` expõe `'suspenso'` genérico — não havia uso
     * real desse caminho (billing puro, distinto de admin/revisão) antes da
     * refatoração; decisão documentada no relatório da tarefa.
     */
    private function statusExposto(): ?string
    {
        $gabinete = $this->resource;

        if (! $gabinete instanceof Gabinete) {
            return null;
        }

        if ($gabinete->suspensao === 'admin') {
            return 'suspenso_admin';
        }

        if ($gabinete->suspensao === 'fraude') {
            return 'suspenso_revisao';
        }

        if ($gabinete->suspensao === 'billing') {
            return 'suspenso';
        }

        if ($gabinete->trialExpirado()) {
            return GabineteStatus::TrialExpirado->value;
        }

        return $gabinete->status instanceof GabineteStatus ? $gabinete->status->value : null;
    }
}
