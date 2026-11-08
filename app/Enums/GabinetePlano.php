<?php

namespace App\Enums;

/**
 * Plano de assinatura do gabinete.
 *
 * - trial: 30 dias, aprovação humana do super_admin antes de liberar.
 * - pro: self-service, liberado por webhook de pagamento (Asaas).
 * - cortesia: fluxo manual, IMUNE a billing e a bloqueios de plano.
 */
enum GabinetePlano: string
{
    case Trial = 'trial';
    case Pro = 'pro';
    case Cortesia = 'cortesia';

    public function imuneBilling(): bool
    {
        return $this === self::Cortesia;
    }
}
