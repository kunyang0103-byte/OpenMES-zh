<?php

namespace App\Services\Execution;

use App\Models\User;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\ModuleRegistry;

class EngineeringWorkspace
{
    public const HOME = 'admin.product-types.index';

    public static function canConfigure(User $user): bool
    {
        return ! $user->hasRole(ShippedUnitTrace::ROLE)
            && Execution::can($user, Execution::ENGINEER)
            && ModuleRegistry::isTabEnabled('production');
    }

    public static function homeRoute(User $user): ?string
    {
        if ($user->hasRole('Admin')
            || ! self::canConfigure($user)
            || Execution::can($user, Execution::QUALITY)
            || Execution::can($user, Execution::FINAL)) {
            return null;
        }

        return self::HOME;
    }
}
