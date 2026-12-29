<?php

namespace App\Services\Material;

use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\MaterialReclassification;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Services\Quality\MaterialHoldService;
use App\Services\Warehouse\WarehouseStockService;
use App\Support\ModuleRegistry;
use App\Support\Units\UnitNormalizer;
use Illuminate\Support\Facades\DB;

/**
 * Material reclassification (#99): move a quantity between material classes
 * (a regrade), or change a lot's status. Both produce an append-only
 * MaterialReclassification audit row; class moves also book a pair of correlated
 * stock movements, and a reject books a scrap movement. Every stock delta routes
 * through StockMovementService so the ledger stays the single source of truth.
 */
class MaterialReclassificationService
{
    public function __construct(
        protected StockMovementService $stockMovements,
        protected MaterialHoldService $holds,
    ) {}

    /**
     * Move a quantity from one material (class) to another — e.g. regrade a batch
     * of raw stock down a grade. Books TYPE_RECLASSIFY on both the source (−) and
     * the target (+), correlated by the audit row's id. If a source lot is given,
     * its available quantity is consumed too.
     *
     * @throws \DomainException|\InvalidArgumentException
     */
    public function reclassifyClass(
        Material $source,
        Material $target,
        float $qty,
        User $by,
        ?MaterialLot $sourceLot = null,
        ?string $reason = null,
    ): MaterialReclassification {
        $qty = round($qty, 4);
        if ($qty <= 0) {
            throw new \InvalidArgumentException('Reclassification quantity must be positive.');
        }
        if ($source->id === $target->id) {
            throw new \DomainException('Source and target material must differ.');
        }
        if (filled($source->unit_of_measure)
            && filled($target->unit_of_measure)
            && ! UnitNormalizer::forCurrentTenant()->same($source->unit_of_measure, $target->unit_of_measure)) {
            throw new \DomainException(sprintf(
                '源物料 %s（%s）与目标物料 %s（%s）计量单位不一致，不能直接转级。',
                $source->code,
                $source->unit_of_measure,
                $target->code,
                $target->unit_of_measure
            ));
        }

        return DB::transaction(function () use ($source, $target, $qty, $by, $sourceLot, $reason) {
            $materials = Material::whereIn('id', [$source->id, $target->id])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            if ($materials->count() !== 2 || $materials->first()->tenant_id !== $materials->last()->tenant_id) {
                throw new \DomainException('转级物料不存在或不属于同一组织。');
            }
            $lockedSource = $materials->get($source->id);
            $lockedTarget = $materials->get($target->id);

            $lockedLot = null;
            if ($sourceLot) {
                $lockedLot = MaterialLot::whereKey($sourceLot->id)->lockForUpdate()->firstOrFail();
                if ($lockedLot->material_id !== $lockedSource->id) {
                    throw new \DomainException('The lot does not belong to the source material.');
                }
                if ($qty > (float) ($lockedLot->getRawOriginal('quantity_available') ?? $lockedLot->quantity_available) + 1e-9) {
                    throw new \InvalidArgumentException('Reclassification quantity exceeds the lot available quantity.');
                }
            }

            $warehouseStockService = app(WarehouseStockService::class);
            $warehouseId = null;
            if (ModuleRegistry::isModuleEnabled('warehouse')) {
                $warehouseId = $lockedLot?->warehouse_id ?? $this->bulkWarehouse($lockedSource, $qty);
                if ($lockedLot && ! $lockedLot->warehouse_id && $warehouseId) {
                    throw new \DomainException('来源批次尚未指定仓库，请先核对仓存。');
                }
            }

            if ($warehouseStockService->blocksNegativeStock()) {
                $sourceStock = (float) ($lockedSource->getRawOriginal('stock_quantity') ?? $lockedSource->stock_quantity ?? 0);
                if (round($sourceStock - $qty, 4) < 0) {
                    throw new \DomainException('源物料可用库存不足，不能执行转级。');
                }
                if ($warehouseId && $lockedLot) {
                    $lotBalance = $warehouseStockService->lockOrCreate([
                        'warehouse_id' => $lockedLot->warehouse_id,
                        'material_id' => $lockedSource->id,
                        'material_lot_id' => $lockedLot->id,
                    ], $lockedSource->unit_of_measure);
                    $bulkBalance = $warehouseStockService->lockOrCreate([
                        'warehouse_id' => $lockedLot->warehouse_id,
                        'material_id' => $lockedSource->id,
                        'material_lot_id' => null,
                    ], $lockedSource->unit_of_measure);
                    $lotQty = (float) ($lotBalance->getRawOriginal('quantity') ?? $lotBalance->quantity ?? 0);
                    $bulkQty = (float) ($bulkBalance->getRawOriginal('quantity') ?? $bulkBalance->quantity ?? 0);
                    if (round($lotQty - $qty, 4) < 0 || round($bulkQty - $qty, 4) < 0) {
                        throw new \DomainException('仓库或批次库位库存不足，不能执行转级。');
                    }
                }
            }

            $record = MaterialReclassification::create([
                'type' => MaterialReclassification::TYPE_CLASS,
                'source_material_id' => $lockedSource->id,
                'target_material_id' => $lockedTarget->id,
                'source_lot_id' => $lockedLot?->id,
                'quantity' => $qty,
                'reason' => $reason,
                'performed_by' => $by->id,
                'performed_at' => now(),
            ]);

            $note = $reason ?? 'Reclassified '.$lockedSource->code.' → '.$lockedTarget->code;

            if ($warehouseId) {
                if ($lockedLot) {
                    $warehouseStockService->adjust([
                        'warehouse_id' => $warehouseId,
                        'material_id' => $lockedSource->id,
                        'material_lot_id' => $lockedLot->id,
                    ], -$qty, $lockedSource->unit_of_measure);
                }
                $warehouseStockService->adjust([
                    'warehouse_id' => $warehouseId,
                    'material_id' => $lockedSource->id,
                    'material_lot_id' => null,
                ], -$qty, $lockedSource->unit_of_measure);
                $warehouseStockService->adjust([
                    'warehouse_id' => $warehouseId,
                    'material_id' => $lockedTarget->id,
                    'material_lot_id' => null,
                ], $qty, $lockedTarget->unit_of_measure);
            }

            $this->stockMovements->record(
                $lockedSource,
                StockMovement::TYPE_RECLASSIFY,
                -$qty,
                user: $by,
                sourceType: StockMovement::SOURCE_RECLASSIFICATION,
                sourceId: $record->id,
                reason: $note,
                warehouseId: $warehouseId,
            );
            $this->stockMovements->record(
                $lockedTarget,
                StockMovement::TYPE_RECLASSIFY,
                $qty,
                user: $by,
                sourceType: StockMovement::SOURCE_RECLASSIFICATION,
                sourceId: $record->id,
                reason: $note,
                warehouseId: $warehouseId,
            );

            if ($lockedLot) {
                $lockedLot->consume($qty); // decrements available; flips to CONSUMED when empty
            }

            return $record->fresh();
        });
    }

