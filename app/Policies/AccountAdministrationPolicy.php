<?php

namespace App\Policies;

use App\Models\User;

class AccountAdministrationPolicy
{
    public function statusBlock(User $actor, User $target, string $status, bool $lastAdmin): ?string
    {
        if ($status === 'active') {
            return null;
        }
        if ($actor->is($target)) {
            return 'SELF_SUSPENSION';
        }

        return $lastAdmin ? 'LAST_ADMIN' : null;
    }

    public function rolesBlock(User $target, array $staffRoles, bool $lastAdmin): ?string
    {
        if ($lastAdmin && ! in_array('admin', $staffRoles, true)) {
            return 'LAST_ADMIN';
        }

        return ! $staffRoles && ! $target->hasRole('doctor', 'patient') ? 'ROLE_REQUIRED' : null;
    }
}
