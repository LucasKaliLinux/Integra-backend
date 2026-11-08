<?php

namespace App\Policies;

use App\Models\User;

class InsightPolicy
{
    /**
     * Super admins podem tudo.
     */
    public function before(User $user, string $ability): ?bool
    {
        if ($user->hasRole('super_admin')) {
            return true;
        }

        return null;
    }

    /**
     * Consultar insight (GET). Qualquer usuário do gabinete.
     *
     * O escopo por deputado é garantido no controller/builder (os dados do
     * dossiê são filtrados por deputado_id), então aqui basta validar o papel.
     */
    public function view(User $user): bool
    {
        return $user->hasAnyRole(['admin', 'manager', 'cabinet']);
    }

    /**
     * Gerar/regenerar insight (POST) — operação que consome API paga.
     * Liberada a todos os papéis do gabinete (o custo é contido por
     * cache + cooldown no controller).
     */
    public function generate(User $user): bool
    {
        return $user->hasAnyRole(['admin', 'manager', 'cabinet']);
    }
}
