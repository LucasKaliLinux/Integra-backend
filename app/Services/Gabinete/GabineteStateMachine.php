<?php

namespace App\Services\Gabinete;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Enums\RevisaoInterna;
use App\Models\Gabinete;
use App\Services\Asaas\AsaasNaoConfiguradoException;
use App\Services\Asaas\AsaasService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Máquina de estados do Gabinete. TODA mudança de `status` deve passar por aqui
 * para que as transições permitidas fiquem em um único lugar (nunca espalhadas
 * em controllers) e as inválidas sejam rejeitadas.
 *
 * A suspensão (administrativa/billing/fraude) NÃO é mais um estado de `status`
 * — é um overlay ortogonal (`suspensao`), aplicado/removido por
 * {@see self::suspender()}/{@see self::reativar()}. O `status` nunca é mutado
 * por uma suspensão, então não há "estado anterior" a restaurar.
 */
class GabineteStateMachine
{
    public function __construct(private readonly AsaasService $asaas) {}

    /**
     * Transições permitidas: de => [destinos...].
     *
     * @var array<string, list<GabineteStatus>>
     */
    private const TRANSICOES = [
        'email_verificado' => [
            GabineteStatus::PendenteAprovacaoTrial, // escolheu trial
            GabineteStatus::AssinaturaPendente,     // escolheu pro
            GabineteStatus::Ativo,                   // fluxo manual (cortesia)
        ],
        'pendente_aprovacao_trial' => [
            GabineteStatus::ReprovadoTrial,
            GabineteStatus::Trial,
        ],
        'reprovado_trial' => [
            GabineteStatus::AssinaturaPendente, // pode migrar para PRO depois
        ],
        'trial' => [
            GabineteStatus::TrialExpirado,
            GabineteStatus::AssinaturaPendente, // upgrade para PRO (fluxo antigo)
            GabineteStatus::Ativo,              // upgrade PRO pago SEM perder o trial
        ],
        'trial_expirado' => [
            GabineteStatus::AssinaturaPendente,
            GabineteStatus::Ativo,              // pagamento tardio (subscription pendente)
        ],
        'assinatura_pendente' => [
            GabineteStatus::Ativo,             // webhook confirmou pagamento
            GabineteStatus::EmailVerificado,   // "voltar"/trocar de plano (não pago)
            GabineteStatus::Cancelado,
        ],
        'ativo' => [
            GabineteStatus::Inadimplente,
            GabineteStatus::Cancelado,
        ],
        'inadimplente' => [
            GabineteStatus::Ativo,
        ],
        'cancelado' => [],
    ];

    public function podeTransicionar(GabineteStatus $de, GabineteStatus $para): bool
    {
        $permitidos = self::TRANSICOES[$de->value] ?? [];

        return in_array($para, $permitidos, true);
    }

    /**
     * Aplica uma transição validada e persiste. Aceita atributos extras
     * (ex.: trial_ends_at, aprovado_por) para gravar na mesma operação.
     *
     * @param  array<string, mixed>  $extra
     *
     * @throws TransicaoInvalidaException
     */
    public function transicionar(Gabinete $gabinete, GabineteStatus $para, array $extra = []): Gabinete
    {
        $de = $gabinete->status;

        if (! $de instanceof GabineteStatus) {
            throw new TransicaoInvalidaException('Gabinete sem status válido.');
        }

        if ($de === $para) {
            return $gabinete;
        }

        if (! $this->podeTransicionar($de, $para)) {
            throw new TransicaoInvalidaException(
                "Transição inválida: {$de->value} → {$para->value}."
            );
        }

        return DB::transaction(function () use ($gabinete, $de, $para, $extra) {
            // COMPARE-AND-SET atômico: só grava se o status no banco AINDA for o
            // que lemos ($de). Se dois escritores correrem (ex.: webhook confirma
            // pagamento vs. "voltar para trial"), o segundo afeta 0 linhas e
            // falha em vez de sobrescrever cegamente — pagamento nunca é perdido.
            $updates = ['status' => $para->value, 'updated_at' => now()];

            foreach ($extra as $campo => $valor) {
                $updates[$campo] = $valor instanceof \BackedEnum ? $valor->value : $valor;
            }

            $afetadas = Gabinete::whereKey($gabinete->getKey())
                ->where('status', $de->value)
                ->update($updates);

            if ($afetadas !== 1) {
                throw new ConflitoDeEstadoException(
                    "Conflito de concorrência: o status do gabinete #{$gabinete->getKey()} ".
                    "mudou durante a transição {$de->value} → {$para->value}."
                );
            }

            // Sincroniza o modelo em memória com os valores tipados (casts).
            $gabinete->status = $para;
            foreach ($extra as $campo => $valor) {
                $gabinete->{$campo} = $valor;
            }
            $gabinete->updated_at = $updates['updated_at'];
            $gabinete->syncOriginal();

            return $gabinete;
        });
    }

