<?php

namespace App\Policies;

use App\Models\Deputado;
use App\Models\User;

class DeputadoPolicy
{
    /**
     * Excluir (HARD delete) um deputado é operação destrutiva e definitiva —
     * restrita ao super_admin. Defesa em profundidade: a rota já vive atrás do
     * middleware `super_admin`, mas o guard fica também na policy.
     */
    public function delete(User $user, Deputado $deputado): bool
    {
        return $user->hasRole('super_admin');
    }
}
