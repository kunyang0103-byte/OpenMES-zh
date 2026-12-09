<?php

namespace App\Console\Commands;

use App\Models\LabelTemplate;
use App\Models\ProcessSegment;
use App\Models\ReceivingLocation;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Execution\Execution;
use App\Services\Execution\InspectionDefinition;
use App\Services\Execution\InspectionSampleTemplates;
use App\Services\Execution\StandardActions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SeedHydrationSampleCommand extends Command
{
    protected $signature = 'execution:seed-hydration-sample {--tenant= : Tenant ID (defaults to the standalone installation)}';

    protected $description = 'Seed the water refill unit inspection action and quarantine bin';

    public function handle(StandardActions $actions): int
    {
        $tenant = $this->option('tenant');
        if ($tenant !== null && (! ctype_digit((string) $tenant) || ! Tenant::whereKey((int) $tenant)->exists())) {
            $this->error('The selected tenant does not exist.');

            return self::FAILURE;
        }
        $tenantId = $tenant === null ? null : (int) $tenant;

        try {
            DB::transaction(function () use ($tenantId, $actions) {
                $actor = User::where('tenant_id', $tenantId)->where('account_type', 'user')
                    ->orderBy('id')->lazy()->first(fn (User $user) => Execution::can($user, Execution::ENGINEER));
                Execution::require($actor !== null, 'The selected installation needs a user with execution.engineer for the action audit record.');
                User::whereKey($actor->id)->lockForUpdate()->firstOrFail();

                $segment = ProcessSegment::withTrashed()->where('tenant_id', $tenantId)->where('code', 'HYD-INSP-01')->first();
                Execution::require(! $segment?->trashed(), 'The HYD-INSP-01 action code belongs to a deleted process segment.');
                if (! $segment || ! DB::table('execution_action_versions')->where('process_segment_id', $segment->id)->exists()) {
                    $parameters = InspectionSampleTemplates::waterRefillUnit();
                    $actions->add($actor, ['code' => 'HYD-INSP-01', 'name' => $parameters['title'],
                        'kind' => InspectionDefinition::KIND, 'parameters' => $parameters], $segment?->id);
                }

                $bin = ReceivingLocation::where('tenant_id', $tenantId)->where('code', 'QUAR-01')->first();
                Execution::require(! $bin || $bin->is_quarantine, 'The QUAR-01 code already belongs to a bin without quarantine enabled.');
                if ($bin) {
                    Execution::require($bin->is_active && $bin->warehouse()->where('tenant_id', $tenantId)->active()->exists(),
                        'QUAR-01 must be active and belong to an active warehouse in the selected installation.');
                }
                if (! $bin) {
                    $warehouse = Warehouse::where('tenant_id', $tenantId)->active()->forMaterials()
                        ->orderByDesc('is_default')->orderBy('id')->first()
                        ?? Warehouse::firstOrCreate(['tenant_id' => $tenantId, 'code' => 'HYD-SAMPLE'], [
                            'name' => '补水单元样例仓库', 'kind' => Warehouse::KIND_RAW_MATERIAL, 'is_active' => true,
                        ]);
                    Execution::require($warehouse->is_active && $warehouse->acceptsMaterials(), 'The HYD-SAMPLE warehouse must be active and accept materials.');
                    ReceivingLocation::create(['tenant_id' => $tenantId, 'warehouse_id' => $warehouse->id, 'code' => 'QUAR-01',
                        'name' => '隔离库位', 'is_active' => true, 'is_quarantine' => true]);
                }
            }, 3);
        } catch (ValidationException $exception) {
            $this->error(implode(' ', $exception->validator->errors()->all()));

            return self::FAILURE;
        }

        LabelTemplate::ensureDefaultsForScope($tenantId);
        $this->info('Hydration inspection action HYD-INSP-01, quarantine bin QUAR-01 and default label templates are available.');

        return self::SUCCESS;
    }
}
