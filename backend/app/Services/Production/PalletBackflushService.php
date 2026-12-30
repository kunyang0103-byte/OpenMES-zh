<?php

namespace App\Services\Production;

use App\Exceptions\InsufficientStockException;
use App\Models\Batch;
use App\Models\Material;
use App\Models\Pallet;
use App\Models\StockDocument;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Services\Material\BomService;
use App\Services\Material\StockMovementService;
use App\Services\Warehouse\WarehouseStockService;
use App\Support\ModuleRegistry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Milestone (backflush) consumption: when a pallet is created, declare the
 * component consumption implied by the produced quantity (via the work order's
 * BOM) and deduct it from stock in one shot - rather than booking consumption
 * continuously through the step/allocation flow.
 *
 * It is gated by the `backflush_on_pallet_creation` system setting (off by
 * default) so it never changes existing behaviour unless explicitly enabled,
 * and it is independent of the allocation engine: each consumption is a plain
 * StockMovement (type=consume) linked to the pallet via source_type/source_id.
 */
class PalletBackflushService
{
    /** System-settings key for the configurable milestone trigger. */
    public const SETTING_KEY = 'backflush_on_pallet_creation';

    public function __construct(
        private readonly StockMovementService $stockMovements,
        private readonly BomService $bomService,
        private readonly ?WarehouseStockService $warehouseStock = null,
    ) {}

