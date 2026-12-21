<?php

namespace Database\Seeders;

use App\Models\Tenant;
use App\Services\Execution\StandardActions;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;

class StandardActionsSeeder extends Seeder
{
    public function run(): void
    {
        $actions = app(StandardActions::class);
        $context = app(TenantContext::class);
        if ($context->isEstablished() || auth()->hasUser()) {
            $actions->ensureBindFinalSnForScope($context->isEstablished() ? $context->id() : auth()->user()->tenant_id);

            return;
        }

        $actions->ensureBindFinalSnForScope(null);
        foreach (Tenant::query()->pluck('id') as $tenantId) {
            $actions->ensureBindFinalSnForScope((int) $tenantId);
        }
    }
}