    /**
     * VESTIGIAL: o estado `pendente_verificacao_email` foi removido do enum
     * (Fase C da refatoração da máquina de estados) — nenhum Gabinete real é
     * mais criado nesse estado, já que a materialização é sempre POSTERIOR à
     * verificação do e-mail (ver {@see \App\Services\Gabinete\ContaFactory}).
     * Mantido como no-op só para não quebrar o call site legado em
     * EmailVerificationController (usuário com deputado_id já vinculado
     * manualmente pelo super_admin, cujo gabinete já nasce `ativo`).
     */
    public function marcarEmailVerificado(Gabinete $gabinete): Gabinete
    {
        return $gabinete;
    }

    /**
     * Usuário escolheu um plano no onboarding (grava a intenção).
     */
    public function escolherPlano(Gabinete $gabinete, GabinetePlano $plano): Gabinete
    {
        return match ($plano) {
            GabinetePlano::Trial => $this->iniciarPedidoTrial($gabinete),
            GabinetePlano::Pro => $this->transicionar(
                $gabinete,
                GabineteStatus::AssinaturaPendente,
                [
                    // NÃO flipa plano=Pro nem revisao_interna aqui: `plano=pro` só
                    // existe APÓS pagamento confirmado (invariante "plano=pro ⟺
                    // pagou"). Ambos são consolidados em ativarPorPagamento().
                    // Marca a entrada em assinatura_pendente (base p/ limpeza futura).
                    'assinatura_pendente_em' => now(),
                ]
            ),
            GabinetePlano::Cortesia => $this->transicionar(
                $gabinete,
                GabineteStatus::Ativo,
                ['plano' => GabinetePlano::Cortesia]
            ),
        };
    }

    /**
     * Pedido de trial (email_verificado → pendente_aprovacao_trial). TRAVA
     * one-shot: um gabinete que já consumiu o trial NÃO pode pedir outro — fecha
     * o loop trial_expirado → pro → voltar → email_verificado → trial.
     *
     * @throws TrialJaUtilizadoException
     */
    private function iniciarPedidoTrial(Gabinete $gabinete): Gabinete
    {
        if ($gabinete->trial_concedido_em !== null) {
            throw new TrialJaUtilizadoException('Você já utilizou o período de demonstração.');
        }

        return $this->transicionar(
            $gabinete,
            GabineteStatus::PendenteAprovacaoTrial,
            ['plano' => GabinetePlano::Trial]
        );
    }

    /**
     * Super admin aprovou o trial: libera com prazo de 30 dias e MARCA o consumo
     * (trial_concedido_em) para sempre. Defesa em profundidade: mesmo que um
     * registro antigo em pendente_aprovacao_trial exista, o trial não é
     * reconcedido se já foi consumido.
     *
     * @throws TrialJaUtilizadoException
     */
    public function aprovarTrial(Gabinete $gabinete, int $aprovadoPorId, int $diasTrial = 30): Gabinete
    {
        if ($gabinete->trial_concedido_em !== null) {
            throw new TrialJaUtilizadoException('Este gabinete já utilizou o período de demonstração; não é possível reconceder.');
        }

        return $this->transicionar($gabinete, GabineteStatus::Trial, [
            'trial_ends_at' => now()->addDays($diasTrial),
            'trial_concedido_em' => now(),
            'aprovado_por' => $aprovadoPorId,
            'aprovado_em' => now(),
        ]);
    }

    public function reprovarTrial(Gabinete $gabinete, int $reprovadoPorId): Gabinete
    {
        return $this->transicionar($gabinete, GabineteStatus::ReprovadoTrial, [
            'aprovado_por' => $reprovadoPorId,
            'aprovado_em' => now(),
        ]);
    }

    /**
     * Webhook de pagamento confirmado: ativa o gabinete PRO a partir de
     * {assinatura_pendente, trial, trial_expirado}. O compare-and-set garante
     * atomicidade (um pagamento tardio não ressuscita assinatura já abandonada).
     *
     * A ATIVAÇÃO é o ÚNICO ponto que consolida o PRO (plano=Pro e
     * revisao_interna=Pendente), tanto no onboarding-PRO quanto no trial-upgrade.
     * escolherPlano(Pro) NÃO flipa mais o plano, então `plano=pro` só passa a
     * existir depois do pagamento confirmado — invariante "plano=pro ⟺ pagou".
     */
    public function ativarPorPagamento(Gabinete $gabinete): Gabinete
    {
        return $this->transicionar($gabinete, GabineteStatus::Ativo, [
            'plano' => GabinetePlano::Pro,
            'revisao_interna' => RevisaoInterna::Pendente,
            'assinatura_pendente_em' => null,
        ]);
    }

