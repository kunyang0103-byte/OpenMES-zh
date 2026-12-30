<?php

namespace App\Services\Material;

use App\Exceptions\InsufficientStockException;
use App\Models\AllocationLotPick;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\MaterialLot;
use App\Services\Quality\MaterialLotStopService;
use App\Sync\CollectionBroadcaster;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Picks lots to satisfy an allocation. The picking strategy decides the
 * order in which available lots are considered:
 *
 *   FEFO — first expiring first out (default; right answer for food/medical)
 *   FIFO — oldest received first (right answer for non-perishables)
 *   LIFO — newest received first (rare, for some accounting scenarios)
 *   MANUAL — caller supplies lot ids + quantities
 */
class LotPickingService
{
    /** Floating-point tolerance for quantity comparisons (matches test deltas). */
    private const EPSILON = 0.0001;

    /**
     * Pick lots for the given allocation/material/quantity. Decrements
     * each picked lot's available_qty, marks depleted lots, and writes
     * allocation_lot_picks rows. Returns the picks collection.
     *
     * @throws InsufficientStockException when total available across lots
     *                                    is less than required.
     */
    public function pickForAllocation(
        MaterialAllocation $allocation,
        Material $material,
        float $requiredQty,
        ?string $strategy = null,
    ): array {
        $strategy = $strategy ?? $this->defaultStrategy();

        return DB::transaction(function () use ($allocation, $material, $requiredQty, $strategy) {
            $allocation = $this->lockAllocation($allocation, $material);
            $prior = $allocation->lotPicks()->orderBy('id')->get();
            if ($prior->isNotEmpty()) {
                if (round($prior->sum('picked_qty'), 4) !== round($requiredQty, 4) || $prior->contains(fn ($pick) => $pick->picking_strategy !== $strategy)) {
                    throw new \DomainException('该分配已按其他数量或策略完成拣料。');
                }

                return $prior->all();
            }
            $candidates = $this->orderedAvailableLots($material->id, $strategy);

            $totalAvailable = (float) $candidates->sum(fn ($l) => $l->quantity_available);
            if ($totalAvailable < $requiredQty) {
                throw new InsufficientStockException($material, $requiredQty, $totalAvailable);
            }

            $remaining = $requiredQty;
            $picks = [];

            foreach ($candidates as $lot) {
                if ($remaining <= 0) {
                    break;
                }

                $lot->assertUsableForProduction();
                $take = min($remaining, (float) $lot->quantity_available);

                $picks[] = AllocationLotPick::create([
                    'tenant_id' => $allocation->tenant_id,
                    'material_allocation_id' => $allocation->id,
                    'material_lot_id' => $lot->id,
                    'picked_qty' => $take,
                    'picking_strategy' => $strategy,
                ]);

                $lot->decrement('quantity_available', $take);
                $lot->refresh()->markConsumedIfEmpty();
                CollectionBroadcaster::flush($lot); // decrement bypasses model events

                $remaining -= $take;
            }

            return $picks;
        }, attempts: 3);
    }

    private function lockAllocation(MaterialAllocation $allocation, Material $material): MaterialAllocation
    {
        return MaterialAllocation::where('material_id', $material->id)->lockForUpdate()->findOrFail($allocation->id);
    }

