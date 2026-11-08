<?php

namespace App\Http\Controllers\Onboarding;

use App\Enums\GabinetePlano;
use App\Http\Controllers\Controller;
use App\Http\Requests\Onboarding\CheckoutRequest;
use App\Http\Requests\Onboarding\EscolherPlanoRequest;
use App\Http\Resources\GabineteResource;
use App\Services\Asaas\AsaasNaoConfiguradoException;
use App\Services\Asaas\AsaasRequestException;
use App\Services\Asaas\AssinaturaService;
use App\Services\Gabinete\GabineteStateMachine;
use App\Services\Gabinete\TransicaoInvalidaException;
use App\Services\Gabinete\TrialJaUtilizadoException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PlanoController extends Controller
{
    public function __construct(private readonly GabineteStateMachine $stateMachine) {}

    /**
     * POST /me/plano — grava a intenção de plano.
     * trial → pendente_aprovacao_trial (aguarda super_admin).
     * pro   → assinatura_pendente (aguarda checkout + webhook).
     */
    public function escolher(EscolherPlanoRequest $request)
    {
        $user = $request->user();

        // Gate: e-mail precisa estar verificado antes de escolher plano.
        if (! $user->hasVerifiedEmail()) {
            return response()->json([
                'message' => 'Verifique seu e-mail antes de escolher um plano.',
                'motivo' => 'email_nao_verificado',
            ], 403);
        }

        $gabinete = $this->gabineteDoUsuario($request);
        if (! $gabinete) {
            return response()->json(['message' => 'Gabinete não encontrado.'], 404);
        }

        $plano = GabinetePlano::from($request->input('plano'));

        try {
            $this->stateMachine->escolherPlano($gabinete, $plano);
        } catch (TrialJaUtilizadoException $e) {
            // Trial é one-shot por gabinete: já foi consumido antes.
            return response()->json([
                'message' => $e->getMessage(),
                'motivo' => 'trial_ja_utilizado',
            ], 422);
        } catch (TransicaoInvalidaException) {
            return response()->json([
                'message' => 'Não é possível escolher um plano no estado atual do gabinete.',
            ], 422);
        }

        return response()->json([
            'message' => $plano === GabinetePlano::Trial
                ? 'Plano trial solicitado. Aguarde a aprovação da nossa equipe.'
                : 'Plano PRO selecionado. Finalize o pagamento para ativar.',
            'gabinete' => new GabineteResource($gabinete->refresh()),
        ]);
    }

    /**
     * POST /me/checkout — SÓ PRO. Cria a assinatura no Asaas. NÃO libera acesso
     * (o gabinete só vira `ativo` pelo webhook de pagamento confirmado).
     *
     * Ownership/autorização (e-mail verificado, gabinete do USUÁRIO autenticado)
     * é resolvida AQUI; o AssinaturaService só recebe o Gabinete já autorizado.
     */
    public function checkout(CheckoutRequest $request, AssinaturaService $assinaturaService)
    {
        $user = $request->user();

        if (! $user->hasVerifiedEmail()) {
            return response()->json([
                'message' => 'Verifique seu e-mail antes de finalizar a assinatura.',
                'motivo' => 'email_nao_verificado',
            ], 403);
        }

        $gabinete = $this->gabineteDoUsuario($request);
        if (! $gabinete) {
            return response()->json(['message' => 'Gabinete não encontrado.'], 404);
        }

        if (! $assinaturaService->elegivelParaCheckout($gabinete)) {
            return response()->json([
                'message' => 'Checkout disponível apenas para o plano PRO aguardando pagamento ou upgrade de um trial ativo.',
            ], 422);
        }

        try {
            $resultado = $assinaturaService->checkout(
                $gabinete,
                $user,
                (string) $request->input('cpf_cnpj'),
                (string) $request->input('forma_pagamento'),
                $request->ip(),
                $request->userAgent(),
            );
        } catch (AsaasNaoConfiguradoException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        } catch (AsaasRequestException $e) {
            // 4xx/5xx do gateway → 422 LIMPO (descrições do Asaas, já em pt-BR).
            // Nada de vazar o wrapper técnico nem o CPF/CNPJ em log.
            Log::warning('Asaas recusou o checkout.', [
                'gabinete_id' => $gabinete->id,
                'status' => $e->statusCode(),
                'descricoes' => $e->descricoes(), // só código/descrição, sem documento
            ]);

            return response()->json([
                'message' => $e->mensagemUsuario(),
                'motivo' => 'gateway_rejeitou',
            ], 422);
        }

        $assinatura = $resultado['assinatura'];

        return response()->json([
            'message' => 'Assinatura criada. Conclua o pagamento para ativar o acesso.',
            'assinatura' => [
                'id' => $assinatura['id'] ?? null,
                'status' => $assinatura['status'] ?? null,
                'invoice_url' => $resultado['link_pagamento'],
                'checkout_url' => $resultado['link_pagamento'],
            ],
            'gabinete' => new GabineteResource($gabinete->refresh()),
        ], 201);
    }

    /**
     * POST /me/plano/voltar — "voltar / trocar de plano" (assinatura_pendente →
     * email_verificado). REGRA: pagamento SEMPRE vence — a orquestração
     * (lock + reconsulta + downgrade/cancelamento) vive em AssinaturaService;
     * aqui só resolvemos ownership e traduzimos o resultado em resposta HTTP.
     */
    public function voltar(Request $request, AssinaturaService $assinaturaService)
    {
        $gabinete = $this->gabineteDoUsuario($request);
        if (! $gabinete) {
            return response()->json(['message' => 'Gabinete não encontrado.'], 404);
        }

        $resultado = $assinaturaService->voltar(
            $gabinete,
            $request->user(),
            $request->ip(),
            $request->userAgent(),
        );

        return $this->responderVoltar($resultado);
    }

    private function responderVoltar(array $resultado)
    {
        $gabinete = $resultado['gabinete'];

        return match ($resultado['tipo']) {
            'ja_pago' => response()->json([
                'message' => 'Seu pagamento já foi confirmado. Acesso ativo.',
                'ja_pago' => true,
                'gabinete' => new GabineteResource($gabinete->refresh()),
            ]),
            'downgrade' => response()->json([
                'message' => 'Você voltou para a escolha de plano.',
                'ja_pago' => false,
                'gabinete' => new GabineteResource($gabinete->refresh()),
            ]),
            'gateway_indisponivel' => response()->json([
                'message' => 'Não foi possível verificar o pagamento agora. Tente novamente em instantes.',
                'motivo' => 'gateway_indisponivel',
            ], 503),
            default => response()->json([
                'message' => 'Não foi possível voltar: o estado da assinatura mudou.',
                'gabinete' => new GabineteResource($gabinete->refresh()),
            ], 409),
        };
    }

    private function gabineteDoUsuario(Request $request)
    {
        return $request->user()->deputado?->gabinete;
    }
}
