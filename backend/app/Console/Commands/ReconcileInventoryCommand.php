<?php

namespace App\Console\Commands;

use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\StockMovement;
use App\Services\Warehouse\MaterialStockReconciler;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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

        $query = Material::withoutGlobalScopes();
        if ($tenantOption !== null && $tenantOption !== '') {
            $query->where('tenant_id', (int) $tenantOption);
        }

        $scanned = 0;
        $discrepancies = 0;
        $fixedCount = 0;

        foreach ($this->reports($query) as [$material, $report]) {
            $scanned++;

            if ($report['issues'] === []) {
                continue;
            }

            $discrepancies++;
            Log::warning('库存守恒核对发现差异', [
                'tenant_id' => $material->tenant_id,
                'material_id' => $material->id,
                'issues' => $report['issues'],
                'fix_requested' => $fix,
            ]);
            $this->warn(sprintf(
                '[%s #%d] %s',
                $material->code,
                $material->id,
                implode('；', $report['issues'])
            ));

            if (! $fix) {
                continue;
            }

            if ($this->applySafeFix($material, $report, $reconciler)) {
                $after = $this->reports((clone $query)->whereKey($material->id))->current();
                if ($after && $after[1]['issues'] === []) {
                    $fixedCount++;
                    $discrepancies--;
                    $this->info(sprintf('[%s #%d] 已安全核对修复。', $material->code, $material->id));
                }
            }
        }

        if ($scanned === 0) {
            $this->info('未找到需要核对的物料记录。');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line(sprintf(
            '扫描物料数：%d，剩余不一致数：%d，已修复数：%d',
            $scanned,
            $discrepancies,
            $fixedCount
        ));

        return $discrepancies > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** Read balances and allocations in one snapshot, then check lots once per batch. */
    private function reports(Builder $query): \Generator
    {
        $query = (clone $query)->select('materials.*')
            ->selectSub(DB::table('stock_movements')
                ->whereColumn('material_id', 'materials.id')->where('affects_global', true)
                ->selectRaw('SUM(quantity)'), 'ledger_total')
            ->selectSub(DB::table('material_allocations')
                ->whereColumn('material_id', 'materials.id')->where('status', MaterialAllocation::STATUS_ALLOCATED)
                ->selectRaw('SUM(allocated_qty)'), 'allocation_total')
            ->selectSub(DB::table('warehouse_stocks')
                ->whereColumn('material_id', 'materials.id')->whereNull('material_lot_id')
                ->selectRaw('SUM(quantity)'), 'bulk_total')
            ->selectSub(DB::table('material_allocations as ma')
                ->join('batches as b', 'b.id', '=', 'ma.batch_id')
                ->join('work_orders as wo', 'wo.id', '=', 'b.work_order_id')
                ->whereColumn('ma.material_id', 'materials.id')
                ->where('ma.status', MaterialAllocation::STATUS_ALLOCATED)
                ->whereNotIn('b.status', ['done', 'cancelled'])
                ->whereNotIn('wo.status', ['DONE', 'CANCELLED', 'REJECTED'])
                ->selectRaw('SUM(CASE WHEN ma.allocated_qty > ma.location_deducted_qty THEN ma.allocated_qty - ma.location_deducted_qty ELSE 0 END)'), 'unbooked');

        foreach ($query->lazyById(250)->chunk(250) as $chunk) {
            $materials = $chunk->collect();
            $overflow = DB::table('warehouse_stocks')
                ->whereIn('material_id', $materials->pluck('id'))
                ->whereNotNull('warehouse_id')
                ->selectRaw(
                    'material_id, warehouse_id, '
                    .'SUM(CASE WHEN material_lot_id IS NULL THEN quantity ELSE 0 END) as bulk_qty, '
                    .'SUM(CASE WHEN material_lot_id IS NOT NULL THEN quantity ELSE 0 END) as lot_qty'
                )
                ->groupBy('material_id', 'warehouse_id')
                ->get()
                ->filter(fn ($row) => round((float) $row->lot_qty - (float) $row->bulk_qty, 4) > 0.0001)
                ->keyBy('material_id');

            foreach ($materials as $material) {
                yield [$material, $this->inspectMaterial($material, $overflow->get($material->id))];
            }
        }
    }

    private function inspectMaterial(Material $material, ?object $lotOverflow): array
    {
        $global = round((float) ($material->getRawOriginal('stock_quantity') ?? $material->stock_quantity ?? 0), 4);
        $reserved = round((float) ($material->getRawOriginal('reserved_quantity') ?? $material->reserved_quantity ?? 0), 4);

        $ledger = round((float) $material->ledger_total, 4);
        $expectedFromWarehouses = $material->bulk_total !== null
            ? round((float) $material->bulk_total - (float) $material->unbooked, 4)
            : null;
        $expectedReserved = round((float) $material->allocation_total, 4);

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
            'expected_from_warehouses' => $expectedFromWarehouses,
            'issues' => $issues,
        ];
    }

    private function applySafeFix(Material $material, array $report, MaterialStockReconciler $reconciler): bool
    {
        $applied = false;

        $expected = $report['expected_from_warehouses'];
        if ($expected !== null && abs($report['global'] - $expected) >= 0.0001) {
            // The reconciler re-reads balances after locking the material.
            $reconciler->reconcile($material->id);
            $applied = true;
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
}
