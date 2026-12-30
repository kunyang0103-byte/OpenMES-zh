<?php

namespace App\Services\Material;

use App\Exceptions\InsufficientStockException;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\BatchStepLotConsumption;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\StockDocument;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Support\StockMovementReason;
use App\Sync\CollectionBroadcaster;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MaterialAllocationService
{
    public function __construct(
        protected StockMovementService $stockMovements,
        protected LotPickingService $lotPicking,
        protected ConsumptionLocationService $consumptionLocation,
    ) {}

    /**
     * @param  array<int, array<int, array{material_lot_id: int|string, picked_qty: int|float|string}>>  $picksByMaterial
     *                                                                                                                     Operator-chosen lot picks keyed by material id (WO-time override).
     * @param  int|null  $attributeStepId  Step to attribute these allocations to for
     *                                     genealogy (sets batch_step_id without changing the stock-movement source).
     */
    public function allocateForBatch(Batch $batch, User $user, array $picksByMaterial = [], ?int $attributeStepId = null): Collection
    {
        return $this->allocateMatching(
            $batch,
            $user,
            fn ($bom) => $this->isStartItem($bom),
            picksByMaterial: $picksByMaterial,
            attributeStepId: $attributeStepId,
        );
    }

    /**
     * @param  array<int, array<int, array{material_lot_id: int|string, picked_qty: int|float|string}>>  $picksByMaterial
     */
    public function allocateForStep(BatchStep $step, User $user, array $picksByMaterial = []): Collection
    {
        $batch = $step->batch;
        $stepNumber = $step->step_number;

        return $this->allocateMatching(
            $batch,
            $user,
            fn ($bom) => $this->isDuringItem($bom) && (int) ($bom['step_number'] ?? 0) === $stepNumber,
            stepId: $step->id,
            picksByMaterial: $picksByMaterial,
        );
    }

    /**
     * @param  array<int, array<int, array{material_lot_id: int|string, picked_qty: int|float|string}>>  $picksByMaterial
     */
    public function allocateForBatchEnd(Batch $batch, User $user, array $picksByMaterial = [], ?int $attributeStepId = null): Collection
    {
        return $this->allocateMatching(
            $batch,
            $user,
            fn ($bom) => $this->isEndItem($bom),
            picksByMaterial: $picksByMaterial,
            attributeStepId: $attributeStepId,
        );
    }

    public function previewForBatch(Batch $batch): array
    {
        return $this->previewBom(
            $batch->workOrder->process_snapshot['bom'] ?? [],
            (float) $batch->target_qty,
        );
    }

    /**
     * The same component check one level up: can this work order's planned
     * quantity be covered at all?
     *
     * Asked while the order is still only scheduled — before any batch exists —
     * so the planner and the order screen can flag a shortage rather than
     * letting it surface when an operator tries to start.
     *
     * A subassembly is a BOM line like any other here: the snapshot is read as
     * written, so "not enough pleat packs" is reported as such rather than
     * being resolved into the media it would be made from.
     */
    public function previewForWorkOrder(WorkOrder $workOrder): array
    {
        return $this->previewBom(
            $workOrder->process_snapshot['bom'] ?? [],
            (float) $workOrder->planned_qty,
        );
    }

    /**
     * Which of these work orders current stock cannot cover, and by what.
     *
     * Every material across every snapshot is loaded in one pass, so a planner
     * board can be flagged without a query per tile. By default each order is
     * measured on its own against on-hand — orders are not netted against each
     * other, so this answers "could this one run today", not "can the whole week".
     *
     * With `$netted`, orders are taken in the given sequence and each covered
     * order consumes the stock it needs before the next is measured — the
     * question a scheduler asks ("can all of these run, in this order?"). An
     * order that is short consumes nothing: it will not run, so it does not
     * take stock from the orders behind it.
     *
     * @param  Collection<int, WorkOrder>  $workOrders
     * @return array<int, list<array<string, mixed>>> short lines keyed by work
     *                                                order id; covered orders are absent
     */
    public function shortagesForWorkOrders(Collection $workOrders, bool $netted = false): array
    {
        $consumed = []; // material id => quantity taken by earlier covered orders (netted mode)
        $workOrders = $workOrders->reject(fn ($order) => in_array($order->status, ['DONE', 'CANCELLED', 'REJECTED'], true));
        $boms = [];
        $ids = [];
        $codes = [];

        foreach ($workOrders as $workOrder) {
            $bom = $workOrder->process_snapshot['bom'] ?? [];
            if (empty($bom)) {
                continue;
            }

            $boms[$workOrder->id] = $bom;

            foreach ($bom as $bomItem) {
                if (! empty($bomItem['material_id'])) {
                    $ids[] = $bomItem['material_id'];
                } elseif (! empty($bomItem['material_code'])) {
                    $codes[] = $bomItem['material_code'];
                }
            }
        }

        if ($boms === []) {
            return [];
        }

        $columns = ['id', 'code', 'name', 'unit_of_measure', 'stock_quantity', 'reserved_quantity'];
        $byId = Material::whereIntegerInRaw('id', array_unique($ids))->get($columns)->keyBy('id');
        $byCode = collect(array_unique($codes))->chunk(500)
            ->flatMap(fn ($chunk) => Material::whereIn('code', $chunk)->get($columns))->keyBy('code');

        $covered = [];
        foreach (array_chunk(array_keys($boms), 500) as $orderIds) {
            $allocations = MaterialAllocation::whereIn('work_order_id', $orderIds)
                ->where('status', '!=', MaterialAllocation::STATUS_RETURNED)
                ->whereHas('batch', fn ($query) => $query->where('status', '!=', 'CANCELLED'))
                ->groupBy('work_order_id', 'material_id')
                ->selectRaw('work_order_id, material_id, SUM(CASE WHEN allocated_qty > COALESCE(returned_qty, 0)
                    THEN allocated_qty - COALESCE(returned_qty, 0) ELSE 0 END) AS covered_qty')
                ->toBase()->get();
            foreach ($allocations as $allocation) {
                $covered[$allocation->work_order_id][$allocation->material_id] = (float) $allocation->covered_qty;
            }
        }
        $out = [];

        foreach ($workOrders as $workOrder) {
            $bom = $boms[$workOrder->id] ?? null;
            if (! $bom) {
                continue;
            }

            $short = [];
            $takes = [];
            $remainingCovered = $covered[$workOrder->id] ?? [];

            $requirements = [];
            foreach ($bom as $bomItem) {
                $material = ! empty($bomItem['material_id'])
                    ? $byId->get($bomItem['material_id'])
                    : null;
                if (! $material && ! empty($bomItem['material_code'])) {
                    $material = $byCode->get($bomItem['material_code']);
                }

                $key = $material ? 'id:'.$material->id : 'missing:'.($bomItem['material_id'] ?? $bomItem['material_code'] ?? json_encode($bomItem));
                $requirements[$key] ??= ['material' => $material, 'item' => $bomItem, 'quantity' => 0.0];
                $requirements[$key]['quantity'] += $this->calculateRequiredQty($bomItem, (float) $workOrder->planned_qty);
            }

            foreach ($requirements as $requirement) {
                $material = $requirement['material'];
                $bomItem = $requirement['item'];
                $required = max(0, $requirement['quantity'] - ($remainingCovered[$material?->id] ?? 0));
                if ($required <= 0) {
                    continue;
                }
                // Keep the signed accounting balance; operators need usable stock.
                $available = max(0, (float) ($material?->available_quantity ?? 0) - ($material ? ($consumed[$material->id] ?? 0) : 0));

                if ($material && $available >= $required) {
                    $takes[$material->id] = ($takes[$material->id] ?? 0) + $required;

                    continue;
                }

                $short[] = [
                    'material_code' => $bomItem['material_code'] ?? $material?->code,
                    'material_name' => $bomItem['material_name'] ?? $material?->name,
                    'unit_of_measure' => $bomItem['unit_of_measure'] ?? $material?->unit_of_measure,
                    'required_qty' => round($required, 4),
                    'available_qty' => round($available, 4),
                    'missing_qty' => round(max(0, $required - $available), 4),
                    'material_exists' => $material !== null,
                    // Available is on-hand minus what running batches have already
                    // taken, so a full store can still read as zero available.
                    // Carry both halves: without them the shortage looks like the
                    // system losing stock rather than stock being spoken for.
                    'on_hand_qty' => $material?->on_hand_quantity ?? 0.0,
                    'reserved_qty' => round((float) ($material?->reserved_quantity ?? 0), 4),
                ];
            }

            if ($short !== []) {
                $out[$workOrder->id] = $short;
            } elseif ($netted) {
                foreach ($takes as $materialId => $qty) {
                    $consumed[$materialId] = ($consumed[$materialId] ?? 0) + $qty;
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $bom
     */
    private function previewBom(array $bom, float $quantity): array
    {
        $preview = [];

        // Bulk load materials referenced by the BOM to avoid N+1. The
        // preview is read-only, so we deliberately skip lockForUpdate
        // (also: locking outside a transaction is a no-op on Postgres
        // and only adds noise/contention on SQLite).
        $materialIds = [];
        $materialCodes = [];
        foreach ($bom as $bomItem) {
            if (! empty($bomItem['material_id'])) {
                $materialIds[] = $bomItem['material_id'];
            } elseif (! empty($bomItem['material_code'])) {
                $materialCodes[] = $bomItem['material_code'];
            }
        }

        $materialsById = ! empty($materialIds)
            ? Material::whereIn('id', array_unique($materialIds))->get()->keyBy('id')
            : collect();
        $materialsByCode = ! empty($materialCodes)
            ? Material::whereIn('code', array_unique($materialCodes))->get()->keyBy('code')
            : collect();

        foreach ($bom as $bomItem) {
            $material = null;
            if (! empty($bomItem['material_id'])) {
                $material = $materialsById->get($bomItem['material_id']);
            }
            if (! $material && ! empty($bomItem['material_code'])) {
                $material = $materialsByCode->get($bomItem['material_code']);
            }
            $requiredQty = $this->calculateRequiredQty($bomItem, $quantity);
            $available = $material?->available_quantity ?? 0;

            $preview[] = [
                'material_name' => $bomItem['material_name'] ?? $material?->name,
                'material_code' => $bomItem['material_code'] ?? $material?->code,
                'unit_of_measure' => $bomItem['unit_of_measure'] ?? $material?->unit_of_measure,
                'required_qty' => $requiredQty,
                // Available = on-hand minus what running batches have taken.
                'available_qty' => $available,
                'on_hand_qty' => $material?->on_hand_quantity ?? 0.0,
                'reserved_qty' => (float) ($material?->reserved_quantity ?? 0),
                'sufficient' => $material ? $available >= $requiredQty : false,
                'material_exists' => $material !== null,
                'consumed_at' => $bomItem['consumed_at'] ?? 'start',
                'step_number' => $bomItem['step_number'] ?? null,
                'estimated_cost' => $material?->unit_price
                    ? round((float) $material->unit_price * $requiredQty, 2)
                    : null,
                'currency' => $material?->price_currency,
            ];
        }

        return $preview;
    }

    /**
     * Build the WO-time lot-picking proposal for starting a given step: per
     * lot-tracked material that this step start would allocate, the required
     * quantity, the system's proposed lot split, and the candidate lots. Returns
     * an empty array when lot tracking is off or nothing needs picking - the UI
     * then skips the modal and starts the step directly. Read-only.
     *
     * @return array<int, array{material_id: int, material_name: ?string, material_code: ?string, unit_of_measure: ?string, required_qty: float, strategy: string, proposed: array, candidates: array}>
     */
    public function pickPreviewForStep(BatchStep $step): array
    {
        if (! $this->lotPicking->isLotTrackingEnabled()) {
            return [];
        }

        $batch = $step->batch;
        $bom = $batch->workOrder->process_snapshot['bom'] ?? [];
        if (empty($bom)) {
            return [];
        }

        // Start-items only allocate on the first start (batch still PENDING),
        // mirroring BatchService::startStep's $wasPending gate.
        $batchPending = $batch->status === Batch::STATUS_PENDING;
        $stepNumber = $step->step_number;

        $out = [];
        foreach ($bom as $bomItem) {
            $isStart = $this->isStartItem($bomItem) && $batchPending;
            $isDuringThisStep = $this->isDuringItem($bomItem)
                && (int) ($bomItem['step_number'] ?? 0) === $stepNumber;

            if (! $isStart && ! $isDuringThisStep) {
                continue;
            }

            $material = $this->resolveMaterialReadonly($bomItem);
            if (! $material) {
                continue;
            }

            // Phase 1: lots/batches only - serial-tracked materials are handled elsewhere.
            if (($bomItem['tracking_type'] ?? $material->tracking_type) === 'serial') {
                continue;
            }

            // Skip materials already allocated for this batch (mirror allocateMatching's guard).
            $alreadyAllocated = MaterialAllocation::where('batch_id', $batch->id)
                ->where('material_id', $material->id)
                ->exists();
            if ($alreadyAllocated) {
                continue;
            }

            $requiredQty = $this->calculateRequiredQty($bomItem, (float) $batch->target_qty);
            $proposal = $this->lotPicking->proposePicks($material, $requiredQty);

            $out[] = [
                'material_id' => $material->id,
                'material_name' => $bomItem['material_name'] ?? $material->name,
                'material_code' => $bomItem['material_code'] ?? $material->code,
                'unit_of_measure' => $bomItem['unit_of_measure'] ?? $material->unit_of_measure,
                'required_qty' => $requiredQty,
                'strategy' => $proposal['strategy'],
                'proposed' => $proposal['proposed'],
                'candidates' => $proposal['candidates'],
            ];
        }

        return $out;
    }

    /**
     * Mark allocations as consumed when batch is completed. Reads each
     * allocation's consumed_qty (set by recordConsumption) and falls back
     * to allocated_qty for any rows where the operator did not record an
     * explicit number. Also releases the reservation and applies any
     * leftover difference (returned + scrap) back to stock.
     */
    public function consumeForBatch(Batch $batch): void
    {
        DB::transaction(function () use ($batch) {
            $allocations = MaterialAllocation::where('batch_id', $batch->id)
                ->where('status', MaterialAllocation::STATUS_ALLOCATED)
                ->orderBy('id')->lockForUpdate()->get();
            $this->lockMaterials($batch->workOrder?->process_snapshot['bom'] ?? [], $allocations->pluck('material_id')->all());
            $allocations->load(['material', 'lotPicks']);

            foreach ($allocations as $allocation) {
                // Bridge the picked lots into the ISA-95 genealogy table so
                // forward/backward traceability reflects what was actually
                // consumed. consumeForBatch runs once per batch (allocations
                // flip to CONSUMED), so this never double-writes.
                $this->writeGenealogy($allocation);

                // Use the operator-declared quantity when consumption was recorded —
                // including an explicit zero (nothing used, return everything). Only
                // fall back to the planned quantity when nothing was ever declared.
                $actualConsumed = $allocation->consumption_recorded
                    ? (float) $allocation->consumed_qty
                    : (float) $allocation->allocated_qty;

                $leftoverToReturn = round($this->chargedQuantity($allocation) - $actualConsumed - (float) $allocation->scrap_qty, 4);

                $this->releaseReservation($allocation->material, (float) $allocation->allocated_qty);

                if ($leftoverToReturn != 0 && $allocation->material) {
                    $this->stockMovements->record(
                        $allocation->material,
                        $leftoverToReturn > 0 ? StockMovement::TYPE_RETURN : StockMovement::TYPE_CONSUME,
                        $leftoverToReturn,
                        sourceType: StockMovement::SOURCE_BATCH,
                        sourceId: $batch->id,
                        reason: $leftoverToReturn > 0
                            ? StockMovementReason::make('Batch #:batch completed — leftover returned to stock', ['batch' => $batch->id])
                            : '批次完工补扣超耗',
                    );
                }

                if ((float) $allocation->scrap_qty > 0 && $allocation->material) {
                    $this->stockMovements->record(
                        $allocation->material,
                        StockMovement::TYPE_SCRAP,
                        0, // scrap is a status change, not a stock delta — already left stock at allocation time
                        sourceType: StockMovement::SOURCE_BATCH,
                        sourceId: $batch->id,
                        reason: StockMovementReason::make('Batch #:batch scrap qty recorded', ['batch' => $batch->id]),
                    );
                }

                // Finalise the location balance against the quantity that actually
                // stands. Deducts only the part not already booked by the operator's
                // own entries, so a batch whose consumption was recorded step by step
                // is not deducted twice. Scrap counts: it physically left the store
                // too — only the leftover being returned above stayed behind.
                $this->consumptionLocation->deduct(
                    $allocation,
                    $actualConsumed + (float) $allocation->scrap_qty,
                );

                $allocation->update([
                    'status' => MaterialAllocation::STATUS_CONSUMED,
                    'consumed_qty' => $actualConsumed,
                    'consumed_at' => now(),
                    // Snapshot the price so historical cost reports stay stable.
                    'unit_price_snapshot' => $actualConsumed > 0 ? $allocation->material?->unit_price : null,
                    'price_currency_snapshot' => $actualConsumed > 0 ? $allocation->material?->price_currency : null,
                ]);
            }
        }, attempts: 3);
    }

    public function returnForBatch(Batch $batch): void
    {
        DB::transaction(function () use ($batch) {
            $allocations = MaterialAllocation::where('batch_id', $batch->id)
                ->where('status', MaterialAllocation::STATUS_ALLOCATED)
                ->lockForUpdate()
                ->with('material')
                ->get();

            foreach ($allocations as $allocation) {
                if ($allocation->material) {
                    $this->stockMovements->record(
                        $allocation->material,
                        StockMovement::TYPE_RETURN,
                        $this->chargedQuantity($allocation),
                        sourceType: StockMovement::SOURCE_BATCH,
                        sourceId: $allocation->batch_id,
                        reason: StockMovementReason::make('Batch #:batch cancelled — return to stock', ['batch' => $allocation->batch_id]),
                    );
                    $this->releaseReservation($allocation->material, (float) $allocation->allocated_qty);
                }

                // Give back anything already taken off the location: a cancelled batch
                // consumed nothing, so a location that was debited by an operator's
                // entry must be made whole again.
                $this->consumptionLocation->reverse($allocation);

                // Lot tracking: return picked qty back to each lot.
                $this->lotPicking->returnPicksForAllocation($allocation);

                $allocation->update([
                    'status' => MaterialAllocation::STATUS_RETURNED,
                    'returned_qty' => round((float) $allocation->returned_qty + $this->chargedQuantity($allocation), 4),
                ]);
            }
        });
    }

    /** The reservation is charged once. Only actual usage above it costs additional stock. */
    private function chargedQuantity(MaterialAllocation $allocation): float
    {
        return max((float) $allocation->allocated_qty, $allocation->consumption_recorded
            ? round((float) $allocation->consumed_qty + (float) $allocation->scrap_qty, 4) : 0.0);
    }

    /**
     * Record actual consumed quantity for a single allocation. Operator
     * calls this from the post-step UI. Optionally records scrap.
     */
    public function recordConsumption(
        MaterialAllocation $allocation,
        float $actualConsumed,
        float $scrap = 0,
        ?string $notes = null,
    ): MaterialAllocation {
        if ($actualConsumed < 0 || $scrap < 0) {
            throw new \InvalidArgumentException('Consumed and scrap quantities must be non-negative.');
        }

        $actualConsumed = round($actualConsumed, 4);
        $scrap = round($scrap, 4);

        return DB::transaction(function () use ($allocation, $actualConsumed, $scrap) {
            $allocation = MaterialAllocation::whereKey($allocation->id)->lockForUpdate()->firstOrFail();
            if ($allocation->status !== MaterialAllocation::STATUS_ALLOCATED) {
                throw new \DomainException('只能登记仍在分配中的物料消耗。');
            }
            $charge = max((float) $allocation->allocated_qty, round($actualConsumed + $scrap, 4));
            $delta = round($charge - $this->chargedQuantity($allocation), 4);
            if ($delta != 0) {
                $material = Material::whereKey($allocation->material_id)->lockForUpdate()->firstOrFail();
                if ($delta > 0 && $this->blockNegativeStockEnabled() && round((float) $material->getRawOriginal('stock_quantity') - $delta, 4) < 0) {
                    throw new \DomainException('物料库存不足，不能登记超耗。');
                }
                $this->stockMovements->record(
                    $material, $delta > 0 ? StockMovement::TYPE_CONSUME : StockMovement::TYPE_RETURN, -$delta,
                    sourceType: StockMovement::SOURCE_BATCH, sourceId: $allocation->batch_id,
                    reason: $delta > 0 ? '批次超耗补扣' : '批次超耗更正退回',
                );
            }
            $allocation->update([
                'consumed_qty' => $actualConsumed,
                'consumption_recorded' => true,
                'scrap_qty' => $scrap,
                // Snapshot the price so historical cost reports stay stable.
                'unit_price_snapshot' => $actualConsumed > 0 ? $allocation->material?->unit_price : null,
                'price_currency_snapshot' => $actualConsumed > 0 ? $allocation->material?->price_currency : null,
            ]);

            // Take it off the location it came from — consumed plus scrap, since both
            // physically left the store. Same transaction as the quantity itself, so a
            // refused deduction (location short, plant blocks negatives) leaves no
            // consumed_qty claiming material that never moved.
            $this->consumptionLocation->deduct($allocation->fresh(), $actualConsumed + $scrap);

            return $allocation->fresh();
        });
    }

    /**
     * Mid-batch material adjustment (e.g. "operator added 5kg extra").
     * Decrements stock + reserved by the delta and bumps allocated_qty.
     */
    public function adjustAllocation(
        MaterialAllocation $allocation,
        float $deltaQty,
        User $user,
        ?string $reason = null,
    ): MaterialAllocation {
        $deltaQty = round($deltaQty, 4);

        return DB::transaction(function () use ($allocation, $deltaQty, $user, $reason) {
            $allocation = MaterialAllocation::whereKey($allocation->id)->lockForUpdate()->firstOrFail();
            if ($allocation->status !== MaterialAllocation::STATUS_ALLOCATED) {
                throw new \DomainException('只能调整仍在分配中的物料。');
            }
            if ($deltaQty === 0.0) {
                return $allocation;
            }
            $newAllocated = round((float) $allocation->allocated_qty + $deltaQty, 4);
            $used = round((float) $allocation->consumed_qty + (float) $allocation->scrap_qty, 4);
            if ($newAllocated < 0 || ($deltaQty < 0 && $newAllocated < $used)) {
                throw new \InvalidArgumentException('调整后分配量不能低于已消耗及报废数量。');
            }
            $chargeDelta = round(max($newAllocated, $used) - $this->chargedQuantity($allocation), 4);
            $material = Material::whereKey($allocation->material_id)->lockForUpdate()->first();
            if (! $material) {
                throw new \DomainException('分配记录缺少关联物料。');
            }
            $available = (float) $material->getRawOriginal('stock_quantity');
            if ($chargeDelta > 0 && $this->blockNegativeStockEnabled() && round($available - $chargeDelta, 4) < 0) {
                throw new InsufficientStockException($material, $chargeDelta, max(0.0, $available));
            }

            $this->stockMovements->record(
                $material,
                StockMovement::TYPE_ADJUSTMENT,
                -$chargeDelta,
                user: $user,
                sourceType: StockMovement::SOURCE_BATCH,
                sourceId: $allocation->batch_id,
                reason: $reason ?? StockMovementReason::make('Adjustment on batch #:batch', ['batch' => $allocation->batch_id]),
            );

            if ($deltaQty > 0) {
                $material->increment('reserved_quantity', $deltaQty);
            } else {
                $material->decrement('reserved_quantity', abs($deltaQty));
            }
            CollectionBroadcaster::flush($material); // increment/decrement bypass model events

            $allocation->update([
                'allocated_qty' => $newAllocated,
                'adjustment_qty' => (float) $allocation->adjustment_qty + $deltaQty,
            ]);

            return $allocation->fresh();
        }, attempts: 3);
    }

    /**
     * Return a leftover quantity from an in-flight allocation to stock (#99) —
     * e.g. the operator over-issued and hands the surplus back before the batch
     * completes. Books TYPE_RETURN, releases the reservation and restores the
     * picked lots for the returned quantity.
     *
     * Crucially it DECREMENTS allocated_qty by the returned amount so the
     * completion reconciler (consumeForBatch: leftover = allocated − consumed −
     * scrap) never returns the same quantity a second time.
     *
     * @throws \DomainException|\InvalidArgumentException
     */
    public function returnQuantity(
        MaterialAllocation $allocation,
        float $qty,
        User $user,
        ?string $reason = null,
    ): MaterialAllocation {
        if ($qty <= 0) {
            throw new \InvalidArgumentException('Return quantity must be positive.');
        }

        return DB::transaction(function () use ($allocation, $qty, $user, $reason) {
            // Lock and re-read inside the transaction so two concurrent returns can't
            // both validate the same returnable quantity and over-return.
            $allocation = MaterialAllocation::query()->lockForUpdate()->findOrFail($allocation->getKey());

            if ($allocation->status !== MaterialAllocation::STATUS_ALLOCATED) {
                throw new \DomainException('Can only return material from an `allocated` allocation.');
            }

            $returnable = (float) $allocation->allocated_qty
                - (float) $allocation->consumed_qty
                - (float) $allocation->scrap_qty;
            if ($qty > $returnable + 1e-9) {
                throw new \InvalidArgumentException('Return quantity exceeds the unconsumed allocated quantity.');
            }

            $material = $allocation->material;

            if (! $material) {
                throw new \DomainException('Allocation has no associated material.');
            }

            $this->stockMovements->record(
                $material,
                StockMovement::TYPE_RETURN,
                $qty,
                user: $user,
                sourceType: StockMovement::SOURCE_BATCH,
                sourceId: $allocation->batch_id,
                reason: $reason ?? StockMovementReason::make('Batch #:batch — unused material returned to stock', ['batch' => $allocation->batch_id]),
            );

            $this->releaseReservation($material, $qty);

            // Lot tracking: hand the returned quantity back to the picked lots.
            $this->lotPicking->returnPartialForAllocation($allocation, $qty);

            $allocation->update([
                // Shrink the allocation so consumeForBatch's leftover calc excludes what we just returned.
                'allocated_qty' => (float) $allocation->allocated_qty - $qty,
                'returned_qty' => (float) $allocation->returned_qty + $qty,
            ]);

            return $allocation->fresh();
        });
    }

    // ── internals ─────────────────────────────────────────────────────────────

    /**
     * @param  array<int, array<int, array{material_lot_id: int|string, picked_qty: int|float|string}>>  $picksByMaterial
     * @param  int|null  $stepId  Drives the stock-movement source (during-items) and batch_step_id.
     * @param  int|null  $attributeStepId  Sets batch_step_id only (start/end-items), leaving the
     *                                     stock-movement source as the batch - keeps genealogy attributable without changing accounting.
     */
    private function allocateMatching(
        Batch $batch,
        User $user,
        \Closure $filter,
        ?int $stepId = null,
        array $picksByMaterial = [],
        ?int $attributeStepId = null,
    ): Collection {
        Execution::require(! $batch->workOrder->execution_release_id, '受控工单须扫码发料和签收。');
        $bom = $batch->workOrder->process_snapshot['bom'] ?? [];

        if (empty($bom)) {
            return collect();
        }

        $blockNegative = $this->blockNegativeStockEnabled();
        $genealogyStepId = $stepId ?? $attributeStepId;

        return DB::transaction(function () use ($batch, $user, $bom, $filter, $stepId, $genealogyStepId, $picksByMaterial, $blockNegative) {
            $workOrder = $batch->work_order_id
                ? WorkOrder::query()->whereKey($batch->work_order_id)->lockForUpdate()->first()
                : null;

            if ($workOrder) {
                if ($workOrder->consumption_mode !== null && $workOrder->consumption_mode !== 'allocation') {
                    throw ValidationException::withMessages([
                        'consumption_mode' => sprintf('工单 %s 已采用「%s」消耗模式，不能再进行预分配领料。', $workOrder->order_no, $workOrder->consumption_mode),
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
                            'consumption_mode' => sprintf('工单 %s 已生成自动领料单，不能再进行预分配领料。', $workOrder->order_no),
                        ]);
                    }

                    if (collect($bom)->contains(fn ($bomItem) => $filter($bomItem))) {
                        $workOrder->forceFill(['consumption_mode' => 'allocation'])->save();
                    }
                }
            }

            $this->lockMaterials($bom);
            $allocations = collect();

            foreach ($bom as $bomItem) {
                if (! $filter($bomItem)) {
                    continue;
                }

                $material = $this->resolveMaterial($bomItem);
                if (! $material) {
                    continue;
                }

                $existing = MaterialAllocation::where('batch_id', $batch->id)
                    ->where('material_id', $material->id)
                    ->first();
                if ($existing) {
                    $allocations->push($existing);

                    continue;
                }

                $requiredQty = $this->calculateRequiredQty($bomItem, (float) $batch->target_qty);

                if ($blockNegative && $material->available_quantity < $requiredQty) {
                    throw new InsufficientStockException(
                        $material,
                        $requiredQty,
                        $material->available_quantity,
                    );
                }

                // Stock leaves the warehouse + reservation increases.
                $this->stockMovements->record(
                    $material,
                    StockMovement::TYPE_ALLOCATION,
                    -$requiredQty,
                    user: $user,
                    sourceType: $stepId ? StockMovement::SOURCE_BATCH_STEP : StockMovement::SOURCE_BATCH,
                    sourceId: $stepId ?: $batch->id,
                    reason: $stepId
                        ? StockMovementReason::make('Allocated to batch #:batch (step :step)', ['batch' => $batch->id, 'step' => $stepId])
                        : StockMovementReason::make('Allocated to batch #:batch', ['batch' => $batch->id]),
                );
                $material->increment('reserved_quantity', $requiredQty);
                CollectionBroadcaster::flush($material); // increment bypasses model events

                $newAllocation = MaterialAllocation::create([
                    'batch_id' => $batch->id,
                    'batch_step_id' => $genealogyStepId,
                    'material_id' => $material->id,
                    'work_order_id' => $batch->work_order_id,
                    'allocated_qty' => $requiredQty,
                    'expected_qty' => $requiredQty,
                    'status' => MaterialAllocation::STATUS_ALLOCATED,
                    'allocated_by' => $user->id,
                    'allocated_at' => now(),
                ]);

                // Lot picking (opt-in via setting). Errors here roll back
                // the surrounding transaction so stock/reserved stay consistent.
                // When the operator supplied an explicit pick for this material
                // (WO-time "suggest + override"), honour it; otherwise auto-pick.
                if ($this->lotPicking->isLotTrackingEnabled()) {
                    $chosen = $picksByMaterial[$material->id] ?? null;
                    if (! empty($chosen)) {
                        $this->lotPicking->pickManualForAllocation($newAllocation, $material, $requiredQty, $chosen);
                    } else {
                        $this->lotPicking->pickForAllocation($newAllocation, $material, $requiredQty);
                    }
                }

                $allocations->push($newAllocation);
            }

            return $allocations;
        }, attempts: 3);
    }

    private function lockMaterials(array $bom, array $extraIds = []): void
    {
        // Older snapshots may identify materials only by code.
        $ids = array_filter([...array_column($bom, 'material_id'), ...$extraIds]);
        $codes = array_filter(array_column($bom, 'material_code'));
        Material::where(fn ($query) => $query->whereIn('id', $ids)->orWhereIn('code', $codes))
            ->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /**
     * Record one BatchStepLotConsumption row per picked lot for this allocation.
     * Requires a step to attribute to (batch_step_id is NOT NULL); allocations
     * without a step or without picks are skipped - genealogy stays optional.
     */
    private function writeGenealogy(MaterialAllocation $allocation): void
    {
        if (! $allocation->batch_step_id || $allocation->lotPicks->isEmpty()) {
            return;
        }

        foreach ($allocation->lotPicks as $pick) {
            BatchStepLotConsumption::create([
                'batch_step_id' => $allocation->batch_step_id,
                'material_lot_id' => $pick->material_lot_id,
                'sublot_id' => null, // sublots are phase 2
                'quantity_consumed' => $pick->picked_qty,
                'consumed_at' => now(),
                'recorded_by_id' => null, // system-recorded at batch completion
            ]);
        }
    }

    private function releaseReservation(?Material $material, float $qty): void
    {
        if (! $material || $qty <= 0) {
            return;
        }
        $material->decrement('reserved_quantity', $qty);
        CollectionBroadcaster::flush($material); // decrement bypasses model events
    }

    private function isStartItem(array $bomItem): bool
    {
        $at = $bomItem['consumed_at'] ?? 'start';

        return $at === 'start';
    }

    private function isDuringItem(array $bomItem): bool
    {
        return ($bomItem['consumed_at'] ?? null) === 'during';
    }

    private function isEndItem(array $bomItem): bool
    {
        return ($bomItem['consumed_at'] ?? null) === 'end';
    }

    private function resolveMaterial(array $bomItem): ?Material
    {
        $query = Material::query()->lockForUpdate();

        if (! empty($bomItem['material_id'])) {
            return $query->find($bomItem['material_id']);
        }

        if (! empty($bomItem['material_code'])) {
            return $query->where('code', $bomItem['material_code'])->first();
        }

        return null;
    }

    /** Resolve a BOM item's material without locking (for read-only previews). */
    private function resolveMaterialReadonly(array $bomItem): ?Material
    {
        if (! empty($bomItem['material_id'])) {
            return Material::find($bomItem['material_id']);
        }
        if (! empty($bomItem['material_code'])) {
            return Material::where('code', $bomItem['material_code'])->first();
        }

        return null;
    }

    private function calculateRequiredQty(array $bomItem, float $targetQty): float
    {
        $baseQty = ($bomItem['quantity_per_unit'] ?? 0) * $targetQty;
        $scrapQty = $baseQty * (($bomItem['scrap_percentage'] ?? 0) / 100);

        return round($baseQty + $scrapQty, 4);
    }

    private function blockNegativeStockEnabled(): bool
    {
        try {
            $row = DB::table('system_settings')->where('key', 'block_negative_stock')->value('value');

            return (bool) json_decode($row ?? 'false', true);
        } catch (\Throwable) {
            return false;
        }
    }
}
