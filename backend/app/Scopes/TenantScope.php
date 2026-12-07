<?php

namespace App\Scopes;

use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        // hasUser() checks internal guard state without triggering user loading from session,
        // avoiding infinite recursion when the scope is applied during authentication.
        $tenant = app(TenantContext::class);
        if ($tenant->isEstablished() || auth()->hasUser()) {
            $builder->where($model->qualifyColumn('tenant_id'),
                $tenant->isEstablished() ? $tenant->id() : auth()->user()->tenant_id);
        }
    }
}