    /** Without a lot, only unassigned stock in one unambiguous store can move. */
    private function bulkWarehouse(Material $source, float $qty): ?int
    {
        $balances = WarehouseStock::query()->withCasts(['quantity' => 'decimal:4'])
            ->where('material_id', $source->id)->where('tenant_id', $source->tenant_id)
            ->orderBy('warehouse_id')->orderBy('id')->lockForUpdate()->get();
        if ($balances->isEmpty()) {
            return null;
        }
        $bulk = $balances->whereNull('material_lot_id')->filter(fn ($row) => (float) $row->quantity > 0);
        if ($bulk->count() !== 1) {
            throw new \DomainException('无法唯一确定转级来源仓库，请指定来源批次。');
        }
        $row = $bulk->first();
        $assigned = $balances->where('warehouse_id', $row->warehouse_id)->whereNotNull('material_lot_id')
            ->sum(fn ($lot) => max(0, (float) $lot->quantity));
        if (round((float) $row->quantity - $assigned - $qty, 4) < 0
            || ! $row->warehouse()->active()->forIssuableMaterials()->exists()) {
            throw new \DomainException('可转级的非批次仓存不足或仓库不可用，请指定来源批次。');
        }

        return $row->warehouse_id;
    }

    /**
     * Change a lot's status. released↔quarantine reuse the manual hold/release
     * path (no stock delta). A move to `rejected` scraps the lot's remaining
     * available quantity out of stock and zeroes it.
     *
     * @throws \DomainException|\InvalidArgumentException
     */
    public function reclassifyStatus(
        MaterialLot $lot,
        string $toStatus,
        User $by,
        ?string $reason = null,
    ): MaterialReclassification {
        if (! in_array($toStatus, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_QUARANTINE, MaterialLot::STATUS_REJECTED], true)) {
            throw new \InvalidArgumentException("Unsupported target status: {$toStatus}.");
        }

