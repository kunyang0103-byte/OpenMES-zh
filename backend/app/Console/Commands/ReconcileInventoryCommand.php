<?php

namespace App\Console\Commands;

use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\StockMovement;
use App\Models\WarehouseStock;
use App\Services\Warehouse\MaterialStockReconciler;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileInventoryCommand extends Command
{
    protected $signature = 'mes:reconcile-inventory
                            {--fix : Apply safe reconciliation}
                            {--tenant= : Scope check and reconciliation to a tenant ID}';

    protected $description = '检查并核对全局库存、分仓库存、有效库存流水（affects_global=true）及预留数量的一致性。';

    public function handle(MaterialStockReconciler $reconciler): int
    {
        $fix = (bool) $this->option('fix');
        $tenantOption = $this->option('tenant');

        $query = Material::withoutGlobalScopes()->orderBy('id');
        if ($tenantOption !== null && $tenantOption !== '') {
            $query->where('tenant_id', (int) $tenantOption);
        }

        $materials = $query->get();
        if ($materials->isEmpty()) {
            $this->info('未找到需要核对的物料记录。');

            return self::SUCCESS;
        }

        $discrepancies = 0;
        $fixedCount = 0;

        foreach ($materials as $material) {
            $report = $this->inspectMaterial($material);

            if ($report['issues'] === []) {
                continue;
            }

            $discrepancies++;
            $this->warn(sprintf(
                '[%s #%d] %s',
                $material->code,
                $material->id,
                implode('；', $report['issues'])
            ));

            if (! $fix) {
                continue;
            }

            if ($this->applySafeFix($material, $reconciler)) {
                $after = $this->inspectMaterial($material->fresh());
                if ($after['issues'] === []) {
                    $fixedCount++;
                    $discrepancies--;
                    $this->info(sprintf('[%s #%d] 已安全核对修复。', $material->code, $material->id));
                }
            }
        }

        $this->newLine();
        $this->line(sprintf(
            '扫描物料数：%d，剩余不一致数：%d，已修复数：%d',
            $materials->count(),
            $discrepancies,
            $fixedCount
        ));

        return $discrepancies > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array{
     *     global: float,
     *     ledger: float,
     *     reserved: float,
     *     expected_reserved: float,
     *     has_bulk_warehouses: bool,
     *     expected_from_warehouses: float|null,
     *     issues: list<string>
     * }
     */
    private function inspectMaterial(Material $material): array
    {
        $global = round((float) ($material->getRawOriginal('stock_quantity') ?? $material->stock_quantity ?? 0), 4);
        $reserved = round((float) ($material->getRawOriginal('reserved_quantity') ?? $material->reserved_quantity ?? 0), 4);

        $ledger = round((float) DB::table('stock_movements')
            ->where('material_id', $material->id)
            ->where('affects_global', true)
            ->sum('quantity'), 4);

        $hasBulkWarehouses = WarehouseStock::withoutGlobalScopes()
            ->where('material_id', $material->id)
            ->whereNull('material_lot_id')
            ->exists();

        $expectedFromWarehouses = $hasBulkWarehouses
            ? $this->expectedFromWarehouses($material->id)
            : null;

        $expectedReserved = round((float) DB::table('material_allocations')
            ->where('material_id', $material->id)
            ->where('status', MaterialAllocation::STATUS_ALLOCATED)
            ->sum('allocated_qty'), 4);

        $issues = [];

        if ($expectedFromWarehouses !== null && abs($global - $expectedFromWarehouses) >= 0.0001) {
            $issues[] = sprintf('全局库存(%s)与分仓库存净额(%s)不一致', $global, $expectedFromWarehouses);
        }

        if (abs($global - $ledger) >= 0.0001) {
            $issues[] = sprintf('全局库存(%s)与有效流水汇总(%s)不一致', $global, $ledger);
        }

        if (abs($reserved - $expectedReserved) >= 0.0001) {
            $issues[] = sprintf('预留库存(%s)与有效分配汇总(%s)不一致', $reserved, $expectedReserved);
        }

        $lotOverflow = DB::table('warehouse_stocks')
            ->where('material_id', $material->id)
            ->whereNotNull('warehouse_id')
            ->selectRaw(
                'warehouse_id, '
                .'COALESCE(SUM(CASE WHEN material_lot_id IS NULL THEN quantity ELSE 0 END), 0) as bulk_qty, '
                .'COALESCE(SUM(CASE WHEN material_lot_id IS NOT NULL THEN quantity ELSE 0 END), 0) as lot_qty'
            )
            ->groupBy('warehouse_id')
            ->get()
            ->first(fn ($row) => round((float) $row->lot_qty - (float) $row->bulk_qty, 4) > 0.0001);

        if ($lotOverflow !== null) {
            $issues[] = sprintf(
                '仓库#%d 批次库存合计(%s)大于仓库汇总库存(%s)',
                $lotOverflow->warehouse_id,
                round((float) $lotOverflow->lot_qty, 4),
                round((float) $lotOverflow->bulk_qty, 4)
            );
        }

        return [
            'global' => $global,
            'ledger' => $ledger,
            'reserved' => $reserved,
            'expected_reserved' => $expectedReserved,
            'has_bulk_warehouses' => $hasBulkWarehouses,
            'expected_from_warehouses' => $expectedFromWarehouses,
            'issues' => $issues,
        ];
    }

    private function applySafeFix(Material $material, MaterialStockReconciler $reconciler): bool
    {
        $applied = false;

        $hasBulkWarehouses = WarehouseStock::withoutGlobalScopes()
            ->where('material_id', $material->id)
            ->whereNull('material_lot_id')
            ->exists();

        if ($hasBulkWarehouses) {
            $globalBefore = round((float) ($material->getRawOriginal('stock_quantity') ?? $material->stock_quantity ?? 0), 4);
            $expected = $this->expectedFromWarehouses($material->id);
            if (abs($globalBefore - $expected) >= 0.0001) {
                $reconciler->reconcile($material->id);
                $applied = true;
            }
        }

        DB::transaction(function () use ($material, &$applied) {
            $locked = Material::withoutGlobalScopes()->whereKey($material->id)->lockForUpdate()->first();
            if (! $locked) {
                return;
            }

            $global = round((float) ($locked->getRawOriginal('stock_quantity') ?? $locked->stock_quantity ?? 0), 4);
            $ledger = round((float) DB::table('stock_movements')
                ->where('material_id', $locked->id)
                ->where('affects_global', true)
                ->sum('quantity'), 4);

            $ledgerDelta = round($global - $ledger, 4);
            if (abs($ledgerDelta) >= 0.0001) {
                StockMovement::forceCreate([
                    'tenant_id' => $locked->tenant_id,
                    'material_id' => $locked->id,
                    'warehouse_id' => null,
                    'affects_global' => true,
                    'movement_type' => StockMovement::TYPE_ADJUSTMENT,
                    'quantity' => $ledgerDelta,
                    'balance_after' => $global,
                    'source_type' => 'reconcile_inventory',
                    'source_id' => null,
                    'reason' => '库存对账指令自动补齐流水差额',
                    'performed_by' => null,
                    'performed_at' => now(),
                ]);
                $applied = true;
            }

            $reserved = round((float) ($locked->getRawOriginal('reserved_quantity') ?? $locked->reserved_quantity ?? 0), 4);
            $expectedReserved = round((float) DB::table('material_allocations')
                ->where('material_id', $locked->id)
                ->where('status', MaterialAllocation::STATUS_ALLOCATED)
                ->sum('allocated_qty'), 4);

            if (abs($reserved - $expectedReserved) >= 0.0001) {
                $locked->reserved_quantity = $expectedReserved;
                $locked->save();
                $applied = true;
            }
        });

        return $applied;
    }

    private function expectedFromWarehouses(int $materialId): float
    {
        $bulkBalance = (float) WarehouseStock::withoutGlobalScopes()
            ->where('material_id', $materialId)
            ->whereNull('material_lot_id')
            ->sum('quantity');

        $unbooked = (float) DB::table('material_allocations as ma')
            ->join('batches as b', 'b.id', '=', 'ma.batch_id')
            ->join('work_orders as wo', 'wo.id', '=', 'b.work_order_id')
            ->where('ma.material_id', $materialId)
            ->where('ma.status', MaterialAllocation::STATUS_ALLOCATED)
            ->whereNotIn('b.status', ['done', 'cancelled'])
            ->whereNotIn('wo.status', ['DONE', 'CANCELLED', 'REJECTED'])
            ->selectRaw('COALESCE(SUM(CASE WHEN ma.allocated_qty > ma.location_deducted_qty THEN ma.allocated_qty - ma.location_deducted_qty ELSE 0 END), 0) as unbooked')
            ->value('unbooked');

        return round($bulkBalance - $unbooked, 4);
    }
}
