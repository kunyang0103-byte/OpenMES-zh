<?php

namespace Database\Seeders;

use App\Models\LabelTemplate;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;

class LabelTemplatesSeeder extends Seeder
{
    public function run(): void
    {
        if (! class_exists(LabelTemplate::class)) {
            return; // Packaging module not installed
        }

        $tenants = Tenant::query()->get();

        if ($tenants->isEmpty() || User::withoutGlobalScopes()->whereNull('tenant_id')->whereNull('deleted_at')->exists()) {
            LabelTemplate::ensureDefaultsForScope(null);
        }

        foreach ($tenants as $tenant) {
            LabelTemplate::ensureDefaultsForScope($tenant->id);
        }
    }
}
