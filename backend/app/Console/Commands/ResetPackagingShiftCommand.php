<?php

namespace App\Console\Commands;

use App\Models\WorkOrder;
use App\Scopes\TenantScope;
use App\Sync\CollectionBroadcaster;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ResetPackagingShiftCommand extends Command
{
    protected $signature = 'packaging:reset-shift';

    public function __construct()
    {
        parent::__construct();
        $this->description = __('Reset packed_qty counters on work_orders for new shift start');
    }

    public function handle(): int
    {
        $count = DB::transaction(function () {
            $updated = 0;

            WorkOrder::withoutGlobalScope(TenantScope::class)
                ->where('packed_qty', '>', 0)
                ->orderBy('id')
                ->chunkById(200, function ($orders) use (&$updated) {
                    $ids = $orders->pluck('id')->all();
                    $now = now();

                    $updated += DB::table('work_orders')
                        ->whereIn('id', $ids)
                        ->where('packed_qty', '>', 0)
                        ->update([
                            'packed_qty' => 0,
                            'updated_at' => $now,
                        ]);

                    foreach ($orders as $order) {
                        CollectionBroadcaster::flush($order);
                    }
                });

            $updated += DB::table('work_orders')
                ->whereNotNull('deleted_at')
                ->where('packed_qty', '>', 0)
                ->update(['packed_qty' => 0]);

            return $updated;
        });

        $this->info("Reset packed_qty on {$count} work orders.");

        return self::SUCCESS;
    }
}
