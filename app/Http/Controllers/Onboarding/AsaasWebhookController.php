<?php

namespace App\Http\Controllers\Onboarding;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessAsaasWebhook;
use App\Models\WebhookEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;

/**
 * Webhook do Asaas. Público (sem sanctum), mas autenticado pelo header
 * `asaas-access-token` comparado em tempo constante. NUNCA confia no corpo:
 * apenas registra e enfileira; o job reconsulta a API antes de liberar acesso.
 */
class AsaasWebhookController extends Controller
{
    public function handle(Request $request)
    {
        $tokenEsperado = (string) config('services.asaas.webhook_token');

        // Sem token configurado, recusamos (fail-closed) para não aceitar
        // webhooks não autenticados.
        if ($tokenEsperado === '') {
            return response()->json(['message' => 'Webhook não configurado.'], 503);
        }

        $tokenRecebido = (string) $request->header('asaas-access-token', '');

        if (! hash_equals($tokenEsperado, $tokenRecebido)) {
            return response()->json(['message' => 'Não autorizado.'], 401);
        }

        $payload = $request->json()->all();

        // event_id: id do evento no Asaas; fallback determinístico se ausente.
        $eventId = $payload['id'] ?? 'sha:'.hash('sha256', $request->getContent());
        $tipo = $payload['event'] ?? null;

        try {
            $evento = WebhookEvent::create([
                'gateway' => 'asaas',
                'event_id' => $eventId,
                'tipo' => $tipo,
                'status' => 'recebido',
                'payload' => $payload,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // Reentrega do mesmo evento: idempotente, já recebido.
            return response()->json(['message' => 'Evento já recebido.'], 200);
        }

        ProcessAsaasWebhook::dispatch($evento->id);

        return response()->json(['message' => 'Recebido.'], 200);
    }
}
