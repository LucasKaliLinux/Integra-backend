<?php

namespace App\Services;

use App\Models\FeedAtividade;
use Illuminate\Support\Facades\Log;

/**
 * Centraliza a escrita do Feed de atividade da equipe (Sala de Situação).
 *
 * Princípio: a fonte do feed é uma tabela dedicada escrita EXPLICITAMENTE pelos
 * controllers no momento da ação, para capturar o ator honesto (auth()->id()).
 * Deve ser chamado DEPOIS do save/commit da ação de negócio — a gravação do
 * feed nunca pode quebrar a ação (try/catch silencioso).
 */
class FeedService
{
    /**
     * Registra uma entrada no feed do gabinete do usuário autenticado.
     *
     * @param  string  $verbo  criar|editar|status|excluir
     * @param  string  $alvoTipo  acao|lideranca|compromisso
     * @param  int|null  $alvoId  ID do alvo (pode já ter sido excluído)
     * @param  string  $alvoRotulo  Snapshot do título/nome no momento da ação
     * @param  array<string, mixed>  $contexto  Dados extras (ex.: status_nome)
     */
    public static function registrar(
        string $verbo,
        string $alvoTipo,
        ?int $alvoId,
        string $alvoRotulo,
        array $contexto = []
    ): void {
        try {
            $user = auth()->user();

            // Guard (defesa extra contra import/console/super_admin): sem usuário
            // autenticado ou sem deputado NÃO há feed de equipe para gravar.
            if (! $user || ! $user->deputado_id) {
                return;
            }

            // Remove chaves nulas para não poluir o JSON do contexto.
            $contexto = array_filter($contexto, static fn ($v) => $v !== null && $v !== '');

            FeedAtividade::create([
                'deputado_id' => $user->deputado_id,
                'user_id' => $user->id,
                'verbo' => $verbo,
                'alvo_tipo' => $alvoTipo,
                'alvo_id' => $alvoId,
                'alvo_rotulo' => mb_substr($alvoRotulo, 0, 255),
                'contexto' => $contexto !== [] ? $contexto : null,
            ]);
        } catch (\Throwable $e) {
            // Falha ao gravar o feed NUNCA interrompe a ação de negócio.
            Log::warning('Falha ao registrar feed de atividade.', [
                'verbo' => $verbo,
                'alvo_tipo' => $alvoTipo,
                'alvo_id' => $alvoId,
                'erro' => $e->getMessage(),
            ]);
        }
    }
}