    /**
     * Pick the exact lots + quantities the operator chose at WO time
     * (ERP-aligned "suggest + override"). Validates that each lot belongs to
     * the material, is released/available, the per-lot quantity fits, and the
     * chosen quantities sum to the required amount. Decrements each lot and
     * writes allocation_lot_picks rows with the MANUAL strategy.
     *
     * @param  array<int, array{material_lot_id: int|string, picked_qty: int|float|string}>  $chosen
     * @return array<int, AllocationLotPick>
     *
     * @throws \DomainException when the chosen lots/quantities are invalid
     * @throws InsufficientStockException when a lot can't cover its line
     */
    public function pickManualForAllocation(
        MaterialAllocation $allocation,
        Material $material,
        float $requiredQty,
        array $chosen,
    ): array {
        return DB::transaction(function () use ($allocation, $material, $requiredQty, $chosen) {
            $allocation = $this->lockAllocation($allocation, $material);
            if ($allocation->lotPicks()->exists()) {
                throw new \DomainException('该分配已完成拣料。');
            }
            // Normalise + collapse duplicate lot lines (the unique index on
            // (allocation, lot) forbids two rows for the same lot anyway).
            $lines = [];
            foreach ($chosen as $row) {
                $lotId = (int) ($row['material_lot_id'] ?? 0);
                $qty = round((float) ($row['picked_qty'] ?? 0), 4);
                if ($lotId <= 0 || $qty <= 0) {
                    throw new \DomainException(__('Each lot pick must reference a lot and a positive quantity.'));
                }
                $lines[$lotId] = ($lines[$lotId] ?? 0) + $qty;
            }

            if (empty($lines)) {
                throw new \DomainException(__('At least one lot must be picked.'));
            }

            if (abs(array_sum($lines) - $requiredQty) > self::EPSILON) {
                throw new \DomainException(__('Quantities must sum to the required amount'));
            }

            // Lock the chosen lots scoped to this material, then enforce full usability.
            $lots = MaterialLot::whereIn('id', array_keys($lines))
                ->where('material_id', $material->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $picks = [];
            foreach ($lines as $lotId => $qty) {
                $lot = $lots->get($lotId);
                if (! $lot) {
                    throw new \DomainException(__('No lots available for this material'));
                }
                $lot->assertUsableForProduction();
                if ($qty > (float) $lot->quantity_available + self::EPSILON) {
                    throw new InsufficientStockException($material, $qty, (float) $lot->quantity_available);
                }

                $picks[] = AllocationLotPick::create([
                    'tenant_id' => $allocation->tenant_id,
                    'material_allocation_id' => $allocation->id,
                    'material_lot_id' => $lot->id,
                    'picked_qty' => $qty,
                    'picking_strategy' => AllocationLotPick::STRATEGY_MANUAL,
                ]);

                $lot->decrement('quantity_available', $qty);
                $lot->refresh()->markConsumedIfEmpty();
                CollectionBroadcaster::flush($lot); // decrement bypasses model events
            }

            return $picks;
        });
    }

    /**
     * Read-only proposal for the WO-time picking UI: the strategy that would
     * run, the proposed (lot, qty) split for the required quantity, and the
     * full candidate lot list the operator can pick from. Performs no locking
     * and no mutations (locking outside a transaction is a no-op on Postgres).
     *
     * @return array{strategy: string, proposed: array<int, array{material_lot_id: int, picked_qty: float}>, candidates: array<int, array{id: int, lot_number: string, quantity_available: float, expiry_date: ?string, received_at: ?string, status: string}>}
     */
    public function proposePicks(Material $material, float $requiredQty, ?string $strategy = null): array
    {
        $strategy = $strategy ?? $this->defaultStrategy();

        // Manual strategy proposes nothing; still order candidates by FEFO so
        // the operator sees the most sensible lots first.
        $orderStrategy = $strategy === 'manual' ? 'fefo' : $strategy;
        $lots = $this->applyStrategyOrder($this->availableLotsQuery($material->id), $orderStrategy)
            ->get()
            ->reject(fn (MaterialLot $lot) => $lot->isExpired())
            ->values();

        $proposed = [];
        if ($strategy !== 'manual') {
            $remaining = $requiredQty;
            foreach ($lots as $lot) {
                if ($remaining <= 0) {
                    break;
                }
                $take = min($remaining, (float) $lot->quantity_available);
                $proposed[] = ['material_lot_id' => $lot->id, 'picked_qty' => round($take, 4)];
                $remaining -= $take;
            }
        }

        return [
            'strategy' => $strategy,
            'proposed' => $proposed,
            'candidates' => $lots->map(fn ($lot) => [
                'id' => $lot->id,
                'lot_number' => $lot->lot_number,
                'quantity_available' => (float) $lot->quantity_available,
                'expiry_date' => $lot->expiry_date?->toDateString(),
                'received_at' => $lot->received_at?->toDateString(),
                'status' => $lot->status,
            ])->values()->all(),
        ];
    }

    /**
     * Return lots to stock when an allocation is cancelled. Re-opens
     * depleted lots back to available status.
     */
    public function returnPicksForAllocation(MaterialAllocation $allocation): void
    {
        DB::transaction(function () use ($allocation) {
            $picks = $allocation->lotPicks()->with('lot')->lockForUpdate()->get();

            foreach ($picks as $pick) {
                if (! $pick->lot) {
                    continue;
                }
                $pick->lot->increment('quantity_available', (float) $pick->picked_qty);
                $freshLot = $pick->lot->fresh();
                if ($freshLot->status === MaterialLot::STATUS_CONSUMED && (float) $freshLot->quantity_available > 0) {
                    $freshLot->update([
                        'status' => $freshLot->isExpired() ? MaterialLot::STATUS_EXPIRED : MaterialLot::STATUS_RELEASED,
                    ]);
                }
                CollectionBroadcaster::flush($pick->lot); // increment bypasses model events
            }

            $allocation->lotPicks()->delete();
        });
    }

    /**
     * Return only part of an allocation's picked quantity to its lots (#99) —
     * used when the operator hands back surplus mid-batch. Walks the picks
     * newest-first (LIFO), restoring each lot's available quantity and reopening
     * a depleted lot, then shrinks or removes the pick row so
     * Σ picked_qty stays equal to the (now reduced) allocated_qty.
     */
    public function returnPartialForAllocation(MaterialAllocation $allocation, float $qty): void
    {
        if ($qty <= 0 || ! $this->isLotTrackingEnabled()) {
            return;
        }

        DB::transaction(function () use ($allocation, $qty) {
            $picks = $allocation->lotPicks()->with('lot')->lockForUpdate()->get()->reverse();
            $remaining = $qty;

            foreach ($picks as $pick) {
                if ($remaining <= self::EPSILON) {
                    break;
                }
                $take = min($remaining, (float) $pick->picked_qty);
                if ($take <= 0) {
                    continue;
                }

                if ($pick->lot) {
                    $pick->lot->increment('quantity_available', $take);
                    $freshLot = $pick->lot->fresh();
                    if ($freshLot->status === MaterialLot::STATUS_CONSUMED && (float) $freshLot->quantity_available > 0) {
                        $freshLot->update([
                            'status' => $freshLot->isExpired() ? MaterialLot::STATUS_EXPIRED : MaterialLot::STATUS_RELEASED,
                        ]);
                    }
                    CollectionBroadcaster::flush($pick->lot); // increment bypasses model events
                }

                $newPicked = (float) $pick->picked_qty - $take;
                if ($newPicked <= self::EPSILON) {
                    $pick->delete();
                } else {
                    $pick->update(['picked_qty' => $newPicked]);
                }

                $remaining -= $take;
            }
        });
    }

    public function isLotTrackingEnabled(): bool
    {
        try {
            $row = DB::table('system_settings')->where('key', 'lot_tracking_enabled')->value('value');

            return (bool) json_decode($row ?? 'false', true);
        } catch (\Throwable) {
            return false;
        }
    }

    public function defaultStrategy(): string
    {
        try {
            $row = DB::table('system_settings')->where('key', 'lot_picking_strategy')->value('value');
            $val = json_decode($row ?? '"fefo"', true);

            return in_array($val, ['fefo', 'fifo', 'lifo', 'manual'], true) ? $val : 'fefo';
        } catch (\Throwable) {
            return 'fefo';
        }
    }

    /**
     * Locked, strategy-ordered available lots for the auto-pick path.
     * 'manual' returns empty - the caller supplies lots via pickManualForAllocation().
     *
     * @return Collection<int, MaterialLot>
     */
    private function orderedAvailableLots(int $materialId, string $strategy): Collection
    {
        if ($strategy === 'manual') {
            return collect(); // caller chooses
        }

        // Lock in the same order as stock documents, then rank the fresh rows for picking.
        $ids = $this->availableLotsQuery($materialId)->pluck('id');
        $lots = $this->availableLotsQuery($materialId)->whereIn('id', $ids)
            ->orderBy('id')->lockForUpdate()->get()->reject(fn (MaterialLot $lot) => $lot->isExpired());
        $fifo = [['received_at', 'asc'], ['id', 'asc']];

        return $lots->sortBy(match ($strategy) {
            'fifo' => $fifo,
            'lifo' => [['received_at', 'desc'], ['id', 'desc']],
            default => [fn ($a, $b) => ($a->expiry_date === null) <=> ($b->expiry_date === null), ['expiry_date', 'asc'], ...$fifo],
        })->values();
    }

    /** Base query for released, non-expired, non-stopped lots with stock on hand (no lock, no ordering). */
    private function availableLotsQuery(int $materialId): Builder
    {
        return MaterialLot::where('material_id', $materialId)
            ->available()
            ->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', today()->toDateString()))
            ->whereNotIn('id', MaterialLotStopService::stoppedLots());
    }

    /**
     * Apply the picking-strategy ordering to a lot query.
     *
     * @param  Builder<MaterialLot>  $q
     * @return Builder<MaterialLot>
     */
    private function applyStrategyOrder(Builder $q, string $strategy): Builder
    {
        return match ($strategy) {
            'fifo' => $q->orderBy('received_at')->orderBy('id'),
            'lifo' => $q->orderByDesc('received_at')->orderByDesc('id'),
            // default FEFO: nulls last (no expiry → use later)
            default => $q->orderByRaw('expiry_date IS NULL, expiry_date ASC')->orderBy('received_at')->orderBy('id'),
        };
    }
}
