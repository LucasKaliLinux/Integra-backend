<?php

namespace App\Services\Gabinete;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Models\Gabinete;

/**
 * Resolve as capabilities de um plano a partir do catálogo (config/planos.php).
 *
 * Ponto ÚNICO que traduz "plano + status + suspensão → recursos liberados". O
 * Gate `recurso-pro`, o GabineteResource (`recursos`) e a aba Cobrança
 * consomem daqui — nunca reimplementam a regra `plano ∈ {pro, cortesia}` na
 * mão.
 */
class PlanoCatalogo
{
    /**
     * Features CATALOGADAS do plano, IGNORANDO o status (o que o plano oferece
     * em tese). Use {@see self::recursos()} para a resolução que respeita status.
     *
     * @return list<string>
     */
    public static function features(?GabinetePlano $plano): array
    {
        if (! $plano instanceof GabinetePlano) {
            return [];
        }

        return array_values(config("planos.{$plano->value}.features", []));
    }

    /**
     * Capabilities REALMENTE liberadas ao gabinete agora = features do plano,
     * mas só quando o status concede acesso operacional E não há suspensão
     * ativa. As features PRO só ficam ativas com o gabinete `ativo` (PRO pago
     * ou cortesia); trial nunca tem features (catálogo vazio); estados
     * não-ativos OU qualquer suspensão (admin/billing/fraude) — mesmo com
     * status=ativo — zeram a lista. CRÍTICO: um gabinete suspenso por fraude
     * NUNCA mantém acesso a recursos PRO só porque o status ainda diz "ativo".
     *
     * @return list<string>
     */
    public static function recursos(?Gabinete $gabinete): array
    {
        if (! $gabinete instanceof Gabinete) {
            return [];
        }

        if ($gabinete->suspensao !== null) {
            return [];
        }

        if ($gabinete->status !== GabineteStatus::Ativo) {
            return [];
        }

        return self::features($gabinete->plano);
    }

    /**
     * Preço mensal do plano (reais), do catálogo.
     */
    public static function preco(?GabinetePlano $plano): float
    {
        if (! $plano instanceof GabinetePlano) {
            return 0.0;
        }

        return (float) config("planos.{$plano->value}.preco", 0);
    }
}
