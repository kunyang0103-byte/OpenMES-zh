<?php

use App\Enums\WorkOrderStatus;
use App\Models\Batch;
use App\Models\Issue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const ONE_OPEN_STOP_UNIQUE = 'work_order_stops_one_open_per_order_unique';

    public function up(): void
    {
        $duplicateOrders = DB::table('work_order_stops')
            ->select('work_order_id')
            ->whereNull('resumed_at')
            ->groupBy('work_order_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('work_order_id');

        foreach ($duplicateOrders as $workOrderId) {
            $ids = DB::table('work_order_stops')
                ->where('work_order_id', $workOrderId)
                ->whereNull('resumed_at')
                ->orderByDesc('id')
                ->pluck('id');

            $idsToClose = $ids->slice(1)->all();
            if ($idsToClose !== []) {
                DB::table('work_order_stops')
                    ->whereIn('id', $idsToClose)
                    ->update([
                        'resumed_at' => now(),
                        'resume_notes' => '迁移去重自动关闭历史重复未闭环停线记录',
                        'updated_at' => now(),
                    ]);
            }
        }

        DB::statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS '.self::ONE_OPEN_STOP_UNIQUE
            .' ON work_order_stops (work_order_id) WHERE resumed_at IS NULL'
        );

        if (DB::getDriverName() === 'pgsql') {
            $workOrderStatuses = implode(', ', array_map(fn (string $v) => "'{$v}'", WorkOrderStatus::values()));
            $batchStatuses = implode(', ', array_map(fn (string $v) => "'{$v}'", [
                Batch::STATUS_PENDING,
                Batch::STATUS_IN_PROGRESS,
                Batch::STATUS_DONE,
                Batch::STATUS_CANCELLED,
            ]));
            $issueStatuses = implode(', ', array_map(fn (string $v) => "'{$v}'", [
                Issue::STATUS_OPEN,
                Issue::STATUS_ACKNOWLEDGED,
                Issue::STATUS_RESOLVED,
                Issue::STATUS_CLOSED,
            ]));

            DB::statement('ALTER TABLE work_orders DROP CONSTRAINT IF EXISTS work_orders_status_check');
            DB::statement(
                "ALTER TABLE work_orders ADD CONSTRAINT work_orders_status_check CHECK (status IN ({$workOrderStatuses}))"
            );
            DB::statement('ALTER TABLE batches DROP CONSTRAINT IF EXISTS batches_status_check');
            DB::statement(
                "ALTER TABLE batches ADD CONSTRAINT batches_status_check CHECK (status IN ({$batchStatuses}))"
            );
            DB::statement('ALTER TABLE issues DROP CONSTRAINT IF EXISTS issues_status_check');
            DB::statement(
                "ALTER TABLE issues ADD CONSTRAINT issues_status_check CHECK (status IN ({$issueStatuses}))"
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE issues DROP CONSTRAINT IF EXISTS issues_status_check');
            DB::statement('ALTER TABLE batches DROP CONSTRAINT IF EXISTS batches_status_check');
            DB::statement('ALTER TABLE work_orders DROP CONSTRAINT IF EXISTS work_orders_status_check');
        }

        DB::statement('DROP INDEX IF EXISTS '.self::ONE_OPEN_STOP_UNIQUE);
    }
};