    /**
     * "Voltar / trocar de plano": assinatura_pendente → email_verificado.
     * Limpa os vestígios da assinatura. NÃO há `plano` a desfazer: como escolher
     * PRO não flipa mais o plano, o gabinete em assinatura_pendente manteve o
     * plano que tinha antes (tipicamente Trial default) e a revisão continua
     * NaoAplicavel. A decisão de PODER voltar (pagamento não confirmado) é do
     * caller, que reconsulta o gateway antes; aqui é só a transição atômica.
     */
    public function voltarParaEscolhaDePlano(Gabinete $gabinete): Gabinete
    {
        return $this->transicionar($gabinete, GabineteStatus::EmailVerificado, [
            'revisao_interna' => RevisaoInterna::NaoAplicavel,
            'gateway_customer_id' => null,
            'gateway_subscription_id' => null,
            'assinatura_pendente_em' => null,
        ]);
    }

    /**
     * PREDICADO ÚNICO de acesso operacional. Todo lugar que decide se um
     * gabinete pode usar o produto deve chamar este método — nunca
     * reimplementar a lógica inline (middlewares, gates, etc.).
     *
     * Bloqueia se: há suspensão ativa (qualquer tipo) OU o status é Cancelado
     * OU o trial expirou em tempo real OU o status não é operacional
     * (Ativo/Trial). Fail-closed: status nulo/desconhecido não passa no
     * in_array e portanto nega.
     */
    public function acessoLiberado(Gabinete $gabinete): bool
    {
        return $gabinete->suspensao === null
            && $gabinete->status !== GabineteStatus::Cancelado
            && ! $gabinete->trialExpirado()
            && in_array($gabinete->status, [GabineteStatus::Ativo, GabineteStatus::Trial], true);
    }

    /**
     * Suspende o gabinete: overlay ortogonal ao `status` (nunca muta o
     * status). ATÔMICA — numa única transação:
     *   1. seta `suspensao = $tipo`;
     *   2. espelha `deputados.ativo = false` (Fase G: único ponto de escrita
     *      de `deputados.ativo` a partir desta refatoração);
     *   3. revoga TODOS os tokens Sanctum dos usuários do gabinete;
     *   4. se `$tipo === 'fraude'`, cancela a assinatura no Asaas (best-effort:
     *      falha no gateway não desfaz a suspensão local — reconciliável,
     *      mesmo comportamento que já existia em GabineteController::revisao).
     *
     * Idempotente: se já há uma suspensão em vigor (de qualquer tipo), é
     * NO-OP — a suspensão já ativa vence; para trocar de tipo, reative
     * explicitamente e suspenda de novo.
     *
     * @param  'admin'|'billing'|'fraude'  $tipo
     *
     * @throws \InvalidArgumentException tipo desconhecido
     */
    public function suspender(Gabinete $gabinete, string $tipo): Gabinete
    {
        if (! in_array($tipo, ['admin', 'billing', 'fraude'], true)) {
            throw new \InvalidArgumentException("Tipo de suspensão inválido: {$tipo}.");
        }

        if ($gabinete->suspensao !== null) {
            return $gabinete;
        }

        return DB::transaction(function () use ($gabinete, $tipo) {
            $gabinete->suspensao = $tipo;
            $gabinete->save();

            $gabinete->deputado()->update(['ativo' => false]);

            foreach ($gabinete->usuarios as $usuario) {
                $usuario->tokens()->delete();
            }

            if ($tipo === 'fraude') {
                $this->cancelarAssinaturaSeguro($gabinete);
            }

            return $gabinete;
        });
    }

    /**
     * Reativa: limpa `suspensao` e restaura `deputados.ativo = true` na mesma
     * transação. O `status` NUNCA foi mutado por `suspender()`, então não há
     * nada a "restaurar" nele. Idempotente: sem suspensão ativa, é NO-OP.
     */
    public function reativar(Gabinete $gabinete): Gabinete
    {
        if ($gabinete->suspensao === null) {
            return $gabinete;
        }

        return DB::transaction(function () use ($gabinete) {
            $gabinete->suspensao = null;
            $gabinete->save();

            $gabinete->deputado()->update(['ativo' => true]);

            return $gabinete;
        });
    }

    /**
     * Cancelamento best-effort da assinatura no Asaas ao suspender por fraude.
     * Não bloqueia a suspensão local se o cancelamento remoto falhar; a
     * reconciliação/retentativa trata depois (mesma lógica que já existia em
     * GabineteController::cancelarAssinaturaSeguro).
     */
    private function cancelarAssinaturaSeguro(Gabinete $gabinete): void
    {
        if (! $gabinete->gateway_subscription_id) {
            return;
        }

        try {
            $this->asaas->cancelarAssinatura($gabinete->gateway_subscription_id);
        } catch (AsaasNaoConfiguradoException $e) {
            Log::warning('Asaas não configurado ao cancelar assinatura por fraude.', [
                'gabinete_id' => $gabinete->id,
            ]);
        } catch (\Throwable $e) {
            Log::error('Falha ao cancelar assinatura no Asaas.', [
                'gabinete_id' => $gabinete->id,
                'erro' => $e->getMessage(),
            ]);
        }
    }
}
