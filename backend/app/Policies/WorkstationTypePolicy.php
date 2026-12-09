<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WorkstationType;
use App\Services\Execution\Execution;
use App\Support\TabRegistry;

class WorkstationTypePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, WorkstationType $wt): bool
    {
        return $wt->isAvailableTo($user->tenant_id);
    }

    public function create(User $user): bool
    {
        return $user->hasRole('Admin');
    }

    public function update(User $user, WorkstationType $wt): bool
    {
        return $user->hasRole('Admin') && $wt->isOwnedBy($user->tenant_id);
    }

    public function delete(User $user, WorkstationType $wt): bool
    {
        return $this->update($user, $wt);
    }

    public function configureCapabilities(User $user): bool
    {
        return Execution::can($user, Execution::ENGINEER);
    }

    public function administerDirectory(User $user): bool
    {
        return $user->can(TabRegistry::permission('structure'));
    }

    public function editCapability(User $user, WorkstationType $type): bool
    {
        if ($this->administerDirectory($user)) {
            return $type->isOwnedBy($user->tenant_id);
        }

        return $this->configureCapabilities($user) && $type->tenant_key === ($user->tenant_id ?? 0);
    }
}
