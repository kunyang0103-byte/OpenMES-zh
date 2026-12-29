<?php

namespace App\Services\Erp;

use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\ReceivingLocation;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Services\Erp\Concerns\NormalizesUnits;
use App\Services\Erp\Concerns\ReportsImportRows;
use App\Services\Execution\SemiFinishedStockService;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Warehouse\MaterialStockReconciler;
use App\Support\Units\UnitNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ERP → OpenMES material lot + available-quantity import (#212).
 *
 * An ERP that tracks lots (Pantheon's free-serial-number view is the motivating
 * case) is authoritative about what physically exists, so an imported quantity
 * REPLACES the lot's available quantity rather than adding to it — re-running the
 * sync converges instead of inflating stock.
 *
 * When rows name a warehouse, the per-warehouse lot balance is written too, the
 * material's warehouse total is recomputed from its lots, and the global
 * materials.stock_quantity is re-derived from those totals (MaterialStockReconciler)
 * — otherwise the two views of the same stock drift apart and a later issue drives
 * the global figure negative while the warehouse still shows stock. That makes the
 * ERP lot list authoritative for the (warehouse, material) pairs it touches; bulk
 * stock for materials that are not lot-tracked belongs to the stock import
 * endpoint instead (StockImportService).
 *
 * A lot's unit must be its material's unit (after unit aliases) — a mismatch
 * fails the row rather than storing a quantity in the wrong unit.
 */
class MaterialLotImportService
{
    use NormalizesUnits;
    use ReportsImportRows;

    public function __construct(private MaterialStockReconciler $reconciler) {}

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{imported: int, updated: int, skipped: int, errors: array<int, array<string, mixed>>, warnings: array<int, array<string, mixed>>}
     */
    public function import(array $rows, string $strategy = 'update_or_create', ?string $defaultWarehouseCode = null): array
    {
        return DB::transaction(function () use ($rows, $strategy, $defaultWarehouseCode) {
            // Keep the snapshot, both warehouse totals and global reconciliation atomic.
            // Acquire material locks in the same order as stock documents, before lots.
            $codes = collect($rows)->pluck('material_code')->map(fn ($code) => trim((string) $code))->unique();
            Material::whereIn('code', $codes)->orderBy('id')->lockForUpdate()->get(['id']);

            return $this->importLocked($rows, $strategy, $defaultWarehouseCode);
        }, 3);
    }

    private function importLocked(array $rows, string $strategy, ?string $defaultWarehouseCode): array
    {
        /** @var array<string, array{0: int, 1: int}> touched (warehouse, material) pairs to reconcile */
        $touched = [];
        $units = UnitNormalizer::forCurrentTenant();

        $report = $this->processRows($rows, function (array $row) use ($strategy, $defaultWarehouseCode, &$touched, $units) {
            $lotNumber = trim((string) ($row['lot_number'] ?? ''));

            if ($lotNumber === '') {
                return $this->error('lot_number', __('Lot number is required'));
            }

            $material = Material::where('code', trim((string) ($row['material_code'] ?? '')))->first();

            if (! $material) {
                return $this->error('material_code', __("Material ':code' not found", [
                    'code' => (string) ($row['material_code'] ?? ''),
                ]));
            }

            $warehouseCode = $row['warehouse_code'] ?? $defaultWarehouseCode;
            $warehouse = null;

            if ($warehouseCode !== null && trim((string) $warehouseCode) !== '') {
                $warehouse = $this->resolveWarehouse((string) $warehouseCode);

                if (! $warehouse) {
                    return $this->error('warehouse_code', __("Warehouse ':code' not found", ['code' => $warehouseCode]));
                }
                if (! $warehouse->acceptsMaterials()) {
                    return $this->error('warehouse_code', "仓库 '{$warehouse->code}' 不能接收原料批次。");
                }
            }

            $locationCode = trim((string) ($row['location_code'] ?? $row['bin_code'] ?? ''));
            $location = null;
            if ($locationCode !== '') {
                $location = ReceivingLocation::where('code', $locationCode)->with('warehouse')->first();
                if (! $location || $location->is_active === false) {
                    return $this->error('location_code', "库位 '{$locationCode}' 不存在或未启用。");
                }
                if ($warehouse && $location->warehouse_id !== $warehouse->id) {
                    return $this->error('location_code', "库位 '{$locationCode}' 不属于仓库 '{$warehouse->code}'。");
                }
                $warehouse ??= $location->warehouse;
                if (! $warehouse?->acceptsMaterials()) {
                    return $this->error('location_code', "库位 '{$locationCode}' 所属仓库不能存放物料。");
                }
            }

            $quantity = round((float) ($row['quantity_available'] ?? 0), 4);

            if ($quantity < 0) {
                return $this->error('quantity_available', __('Available quantity cannot be negative'));
            }

            $status = $row['status'] ?? null;

            if ($status !== null && ! in_array($status, MaterialLot::STATUSES, true)) {
                return $this->error('status', __('Unknown lot status :status', ['status' => $status]));
            }

            $unit = $this->quantityUnit($units, $row['unit_of_measure'] ?? null, $material->unit_of_measure, $material->code);

            if ($unit['error']) {
                return $unit['error'];
            }

            $existing = MaterialLot::where('lot_number', $lotNumber)
                ->withExists(['warehouse as in_semi_finished_warehouse' => fn ($q) => $q->withTrashed()->forSemiFinished()])
                ->lockForUpdate()->first();

            // material_lots is unique on (lot_number, tenant), so the same number
            // cannot be reused across materials. Say that plainly rather than
            // letting the insert fail with a database constraint message.
            if ($existing && $existing->material_id !== $material->id) {
                return $this->error('lot_number', __("Lot ':lot' already belongs to material ':code'", [
                    'lot' => $lotNumber,
                    'code' => $existing->material?->code ?? (string) $existing->material_id,
                ]));
            }

            if ($existing && $strategy === 'skip_existing') {
                return $this->skipped();
            }

            if ($existing && $strategy === 'error_on_duplicate') {
                return $this->error('lot_number', __("Lot ':lot' already exists", ['lot' => $lotNumber]));
            }

            if ($existing && ($existing->in_semi_finished_warehouse
                || ($existing->extra_data['source'] ?? null) === SemiFinishedStockService::SOURCE)) {
                return $this->error('lot_number', '半成品批次不能通过原料库存同步覆盖。');
            }

            $attributes = [
                'quantity_available' => $quantity,
                'unit_of_measure' => $unit['unit'] ?? (string) $material->unit_of_measure,
                ...array_intersect_key($row, array_flip(['supplier_lot_no', 'supplier_reference', 'manufacturing_date', 'expiry_date'])),
            ];
            if ($warehouse) {
                $attributes['warehouse_id'] = $warehouse->id;
            } elseif ($existing?->warehouse_id !== null) {
                $warehouse = $existing->warehouse;
                if (! $warehouse?->acceptsMaterials()) {
                    return $this->error('warehouse_code', '原批次仓库不可用，请指定原料仓。');
                }
            }

            if (array_key_exists('revision', $row)) {
                $rev = trim((string) $row['revision']);
                $attributes['extra_data'] = [...($existing?->extra_data ?? []), 'revision' => $rev === '' ? null : $rev];
            }

            $oldWarehouse = $existing?->warehouse_id;
            $moving = $oldWarehouse !== null && $oldWarehouse !== $warehouse?->id;
            if ($moving) {
                $attributes['extra_data'] = $attributes['extra_data'] ?? $existing->extra_data ?? [];
                unset($attributes['extra_data']['receiving_location_id']);
            }
            if ($location) {
                $attributes['extra_data'] = [
                    ...($attributes['extra_data'] ?? $existing?->extra_data ?? []),
                    'receiving_location_id' => $location->id,
                ];
            }

            $isStopped = $existing !== null && MaterialLotStopService::isStopped($existing->id);
            $isProtected = $existing !== null && (
                in_array($existing->status, [MaterialLot::STATUS_QUARANTINE, MaterialLot::STATUS_REJECTED, MaterialLot::STATUS_EXPIRED], true)
                || $isStopped
            );

            if ($status !== null) {
                if ($isProtected && (in_array($status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true) || $status !== $existing->status)) {
                    $this->warn('status', "批次 {$lotNumber} 当前处于 {$existing->status} 或质量停用状态，ERP 同步已跳过状态覆盖。");
                    Log::warning('ERP material lot sync skipped status overwrite for protected lot', [
                        'lot_id' => $existing->id,
                        'lot_number' => $lotNumber,
                        'current_status' => $existing->status,
                        'requested_status' => $status,
                        'is_stopped' => $isStopped,
                    ]);
                } else {
                    $attributes['status'] = $status;
                }
            }

            // ReportsImportRows runs each row in a savepoint. Only successful writes
            // enter the reconciliation set, even when a later row fails validation.
            if ($existing) {
                $attributes['quantity_received'] = max((float) $existing->quantity_received, $quantity);
                $existing->fill($attributes);
                if (! $isProtected && $quantity > 0 && $existing->status === MaterialLot::STATUS_CONSUMED) {
                    $existing->status = $existing->isExpired() ? MaterialLot::STATUS_EXPIRED : MaterialLot::STATUS_RELEASED;
                }
                if ($moving) {
                    $existing->warehouseStocks()->where('warehouse_id', $oldWarehouse)
                        ->update(['quantity' => 0, 'erp_synced_at' => now()]);
                }
                $existing->save();
                $lot = $existing;
            } else {
                $lot = MaterialLot::create([
                    'lot_number' => $lotNumber,
                    'material_id' => $material->id,
                    'quantity_received' => max((float) ($row['quantity_received'] ?? 0), $quantity),
                    'received_at' => ErpTimestamp::local($row['received_at'] ?? null),
                    'status' => $status ?? MaterialLot::STATUS_RELEASED,
                    ...$attributes,
                ]);
            }
            $this->syncLotBalance($lot, $warehouse, $quantity);
            if ($moving) {
                $touched[$oldWarehouse.':'.$material->id] = [$oldWarehouse, $material->id];
            }
            if ($warehouse) {
                $touched[$warehouse->id.':'.$material->id] = [$warehouse->id, $material->id];
            }

            return $existing ? $this->updated() : $this->created();
        });

        $this->reconcileWarehouseTotals($touched);

        // Warehouse totals moved, so the global per-material quantity must follow.
        $this->reconciler->reconcileMany(array_unique(array_map(fn (array $pair) => $pair[1], $touched)));

        return $report;
    }

    /** Mirror the lot's available quantity into its per-warehouse balance. */
    private function syncLotBalance(MaterialLot $lot, ?Warehouse $warehouse, float $quantity): void
    {
        if (! $warehouse) {
            return;
        }

        WarehouseStock::query()->withCasts(['quantity' => 'decimal:4'])->updateOrCreate(
            [
                'warehouse_id' => $warehouse->id,
                'material_id' => $lot->material_id,
                'material_lot_id' => $lot->id,
                'product_type_id' => null,
            ],
            [
                'quantity' => $quantity,
                'unit_of_measure' => $lot->unit_of_measure,
                'erp_synced_at' => now(),
            ],
        );
    }

    /**
     * Re-derive each touched material's warehouse total from its lot rows, so the
     * bulk row keeps meaning "everything of this material in this warehouse".
     *
     * One grouped SUM for the whole batch instead of a query and a transaction per
     * pair: a 5000-row lot sync can touch hundreds of pairs, and paying a round
     * trip plus a transaction for each is what turns an import into a timeout.
     *
     * @param  array<string, array{0: int, 1: int}>  $pairs
     */
    private function reconcileWarehouseTotals(array $pairs): void
    {
        if ($pairs === []) {
            return;
        }

        $warehouseIds = array_unique(array_map(fn (array $pair) => $pair[0], $pairs));
        $materialIds = array_unique(array_map(fn (array $pair) => $pair[1], $pairs));

        $totals = WarehouseStock::query()
            ->selectRaw('warehouse_id, material_id, sum(quantity) as total')
            ->whereIn('warehouse_id', $warehouseIds)
            ->whereIn('material_id', $materialIds)
            ->whereNotNull('material_lot_id')
            ->groupBy('warehouse_id', 'material_id')
            ->get()
            ->keyBy(fn ($row) => $row->warehouse_id.':'.$row->material_id);

        DB::transaction(function () use ($pairs, $totals) {
            foreach ($pairs as $key => [$warehouseId, $materialId]) {
                WarehouseStock::query()->withCasts(['quantity' => 'decimal:4'])->updateOrCreate(
                    [
                        'warehouse_id' => $warehouseId,
                        'material_id' => $materialId,
                        'material_lot_id' => null,
                        'product_type_id' => null,
                    ],
                    [
                        'quantity' => round((float) ($totals[$key]->total ?? 0), 4),
                        'erp_synced_at' => now(),
                    ],
                );
            }
        });
    }

    private function resolveWarehouse(string $code): ?Warehouse
    {
        return Warehouse::where(fn ($q) => $q->where('code', $code)->orWhere('erp_code', $code))->first();
    }
}
