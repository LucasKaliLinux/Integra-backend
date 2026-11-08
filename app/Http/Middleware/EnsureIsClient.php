<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureIsClient
{
    /**
     * Garante que o usuário é cliente (tem deputado_id) e NÃO é super_admin
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Super admin não pode acessar rotas de cliente
        if ($user->hasRole('super_admin')) {
            return response()->json([
                'message' => 'Super administradores não têm acesso a recursos de clientes',
            ], 403);
        }

        // Verifica se tem deputado vinculado
        if (! $user->deputado_id) {
            return response()->json([
                'message' => 'Usuário não vinculado a nenhum deputado',
            ], 403);
        }

        $deputado = $user->deputado;
        $gabinete = $deputado?->gabinete;

        // FAIL-CLOSED: sem gabinete (invariante quebrada) bloqueia — nunca
        // libera acesso por acidente.
        if (! $gabinete) {
            return response()->json([
                'message' => 'Gabinete não encontrado. Complete o cadastro para acessar.',
                'motivo' => 'sem_gabinete',
            ], 403);
        }

        // Enforcement amplo da suspensão: Gabinete::bloqueiaCliente() (fonte
        // única da verdade, NÃO o campo decorativo deputados.ativo) derruba
        // TODAS as rotas de cliente — inclusive lookups, /users e
        // /notificacoes, e inclusive plano=cortesia (imune ao middleware
        // `plano`). Único ponto de verdade — nunca reimplementar aqui.
        if ($gabinete->bloqueiaCliente()) {
            return response()->json([
                'message' => 'Conta suspensa. Entre em contato com o suporte.',
                'motivo' => 'gabinete_suspenso',
                'status' => $gabinete->status?->value,
            ], 403);
        }

        // Carrega deputado no request pra evitar N+1
        $request->merge(['deputado' => $deputado]);

        return $next($request);
    }
}
