<?php

namespace App\Sync\Shapes;

use App\Models\User;
use App\Sync\Shape;

class WorkstationTypesShape extends Shape
{
    public function table(): string
    {
        return 'workstation_types';
    }

    public function tabs(): array
    {
        return ['structure'];
    }

    public function columns(): array
    {
        return ['id', 'code', 'name', 'description', 'is_active', 'created_at', 'updated_at'];
    }

    public function where(User $user): ?string
    {
        return '(tenant_key IS NULL OR tenant_key = '.(int) $user->tenant_id.')';
    }

    public function tenantChannel(User $user): string
    {
        return (string) ($user->tenant_id ?? 0);
    }
}
