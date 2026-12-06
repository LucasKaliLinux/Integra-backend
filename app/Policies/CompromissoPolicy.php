<?php

namespace App\Policies;

use App\Models\Compromisso;
use App\Models\User;

class CompromissoPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        if ($user->hasRole('super_admin')) {
            return true;
        }

        return null;
    }

    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Compromisso $compromisso): bool
    {
        return $user->deputado_id === $compromisso->deputado_id;
    }

    public function create(User $user): bool
    {
        return $user->hasAnyRole(['admin', 'manager', 'cabinet']);
    }

    public function update(User $user, Compromisso $compromisso): bool
    {
        return $user->deputado_id === $compromisso->deputado_id
            && $user->hasAnyRole(['admin', 'manager', 'cabinet']);
    }

    public function delete(User $user, Compromisso $compromisso): bool
    {
        return $user->deputado_id === $compromisso->deputado_id
            && $user->hasAnyRole(['admin', 'manager', 'cabinet']);
    }
}
