<?php

namespace App\Http\Controllers\Onboarding;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Http\Controllers\Controller;
use App\Models\Gabinete;
use App\Services\Asaas\AsaasService;
use App\Services\Gabinete\PlanoCatalogo;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * GET /me/assinatura — snapshot SIMPLES para a aba "Cobrança" (Settings).
 *
 * Vive no grupo `client` mas FORA do middleware `plano`: precisa ser acessível
 * a gabinetes trial_expirado / reprovado_trial / assinatura_pendente (para
 * mostrar o CTA de assinar PRO). Gated ao papel admin (Gate `acessar-billing`).
 *
 * SEM histórico de faturas na v1. Degrada graciosamente quando o Asaas não está
 * configurado ou indisponível (assinatura = null, sem quebrar).
 */
class AssinaturaController extends Controller
{
    /**
     * Estados em que faz sentido oferecer o CTA "assinar PRO".
     */
    private const STATUS_CONVERSAO = [
        GabineteStatus::Trial,
        GabineteStatus::TrialExpirado,
        GabineteStatus::ReprovadoTrial,
        GabineteStatus::AssinaturaPendente,
    ];

    public function show(Request $request, AsaasService $asaas)
    {
        $gabinete = $request->user()->deputado?->gabinete;

        if (! $gabinete instanceof Gabinete) {
            return response()->json(['message' => 'Gabinete não encontrado.'], 404);
        }

        $plano = $gabinete->plano instanceof GabinetePlano ? $gabinete->plano : null;
        $status = $gabinete->status instanceof GabineteStatus ? $gabinete->status : null;

        $imuneBilling = $plano?->imuneBilling() ?? false;
        $podeAssinarPro = ! $imuneBilling
            && $status !== null
            && in_array($status, self::STATUS_CONVERSAO, true);

        return response()->json([
            'plano' => $plano?->value,
            'status' => $status?->value,
            'status_legivel' => $status?->label(),
            'trial_dias_restantes' => $gabinete->trialDiasRestantes(),
            'pode_assinar_pro' => $podeAssinarPro,
            'imune_billing' => $imuneBilling,
            'preco_pro' => PlanoCatalogo::preco(GabinetePlano::Pro),
            'assinatura' => $this->snapshotAssinatura($gabinete, $plano, $status, $asaas),
        ]);
    }

    /**
     * Detalhes da assinatura PRO ATIVA (null caso contrário). Só consulta o
     * gateway quando o gabinete está ativo/PRO com assinatura criada e o Asaas
     * configurado; qualquer indisponibilidade degrada para null.
     *
     * @return array<string, mixed>|null
     */
    private function snapshotAssinatura(
        Gabinete $gabinete,
        ?GabinetePlano $plano,
        ?GabineteStatus $status,
        AsaasService $asaas,
    ): ?array {
        if ($status !== GabineteStatus::Ativo
            || $plano !== GabinetePlano::Pro
            || ! $gabinete->gateway_subscription_id
            || ! $asaas->configurado()) {
            return null;
        }

        try {
            $sub = $asaas->obterAssinatura($gabinete->gateway_subscription_id);
        } catch (\Throwable) {
            return null;
        }

        return [
            'valor' => isset($sub['value']) ? (float) $sub['value'] : PlanoCatalogo::preco($plano),
            'proxima_cobranca' => ! empty($sub['nextDueDate'])
                ? Carbon::parse($sub['nextDueDate'])->format('d/m/Y')
                : null,
            'forma_pagamento' => $sub['billingType'] ?? null,
            // O Asaas não expõe um portal self-service simples via API; o
            // "gerenciar/cancelar" no frontend cai no CTA enquanto isso.
            'portal_url' => null,
        ];
    }
}