        return DB::transaction(function () use ($lot, $toStatus, $by, $reason) {
            // Lock and re-read so two concurrent rejects can't both scrap the same
            // available quantity and double-decrement stock.
            $lot = MaterialLot::query()->lockForUpdate()->findOrFail($lot->getKey());
            $fromStatus = $lot->status;

            // Create the audit row first so the reject scrap movement can point at it.
            $record = MaterialReclassification::create([
                'type' => MaterialReclassification::TYPE_STATUS,
                'source_material_id' => $lot->material_id,
                'source_lot_id' => $lot->id,
                'from_status' => $fromStatus,
                'to_status' => $toStatus,
                'reason' => $reason,
                'performed_by' => $by->id,
                'performed_at' => now(),
            ]);

            switch ($toStatus) {
                case MaterialLot::STATUS_QUARANTINE:
                    $this->holds->hold($lot, $reason ?? '', $by);
                    break;

                case MaterialLot::STATUS_RELEASED:
                    $this->holds->release($lot, $by);
                    break;

                case MaterialLot::STATUS_REJECTED:
                    if (in_array($lot->status, [MaterialLot::STATUS_CONSUMED, MaterialLot::STATUS_REJECTED], true)) {
                        throw new \DomainException("Cannot reject a {$lot->status} lot.");
                    }
                    $remaining = round((float) ($lot->getRawOriginal('quantity_available') ?? $lot->quantity_available), 4);
                    if ($remaining > 0 && $lot->material) {
                        $syncWarehouse = $lot->warehouse_id !== null && ModuleRegistry::isModuleEnabled('warehouse');
                        if ($syncWarehouse) {
                            $warehouseStockService = app(WarehouseStockService::class);
                            $warehouseStockService->adjust([
                                'warehouse_id' => $lot->warehouse_id,
                                'material_id' => $lot->material->id,
                                'material_lot_id' => $lot->id,
                            ], -$remaining, $lot->material->unit_of_measure);
                            $warehouseStockService->adjust([
                                'warehouse_id' => $lot->warehouse_id,
                                'material_id' => $lot->material->id,
                                'material_lot_id' => null,
                            ], -$remaining, $lot->material->unit_of_measure);
                        }
                        $this->stockMovements->record(
                            $lot->material,
                            StockMovement::TYPE_SCRAP,
                            -$remaining,
                            user: $by,
                            sourceType: StockMovement::SOURCE_RECLASSIFICATION,
                            sourceId: $record->id,
                            reason: $reason ?? 'Lot '.$lot->lot_number.' rejected — scrapped from stock',
                            warehouseId: $syncWarehouse ? $lot->warehouse_id : null,
                        );
                    }
                    $lot->update([
                        'status' => MaterialLot::STATUS_REJECTED,
                        'quantity_available' => 0,
                    ]);
                    break;
            }

            return $record->fresh();
        });
    }
}
