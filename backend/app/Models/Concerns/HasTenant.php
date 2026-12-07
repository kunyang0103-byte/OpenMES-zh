<?php

namespace App\Models\Concerns;

use App\Scopes\TenantScope;
use App\Support\TenantContext;

trait HasTenant
{
    public static function bootHasTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function ($model) {
            if (! empty($model->tenant_id)) {
                return;
            }

            $tenant = app(TenantContext::class);
            $tenantId = $tenant->isEstablished() ? $tenant->id() : auth()->user()?->tenant_id;

            if ($tenantId) {
                $model->tenant_id = $tenantId;
            }
        });
    }
}
