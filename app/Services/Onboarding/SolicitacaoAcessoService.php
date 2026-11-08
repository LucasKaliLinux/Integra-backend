<?php

namespace App\Services\Onboarding;

use App\Enums\SolicitacaoAcessoStatus;
use App\Models\SolicitacaoAcesso;
use App\Models\User;
use App\Notifications\ConviteAcessoGabinete;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class SolicitacaoAcessoService
{
    /**
     * Aprova a solicitação: vincula o solicitante ao gabinete com o MENOR
     * privilégio por padrão (cabinet). Idempotente para status != pendente.
     *
     * Solicitante SEM conta (fluxo público): a conta é GERADA aqui e um convite
     * para definir a senha é enviado por e-mail. Se já existir usuário com o
     * e-mail, ele SÓ é reaproveitado se estiver "vazia" (sem deputado_id e sem
     * qualquer papel) — caso contrário a aprovação é recusada (ver
     * ContaJaVinculadaException), para não sequestrar/rebaixar uma conta alheia
     * (inclusive super_admin) por meio de uma solicitação pública forjada.
     *
     * @param  'cabinet'|'manager'  $papel
     *
     * @throws ContaJaVinculadaException conta encontrada por e-mail já pertence
     *                                   a outro gabinete ou já possui algum papel
     */
    public function aprovar(SolicitacaoAcesso $solicitacao, User $decisor, string $papel = 'cabinet'): SolicitacaoAcesso
    {
        if ($solicitacao->status !== SolicitacaoAcessoStatus::Pendente) {
            return $solicitacao;
        }

        // Nunca concede acima de manager por esta via.
        if (! in_array($papel, ['cabinet', 'manager'], true)) {
            $papel = 'cabinet';
        }

        $convidado = null;

        $solicitacao = DB::transaction(function () use ($solicitacao, $decisor, $papel, &$convidado) {
            $gabinete = $solicitacao->gabinete;
            $solicitante = $solicitacao->user;

            if (! $solicitante) {
                // Fluxo público: sem user_id → gera (ou reaproveita) a conta.
                $existente = User::where('email', $solicitacao->email)->first();

                if ($existente) {
                    // Conta encontrada por e-mail: só pode ser reaproveitada se
                    // estiver DE FATO vazia (nunca vinculada a um gabinete e sem
                    // qualquer papel). Sem este guard, um atacante poderia usar a
                    // solicitação pública para realocar/rebaixar a conta de outra
                    // pessoa (inclusive super_admin) para o próprio gabinete.
                    if ($existente->deputado_id !== null || $existente->roles()->exists()) {
                        throw new ContaJaVinculadaException(
                            'Este e-mail já pertence a uma conta vinculada a outro gabinete.'
                        );
                    }

                    $solicitante = $existente;
                    $solicitante->deputado_id = $gabinete->deputado_id;
                    $solicitante->ativo = true;
                    $solicitante->save();

                    // assignRole (não syncRoles): a conta já foi confirmada
                    // "vazia" acima, então não há papel anterior a remover.
                    $solicitante->assignRole($papel);
                } else {
                    $solicitante = User::create([
                        'deputado_id' => $gabinete->deputado_id,
                        'name' => $solicitacao->nome ?: $solicitacao->email,
                        'email' => $solicitacao->email,
                        'password' => Hash::make(Str::random(40)), // aleatória; definida via convite
                        'ativo' => true,
                    ]);
                    $solicitante->assignRole($papel);
                    $convidado = $solicitante;
                }

                $solicitacao->user_id = $solicitante->id;
            } else {
                // Fluxo autenticado: o próprio solicitante já é o dono da conta.
                $solicitante->deputado_id = $gabinete->deputado_id;
                $solicitante->ativo = true;
                $solicitante->save();

                // syncRoles garante papel único e evita acúmulo.
                $solicitante->syncRoles([$papel]);
            }

            $solicitacao->status = SolicitacaoAcessoStatus::Aprovada;
            $solicitacao->decidido_por = $decisor->id;
            $solicitacao->decidido_em = now();
            $solicitacao->save();

            return $solicitacao;
        });

        // Convite enviado após o commit da transação (conta recém-criada).
        $convidado?->notify(new ConviteAcessoGabinete);

        return $solicitacao;
    }

    public function recusar(SolicitacaoAcesso $solicitacao, User $decisor): SolicitacaoAcesso
    {
        if ($solicitacao->status !== SolicitacaoAcessoStatus::Pendente) {
            return $solicitacao;
        }

        $solicitacao->status = SolicitacaoAcessoStatus::Recusada;
        $solicitacao->decidido_por = $decisor->id;
        $solicitacao->decidido_em = now();
        $solicitacao->save();

        return $solicitacao;
    }
}