    /** Whether milestone backflush on pallet creation is enabled. */
    public function isEnabled(): bool
    {
        try {
            $row = DB::table('system_settings')->where('key', self::SETTING_KEY)->value('value');

            return (bool) json_decode($row ?? 'false', true);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Entry point from pallet creation. With an explicit produced quantity, book
     * that pallet's consumption. Without one (the packaging station sends none,
     * and a fresh pallet has qty 0), book the batch's BOM exactly once - at the
     * first pallet milestone for the batch - so a batch split across several
     * pallets is not consumed multiple times.
     *
     * @return Collection<int, StockMovement>
     */
    public function backflushForPallet(Pallet $pallet, ?float $explicitQty = null, ?User $user = null): Collection
    {
        return DB::transaction(function () use ($pallet, $explicitQty, $user) {
            if ($pallet->work_order_id) {
                WorkOrder::whereKey($pallet->work_order_id)->lockForUpdate()->first();
            }
            $batch = $pallet->batch_id ? Batch::whereKey($pallet->batch_id)->lockForUpdate()->first() : null;
            $pallet = Pallet::whereKey($pallet->id)->lockForUpdate()->firstOrFail();
            if (StockMovement::where('source_type', StockMovement::SOURCE_PALLET)->where('source_id', $pallet->id)->exists()) {
                return collect();
            }
            if ($explicitQty === null || $explicitQty <= 0) {
                if (! $batch || $batch->id !== $pallet->batch_id || $this->batchAlreadyBackflushed($batch, $pallet)) {
                    return collect();
                }
                $pallet->setRelation('batch', $batch);
            }

            return $this->backflush($pallet, $this->resolveQuantity($pallet, $explicitQty), $user);
        }, attempts: 3);
    }

    /**
     * The quantity to backflush against: the explicit produced quantity supplied
     * at pallet creation, otherwise the pallet's batch produced (then target)
     * quantity. Zero when nothing is resolvable - nothing is then consumed.
     */
    public function resolveQuantity(Pallet $pallet, ?float $explicit = null): float
    {
        if ($explicit !== null && $explicit > 0) {
            return $explicit;
        }

        $pallet->loadMissing('batch');
        $batch = $pallet->batch;
        if ($batch) {
            if ((float) $batch->produced_qty > 0) {
                return (float) $batch->produced_qty;
            }
            if ((float) $batch->target_qty > 0) {
                return (float) $batch->target_qty;
            }
        }

        return 0.0;
    }

    /**
     * Declare and book the BOM consumption implied by $quantity for $pallet:
     * one consume StockMovement per BOM component, deducting from stock and
     * linked to the pallet. Returns the booked movements (empty when there is
     * no BOM or the quantity is zero - the "pallet with no BOM consumption"
     * case). The per-unit/scrap explosion is delegated to BomService so the
     * formula stays single-sourced.
     *
     * @return Collection<int, StockMovement>
     */
    public function backflush(Pallet $pallet, float $quantity, ?User $user = null): Collection
    {
        if ($quantity <= 0) {
            return collect();
        }

        $pallet->loadMissing('workOrder');
        $rows = $this->bomService->calculateFromSnapshot($pallet->workOrder?->process_snapshot ?? [], $quantity);
        $materialIds = collect($rows)->pluck('material_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values();
        if ($materialIds->isEmpty()) {
            return collect();
        }

        return DB::transaction(function () use ($rows, $materialIds, $pallet, $user) {
            $workOrder = $pallet->work_order_id
                ? WorkOrder::query()->whereKey($pallet->work_order_id)->lockForUpdate()->first()
                : null;

            if ($workOrder) {
                if ($workOrder->consumption_mode !== null && $workOrder->consumption_mode !== 'backflush') {
                    throw ValidationException::withMessages([
                        'consumption_mode' => sprintf('工单 %s 已采用「%s」消耗模式，不能进行托盘倒冲扣料。', $workOrder->order_no, $workOrder->consumption_mode),
                    ]);
                }

                if ($workOrder->consumption_mode === null) {
                    if (StockDocument::query()
                        ->where('work_order_id', $workOrder->id)
                        ->where('type', StockDocument::TYPE_MATERIAL_ISSUE)
                        ->where('status', '<>', StockDocument::STATUS_CANCELLED)
                        ->whereNotNull('source_key')
                        ->exists()) {
                        throw ValidationException::withMessages([
                            'consumption_mode' => sprintf('工单 %s 已生成自动领料单，不能再进行托盘倒冲扣料。', $workOrder->order_no),
                        ]);
                    }

                    $workOrder->forceFill(['consumption_mode' => 'backflush'])->save();
                }
            }

            $materials = Material::whereIn('id', $materialIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $warehouse = ModuleRegistry::isModuleEnabled('warehouse')
                ? Warehouse::resolveDefault(Warehouse::KIND_RAW_MATERIAL)
                : null;
            $warehouseStockService = $this->warehouseStock ?? app(WarehouseStockService::class);
            $blocksNegative = $warehouseStockService->blocksNegativeStock();

            $warehouseBalances = collect();
            if ($warehouse) {
                foreach ($materialIds as $materialId) {
                    $warehouseBalances[$materialId] = $warehouseStockService->lockOrCreate([
                        'warehouse_id' => $warehouse->id,
                        'material_id' => $materialId,
                        'material_lot_id' => null,
                    ], $materials->get($materialId)?->unit_of_measure);
                }
            }

            $requiredByMaterial = [];
            foreach ($rows as $item) {
                $required = round((float) ($item['required_qty'] ?? 0), 4);
                $materialId = isset($item['material_id']) ? (int) $item['material_id'] : null;
                $material = $materialId ? $materials->get($materialId) : null;
                if (! $material || $required <= 0) {
                    continue;
                }
                $requiredByMaterial[$materialId] = round(($requiredByMaterial[$materialId] ?? 0.0) + $required, 4);
            }

            if ($blocksNegative) {
                foreach ($requiredByMaterial as $materialId => $requiredTotal) {
                    $material = $materials->get($materialId);
                    $globalAvail = (float) ($material->getRawOriginal('stock_quantity') ?? $material->stock_quantity ?? 0);
                    if (round($globalAvail - $requiredTotal, 4) < 0) {
                        throw new InsufficientStockException($material, $requiredTotal, max(0.0, $globalAvail));
                    }
                    if ($warehouse && $warehouseBalances->has($materialId)) {
                        $whBalance = $warehouseBalances->get($materialId);
                        $whAvail = (float) ($whBalance->getRawOriginal('quantity') ?? $whBalance->quantity ?? 0);
                        if (round($whAvail - $requiredTotal, 4) < 0) {
                            throw new InsufficientStockException($material, $requiredTotal, max(0.0, $whAvail));
                        }
                    }
                }
            }

            $movements = collect();

            foreach ($rows as $item) {
                $required = round((float) ($item['required_qty'] ?? 0), 4);
                $material = $materials->get($item['material_id'] ?? null);
                if (! $material || $required <= 0) {
                    continue;
                }

                if ($warehouse) {
                    $warehouseStockService->adjust([
                        'warehouse_id' => $warehouse->id,
                        'material_id' => $material->id,
                        'material_lot_id' => null,
                    ], -$required, $material->unit_of_measure);
                }

                $movements->push($this->stockMovements->record(
                    $material,
                    StockMovement::TYPE_CONSUME,
                    -$required,
                    $user,
                    StockMovement::SOURCE_PALLET,
                    $pallet->id,
                    'Backflush on pallet '.$pallet->pallet_no,
                    warehouseId: $warehouse?->id,
                ));
            }

            return $movements;
        });
    }

    /**
     * Has any other pallet of this batch already booked a backflush consumption?
     * Includes soft-deleted pallets: their consumption movements survive the
     * delete, so a later pallet must not rebook the batch just because an earlier
     * one was removed.
     */
    private function batchAlreadyBackflushed(Batch $batch, Pallet $current): bool
    {
        return StockMovement::where('source_type', StockMovement::SOURCE_PALLET)
            ->whereIn('source_id', $batch->pallets()->withTrashed()->whereKeyNot($current->id)->pluck('id'))
            ->exists();
    }
}
