<?php

namespace App\Enums;

/**
 * Estados possíveis de um Gabinete (o tenant/conta do SaaS).
 *
 * As transições permitidas ficam encapsuladas em
 * {@see \App\Services\Gabinete\GabineteStateMachine}. Nunca aceite este valor
 * diretamente do payload de uma rota — o estado é sempre derivado de uma
 * transição validada.
 *
 * A suspensão (administrativa/billing/fraude) NÃO é mais representada aqui —
 * é o overlay ortogonal `Gabinete::$suspensao` (null|admin|billing|fraude),
 * aplicado por {@see \App\Services\Gabinete\GabineteStateMachine::suspender()}
 * sem mutar este `status`. `pendente_verificacao_email` também saiu: o
 * Gabinete só é materializado (via ContaFactory) DEPOIS do e-mail verificado.
 */
enum GabineteStatus: string
{
    // Onboarding
    case EmailVerificado = 'email_verificado';

    // Fluxo trial (aprovação humana do super_admin)
    case PendenteAprovacaoTrial = 'pendente_aprovacao_trial';
    case ReprovadoTrial = 'reprovado_trial';
    case Trial = 'trial';
    case TrialExpirado = 'trial_expirado';

    // Fluxo PRO (self-service via webhook de pagamento)
    case AssinaturaPendente = 'assinatura_pendente';

    // Operacional
    case Ativo = 'ativo';
    case Inadimplente = 'inadimplente';
    case Cancelado = 'cancelado';

    /**
     * Estados nos quais o gabinete tem acesso operacional ao produto,
     * IGNORANDO suspensão (ver {@see \App\Models\Gabinete::acessoLiberado()}
     * para o predicado único completo, que também considera `suspensao` e
     * `trialExpirado()`). O middleware `plano` FALHA FECHADO: qualquer estado
     * fora desta lista (ou nulo/desconhecido) bloqueia.
     */
    public function permiteAcesso(): bool
    {
        return in_array($this, [self::Ativo, self::Trial], true);
    }

    /**
     * Rótulo humano (pt-BR) para exibição — usado pela aba Cobrança.
     */
    public function label(): string
    {
        return match ($this) {
            self::EmailVerificado => 'E-mail verificado',
            self::PendenteAprovacaoTrial => 'Aguardando aprovação da demonstração',
            self::ReprovadoTrial => 'Demonstração não aprovada',
            self::Trial => 'Demonstração ativa',
            self::TrialExpirado => 'Demonstração expirada',
            self::AssinaturaPendente => 'Aguardando pagamento',
            self::Ativo => 'Ativo',
            self::Inadimplente => 'Pagamento em atraso',
            self::Cancelado => 'Cancelado',
        };
    }
}
