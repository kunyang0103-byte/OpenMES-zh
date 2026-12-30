<?php

namespace App\Services\Packaging;

use App\Enums\PalletStatus;
use App\Enums\ShipmentStatus;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\BomItem;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\Pallet;
use App\Models\SerialUnit;
use App\Models\ShipmentItem;
use App\Models\TemplateStep;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\FinishedGoodsService;
use App\Services\Execution\RouteRequirements;
use App\Services\Execution\SalesDispatchService;
use App\Services\Execution\SemiFinishedStockService;
use App\Services\Execution\StationAssignments;
use App\Services\Material\LotPickingService;
use App\Services\Material\MaterialAllocationService;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Traceability\BindingException;
use App\Services\Traceability\SerialTraceService;
use App\Services\Warehouse\PalletStockDocumentService;
use App\Services\WorkOrder\BatchService;
use App\Support\UnitSerialisation;
use App\Sync\CollectionBroadcaster;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Serialised units after the line: into a carton, onto a pallet, out of the
 * door. Every move is a row in the unit's history, so the trace reads
 * "packed in CTN-000012 at 10:41, pallet PAL-000034, shipped 26.09".
 */
class UnitPackingService
{
    /** @var array<int, array<string, mixed>> packing config per work order, for the request */
    private array $configCache = [];

    public function __construct(
        private readonly SerialTraceService $serials,
        private readonly BatchService $batches,
        private readonly MaterialAllocationService $allocations,
        private readonly LotPickingService $lotPicking,
    ) {}

    /** How many units a carton of this order holds (the packing step's size), or null when unlimited. */
    public function cartonCapacityFor(?int $workOrderId): ?int
    {
        $capacity = (int) ($this->packingConfigFor($workOrderId)['carton_capacity'] ?? 0);

        return $capacity > 0 ? $capacity : null;
    }

    public function palletCapacityFor(?int $workOrderId): ?int
    {
        $capacity = (int) ($this->packingConfigFor($workOrderId)['pallet_capacity'] ?? 0);

        return $capacity > 0 ? $capacity : null;
    }

    /** The caller holds the pallet lock. Packing into cartons reserves one slot per box. */
    private function assertPalletRoom(Pallet $pallet, ?UnitCarton $carton, int $pieces): void
    {
        $capacity = $this->palletCapacityFor($pallet->work_order_id);
        if (! $capacity) {
            return;
        }
        if (($this->packingConfigFor($pallet->work_order_id)['unit'] ?? 'carton') === 'pallet') {
            $after = (int) $pallet->qty + $pieces;
        } else {
            $boxes = $pallet->cartons()->where('status', '!=', UnitCarton::STATUS_CANCELLED)
                ->where('qty', '>', 0)->when($carton, fn ($q) => $q->whereKeyNot($carton->id))->count();
            $loose = $pallet->units()->whereNull('carton_id')->where('status', '!=', SerialUnit::STATUS_SCRAPPED)->count();
            $after = $boxes + $loose + ($carton ? 1 : $pieces);
        }
        if ($after > $capacity) {
            throw new BindingException("托盘 {$pallet->pallet_no} 容量为 {$capacity}，装入后将超出容量，请更换托盘。");
        }
    }

    /**
     * The packing step an order is on right now: running, else the one ready to
     * run. With the unit's batch known, that batch's step - an order packed in
     * several batches counts each unit on its own batch.
     */
    public function packingStepFor(?int $workOrderId, ?int $batchId = null): ?BatchStep
    {
        if (! $workOrderId) {
            return null;
        }
        if ($batchId) {
            $step = BatchStep::query()
                ->where('kind', TemplateStep::KIND_PACKING)
                ->whereIn('status', [BatchStep::STATUS_READY, BatchStep::STATUS_IN_PROGRESS])
                ->where('batch_id', $batchId)
                ->orderByRaw("CASE WHEN status = 'IN_PROGRESS' THEN 0 ELSE 1 END")
                ->orderBy('step_number')
                ->first();
            if ($step) {
                return $step;
            }
        }

        return BatchStep::query()
            ->where('kind', TemplateStep::KIND_PACKING)
            ->whereIn('status', [BatchStep::STATUS_READY, BatchStep::STATUS_IN_PROGRESS])
            ->whereHas('batch', fn ($q) => $q->where('work_order_id', $workOrderId))
            ->orderByRaw("CASE WHEN status = 'IN_PROGRESS' THEN 0 ELSE 1 END")
            ->orderBy('step_number')
            ->first();
    }

    /**
     * The packaging the routing's BOM puts on this packing step - cartons,
     * pallets, foil - with what the batch needs of each, what was reserved and
     * from which lots, and what has been used so far. `needs_pick` says the
     * station has to name the lot before packing starts (lot tracking on).
     *
     * @return array<int, array<string, mixed>>
     */
    public function packingMaterials(BatchStep $step): array
    {
        $batch = $step->batch;
        // The snapshot is read afresh: the station's step list loads the order
        // with a handful of columns, and a partial relation has no snapshot.
        $bom = $batch ? (WorkOrder::find($batch->work_order_id)?->process_snapshot['bom'] ?? []) : [];
        $lotTracking = $this->lotPicking->isLotTrackingEnabled();

        $out = [];
        foreach ($bom as $line) {
            if ((int) ($line['step_number'] ?? 0) !== (int) $step->step_number || empty($line['material_id'])) {
                continue;
            }
            $material = Material::find($line['material_id']);
            if (! $material) {
                continue;
            }
            $required = round((float) $line['quantity_per_unit'] * (float) $batch->target_qty * (1 + (float) ($line['scrap_percentage'] ?? 0) / 100), 4);
            $allocation = MaterialAllocation::where('batch_id', $batch->id)->where('material_id', $material->id)
                ->with('lotPicks.lot:id,lot_number')->first();

            $out[] = [
                'material_id' => $material->id,
                'code' => $line['material_code'] ?? $material->code,
                'name' => $line['material_name'] ?? $material->name,
                'unit_of_measure' => $line['unit_of_measure'] ?? $material->unit_of_measure,
                'per' => $line['per'] ?? BomItem::PER_UNIT,
                'quantity_per_basis' => (float) ($line['quantity_per_basis'] ?? $line['quantity_per_unit']),
                'required_qty' => $required,
                'status' => $allocation?->status ?? 'pending',
                'allocated_qty' => (float) ($allocation?->allocated_qty ?? 0),
                'consumed_qty' => (float) ($allocation?->consumed_qty ?? 0),
                'lots' => $allocation ? $allocation->lotPicks->map(fn ($pick) => ['lot_number' => $pick->lot?->lot_number, 'qty' => (float) $pick->picked_qty])->values()->all() : [],
                'needs_pick' => $lotTracking && ! $allocation && ($line['tracking_type'] ?? $material->tracking_type) !== 'serial' && $step->status === BatchStep::STATUS_READY,
            ];
        }

        return $out;
    }

    /** Why a scan must wait: the packaging lots have not been picked yet. Null when packing may go on. */
    public function packingMaterialsGate(BatchStep $step): ?string
    {
        if ($step->status !== BatchStep::STATUS_READY) {
            return null;
        }
        $waiting = collect($this->packingMaterials($step))->filter(fn ($m) => $m['needs_pick'])->pluck('name');
        if ($waiting->isEmpty()) {
            return null;
        }

        return __('Pick the packaging lots first (:materials), then scan.', ['materials' => $waiting->implode(', ')]);
    }

    /**
     * Start the packing step from the station with the lots the operator
     * picked - the same start the operator queue does, so reservations and
     * genealogy land the same way.
     *
     * @param  array<int|string, array<int, array{material_lot_id: int|string, picked_qty: int|float|string}>>  $picks
     *
     * @throws BindingException
     */
    public function startPackingStep(BatchStep $step, User $operator, array $picks = []): BatchStep
    {
        if ($step->status !== BatchStep::STATUS_READY) {
            throw new BindingException(__('Packing step :name is not ready to start.', ['name' => $step->name]));
        }
        $byMaterial = [];
        foreach ($picks as $materialId => $rows) {
            $byMaterial[(int) $materialId] = $rows;
        }
        try {
            return $this->batches->startStep($step, $operator, $byMaterial);
        } catch (\Throwable $e) {
            throw new BindingException($e->getMessage());
        }
    }

    /**
     * A carton or pallet closed: its packaging (the BOM lines counted per
     * carton / per pallet) is used up, one more each. Booked on the reservation
     * so the station's "used" count is live; the batch's completion settles the
     * rest as it always did. Never in the way of the closing itself.
     */
    private function consumePackaging(?int $workOrderId, string $basis): void
    {
        $step = $this->packingStepFor($workOrderId);
        if (! $step || $step->status !== BatchStep::STATUS_IN_PROGRESS) {
            return;
        }
        try {
            foreach ($this->packingMaterials($step) as $line) {
                if ($line['per'] !== $basis || $line['status'] !== MaterialAllocation::STATUS_ALLOCATED) {
                    continue;
                }
                $allocation = MaterialAllocation::where('batch_id', $step->batch_id)->where('material_id', $line['material_id'])->first();
                if ($allocation) {
                    $this->allocations->recordConsumption($allocation, min((float) $allocation->allocated_qty, $line['consumed_qty'] + $line['quantity_per_basis']), (float) $allocation->scrap_qty);
                }
            }
        } catch (\Throwable $e) {
            Log::info('Packaging consumption not booked: '.$e->getMessage(), ['batch_step_id' => $step->id, 'basis' => $basis]);
        }
    }

    /** The pallet is done (closed by hand or by reaching its size): book its packaging. */
    public function palletClosed(Pallet $pallet): void
    {
        $this->consumePackaging($pallet->work_order_id, BomItem::PER_PALLET);
        // Both close paths use a guarded query update, which fires no model
        // events - so the finished-goods receipt the Pallet model books on a
        // status change has to be asked for here (it books each pallet once).
        app(PalletStockDocumentService::class)->statusChanged($pallet, auth()->user());
    }

    /**
     * The packing step's configuration that governs an order: the frozen batch
     * step first, the order's snapshot when no batch exists yet, nothing when
     * the routing has no packing step (then the station's defaults apply).
     *
     * @return array<string, mixed>
     */
    public function packingConfigFor(?int $workOrderId): array
    {
        if (! $workOrderId) {
            return [];
        }
        if (array_key_exists($workOrderId, $this->configCache)) {
            return $this->configCache[$workOrderId];
        }

        $step = BatchStep::query()
            ->where('kind', TemplateStep::KIND_PACKING)
            ->whereHas('batch', fn ($q) => $q->where('work_order_id', $workOrderId))
            ->orderBy('step_number')
            ->first();
        $config = $step?->config;
        if ($config === null) {
            foreach (WorkOrder::find($workOrderId)?->process_snapshot['steps'] ?? [] as $snapshotStep) {
                if (($snapshotStep['kind'] ?? null) === TemplateStep::KIND_PACKING) {
                    $config = $snapshotStep['config'] ?? [];
                    break;
                }
            }
        }

        return $this->configCache[$workOrderId] = $config ?? [];
    }

    /**
     * The label template the packing step names, for the container level it
     * packs into ('unit', 'carton' or 'pallet'); null means the type's default.
     */
    public function labelTemplateIdFor(?int $workOrderId, string $level): ?int
    {
        $config = $this->packingConfigFor($workOrderId);
        if (($config['unit'] ?? 'carton') !== $level || empty($config['label_template_id'])) {
            return null;
        }

        return (int) $config['label_template_id'];
    }

    /**
     * A pallet that reached the packing step's size closes itself, the way a
     * full carton does: counting closed cartons when the step packs into
     * cartons, units when it packs straight onto pallets. Returns whether it
     * closed just now, so the station can print its label and drop the bench.
     */
    public function closePalletIfFull(?Pallet $pallet): bool
    {
        if (! $pallet) {
            return false;
        }

        return DB::transaction(function () use ($pallet) {
            $pallet = Pallet::whereKey($pallet->id)->lockForUpdate()->first();
            if (! $pallet || ! $pallet->isOpen() || ! $pallet->status->canTransitionTo(PalletStatus::Closed)) {
                return false;
            }
            $config = $this->packingConfigFor($pallet->work_order_id);
            $capacity = $this->palletCapacityFor($pallet->work_order_id);
            if (! $capacity) {
                return false;
            }
            $filled = ($config['unit'] ?? 'carton') === 'pallet'
                ? $pallet->units()->where('status', '!=', SerialUnit::STATUS_SCRAPPED)->count()
                : $pallet->cartons()->where('status', UnitCarton::STATUS_CLOSED)->count();
            if ($filled < $capacity) {
                return false;
            }

            // Only the request that actually closes it books the pallet's packaging.
            $closed = Pallet::whereKey($pallet->id)->where('status', PalletStatus::Open->value)
                ->update(['status' => PalletStatus::Closed->value, 'active_by_id' => null, 'active_workstation_id' => null, 'activated_at' => null]);
            if ($closed === 0) {
                return false;
            }
            $pallet->refresh();
            CollectionBroadcaster::flush($pallet);
            $this->palletClosed($pallet);

            return true;
        });
    }

    /**
     * A unit leaves production here. With a carton it goes into the box (and
     * onto the box's pallet, if it already has one); with a pallet alone it goes
     * straight onto the pallet; with neither it is just marked packed.
     *
     * @throws BindingException
     */
    /** @param  ?int  $workstationId  the bench the operator picked for this session; their account's bench otherwise */
    /**
     * A unit the line has taken off (scrapped, held, already shipped) is not
     * packed - checked before anything else happens at the bench (the scale).
     *
     * @throws BindingException
     */
    public function assertPackable(SerialUnit $unit): void
    {
        if (MaterialLotStopService::holds($unit)) {
            throw new BindingException(MaterialLotStopService::MESSAGE);
        }
        if ($unit->workOrder?->execution_release_id) {
            app(FinishedGoodsService::class)->assertPackable($unit);
        }
        if (in_array($unit->status, [...SerialUnit::TERMINAL_STATUSES, SerialUnit::STATUS_BLOCKED], true)) {
            throw new BindingException(__('Unit :sn is :status and cannot be packed.', ['sn' => $unit->display_id, 'status' => $unit->status_label]));
        }
        // Plants whose ERP receives finished units by serial number on an order.
        $settings = app(UnitSerialisation::class);
        if ($settings->get('unit_pack_requires_serial') && blank($unit->serial_no)) {
            throw new BindingException(__('Unit :psn has no serial number yet - apply its product label before packing.', ['psn' => $unit->display_id]));
        }
        if ($settings->get('unit_pack_requires_order') && ! $unit->work_order_id) {
            throw new BindingException(__('Unit :sn is not on a work order and cannot be packed.', ['sn' => $unit->display_id]));
        }
    }

    /** @param  array<string, mixed>  $measured  what was measured at packing (the weight), kept on the "packed" event */
    public function packUnit(SerialUnit $unit, User $operator, ?UnitCarton $carton = null, ?Pallet $pallet = null, ?int $workstationId = null, array $measured = []): SerialUnit
    {
        [$unit] = DB::transaction(function () use ($unit, $operator, $carton, $pallet, $workstationId, $measured) {
            // Read again under lock: two benches, or a scan racing the box's close,
            // must not both see room in the same carton or an open pallet.
            if ($unit->workOrder?->execution_release_id) {
                Execution::order($unit->work_order_id, $operator, shiftSupport: true);
            } elseif ($unit->work_order_id) {
                Execution::lockForNoKeyUpdate(WorkOrder::whereKey($unit->work_order_id))->firstOrFail();
            }
            $carton = $carton ? UnitCarton::whereKey($carton->id)->lockForUpdate()->firstOrFail() : null;
            $palletId = $pallet?->id ?? $carton?->pallet_id;
            $pallet = $palletId ? Pallet::whereKey($palletId)->lockForUpdate()->firstOrFail() : null;
            $unit = SerialUnit::whereKey($unit->id)->lockForUpdate()->firstOrFail();

            $this->assertPackable($unit);
            $packStep = null;
            if ($unit->workOrder?->execution_release_id) {
                $card = Execution::card($unit);
                $packStep = RouteRequirements::packStep(Execution::plan($card->release_id));
                if ($packStep) {
                    Execution::authorize($operator, Execution::OPERATE);
                    $workstationId = app(StationAssignments::class)->at($unit, $card, $packStep, $operator, $workstationId, shiftSupport: true);
                    if (! $carton && ! $pallet && ! $unit->carton_id && ! $unit->pallet_id) {
                        $pallet = $this->palletForScan($unit, $operator, $workstationId);
                    }
                }
            }
            if ($carton && ! $carton->isOpen()) {
                throw new BindingException(__('Carton :no is closed.', ['no' => $carton->carton_no]));
            }
            if ($unit->carton_id && $carton && $unit->carton_id !== $carton->id) {
                throw new BindingException(__('Unit :sn is already in carton :no.', ['sn' => $unit->display_id, 'no' => $unit->carton?->carton_no]));
            }
            // The box is full at the packing step's size: the server holds that
            // line, whatever the station's auto-close managed to do.
            $capacity = $this->cartonCapacityFor($unit->work_order_id);
            if ($carton && $unit->carton_id !== $carton->id && $capacity && $carton->qty >= $capacity) {
                throw new BindingException(__('Carton :no is full (:count units).', ['no' => $carton->carton_no, 'count' => $capacity]));
            }

            if ($carton && $unit->batch_id && $carton->units()->whereNotNull('batch_id')->where('batch_id', '!=', $unit->batch_id)->exists()) {
                throw new BindingException('同一包装箱只能装入同一生产批次的成品，请另开新箱。');
            }

            // A box or pallet belongs to an order; reject cross-order containers before
            // assignCartonToPallet() tries to lock another work order out of order.
            foreach ([$carton?->carton_no => $carton, $pallet?->pallet_no => $pallet] as $no => $container) {
                if ($container && $unit->work_order_id && $container->work_order_id && $container->work_order_id !== $unit->work_order_id) {
                    throw new BindingException(__('Unit :sn belongs to another work order than :no.', ['sn' => $unit->display_id, 'no' => $no]));
                }
            }

            // A box already on a pallet takes the unit there; another pallet would
            // split the box. A box with no pallet yet goes onto this one first.
            if ($carton && $pallet && $carton->pallet_id && $carton->pallet_id !== $pallet->id) {
                throw new BindingException(__('Carton :no is already on pallet :pallet.', ['no' => $carton->carton_no, 'pallet' => $carton->pallet?->pallet_no]));
            }
            if ($carton && $pallet && ! $carton->pallet_id) {
                $carton = $this->assignCartonToPallet($carton, $pallet, $operator, $workstationId);
                $pallet->refresh();
                $unit->refresh();
            }

            // A closed or shipped pallet takes nothing more, not even through a box still on it.
            if ($pallet && $pallet->batch_id && $unit->batch_id && $pallet->batch_id !== $unit->batch_id) {
                throw new BindingException('该托盘已关联其他生产批次，请使用本批次托盘。');
            }
            if ($pallet && ! $pallet->isOpen()) {
                throw new BindingException(__('Pallet :no is not open.', ['no' => $pallet->pallet_no]));
            }
            // A unit already on a pallet stays there; moving it is a supervisor's job, not a rescan.
            if ($pallet && $unit->pallet_id && $unit->pallet_id !== $pallet->id) {
                throw new BindingException(__('Unit :sn is already on pallet :no.', ['sn' => $unit->display_id, 'no' => $unit->pallet?->pallet_no]));
            }
            $alreadyInCarton = $carton && $unit->carton_id === $carton->id;
            $newOnPallet = $pallet && $unit->pallet_id !== $pallet->id;
            $firstPacking = $unit->packed_at === null;
            // The same label read twice (a wedge scanner, a nervous hand) changes
            // nothing and writes nothing: the history keeps one "packed" per move.
            if (! $firstPacking && ($alreadyInCarton || (! $carton && ! $newOnPallet))) {
                return [$unit, false];
            }
            if ($newOnPallet) {
                $this->assertPalletRoom($pallet, $carton, 1);
                if (! $pallet->batch_id && $unit->batch_id) {
                    $pallet->update(['batch_id' => $unit->batch_id]);
                }
            }
            if ($firstPacking && $unit->work_order_id) {
                WorkOrder::whereKey($unit->work_order_id)->increment('packed_qty');
            }
            // One unit counts once on the packing step, however often its label
            // is rescanned. Counted inside this transaction: a step that cannot
            // take the piece refuses the packing too.
            if ($firstPacking && ! $packStep) {
                $this->countOnPackingStep($unit, $operator);
            }

            $unit->fill([
                'carton_id' => $carton?->id ?? $unit->carton_id,
                'pallet_id' => $pallet?->id ?? $unit->pallet_id,
                'packed_at' => $unit->packed_at ?? now(),
                'status' => $unit->status === SerialUnit::STATUS_IN_PRODUCTION ? SerialUnit::STATUS_COMPLETED : $unit->status,
            ])->save();

            if ($carton && ! $alreadyInCarton) {
                $carton->increment('qty');
            }
            // "Pieces on pallet" counts serialised units too, whether they land
            // there directly or through a carton that is already on it.
            if ($newOnPallet) {
                $pallet->increment('qty');
                CollectionBroadcaster::flush($pallet);
                $pallet->recomputeQualityStatus();
            }

            $this->serials->recordStep($unit, $operator, null, [
                'workstation_id' => $workstationId ?? $operator->workstation_id,
                'parameters' => array_filter([
                    'event' => 'packed',
                    'psn' => $unit->psn,
                    'carton_no' => $carton?->carton_no,
                    'pallet_no' => $pallet?->pallet_no,
                    ...$measured,
                ], fn ($v) => $v !== null && $v !== ''),
            ]);

            return [$unit->fresh(), $firstPacking];
        }, attempts: 3);

        return $unit;
    }

    /** Lock in the same order as loading. Recheck membership after waiting for the locks. */
    public function lockForRecovery(SerialUnit $unit): array
    {
        if ($unit->work_order_id) {
            Execution::lockForNoKeyUpdate(WorkOrder::where('tenant_id', $unit->tenant_id))->findOrFail($unit->work_order_id);
        }
        $units = SerialUnit::where('tenant_id', $unit->tenant_id)->where('work_order_id', $unit->work_order_id);
        $snapshot = (clone $units)->findOrFail($unit->id);
        $carton = $snapshot->carton_id ? UnitCarton::where('tenant_id', $unit->tenant_id)
            ->lockForUpdate()->findOrFail($snapshot->carton_id) : null;
        $palletId = $snapshot->pallet_id ?? $carton?->pallet_id;
        $pallet = $palletId ? Pallet::where('tenant_id', $unit->tenant_id)->lockForUpdate()->findOrFail($palletId) : null;
        $locked = $units->lockForUpdate()->findOrFail($unit->id);
        Execution::require($locked->carton_id === $snapshot->carton_id && $locked->pallet_id === $snapshot->pallet_id
            && (! $carton?->pallet_id || $carton->pallet_id === $palletId), '包装容器已变更，请刷新后重试。');

        return [$locked, $carton, $pallet];
    }

    public function isLoaded(?UnitCarton $carton, ?Pallet $pallet): bool
    {
        if (! $carton && ! $pallet) {
            return false;
        }
        $tenantId = $carton?->tenant_id ?? $pallet?->tenant_id;

        return ShipmentItem::where('tenant_id', $tenantId)->whereNotNull('loaded_at')
            ->whereHas('shipment', fn ($q) => $q->where('tenant_id', $tenantId)->where('status', '!=', ShipmentStatus::Cancelled))
            ->where(function ($q) use ($carton, $pallet) {
                if ($carton) {
                    $q->orWhere('carton_id', $carton->id);
                }
                if ($pallet) {
                    $q->orWhere('pallet_id', $pallet->id);
                }
            })->exists();
    }

    public function unpackUnit(SerialUnit $unit, User $operator, string $reason, ?int $workstationId = null): SerialUnit
    {
        return DB::transaction(function () use ($unit, $operator, $reason, $workstationId) {
            $reason = trim($reason);
            Execution::require($reason !== '', '移出容器必须填写原因。');
            abort_unless($unit->tenant_id === $operator->tenant_id && $unit->work_order_id, 404);
            Execution::order($unit->work_order_id, $operator, lock: true, shiftSupport: true);
            [$unit, $carton, $pallet] = $this->lockForRecovery($unit);
            Execution::require($unit->status !== SerialUnit::STATUS_SHIPPED && ! $unit->shipped_at
                && ! $carton?->isShipped() && $pallet?->status !== PalletStatus::Shipped, '已发运的整机不能移出包装容器。');
            Execution::require($unit->packed_at || $carton || $pallet, '该整机尚未包装。');
            foreach ([$carton, $pallet] as $container) {
                abort_if($workstationId !== null && $container?->active_workstation_id !== null
                    && (int) $container->active_workstation_id !== $workstationId, 409, '请选择当前工位的包装箱或托盘。');
            }
            $card = DB::table('execution_cards')->where('serial_unit_id', $unit->id)->first();
            Execution::require(! $card || (! DB::table('execution_stock_units')->where('card_id', $card->id)->exists()
                && ! SemiFinishedStockService::stored($card->id)),
                '请先撤销成品入库，再移出包装容器。');
            Execution::require(! $this->isLoaded($carton, $pallet), '请先从发运装车单卸下后再移出容器。');

            // A finish scan for the old package cannot confirm its replacement.
            if ($card && ($pack = RouteRequirements::packStep(Execution::plan($card->release_id)))) {
                DB::table('station_terminal_step_state')->where('card_id', $card->id)->where('step_no', $pack['number'])
                    ->where('cycle', Execution::stepCycle($card, $pack['number']))->whereNotNull('finish_requested_by')
                    ->update(['finish_requested_by' => null, 'finish_session' => null]);
            }

            // Keep seals intact: closing a container already booked its packaging.
            // Scrap already reduced the counts, retaining links only for traceability.
            if ($unit->status !== SerialUnit::STATUS_SCRAPPED) {
                $carton?->update(['qty' => max(0, $carton->qty - 1)]);
                $pallet?->update(['qty' => max(0, $pallet->qty - 1)]);
                if ($unit->packed_at) {
                    WorkOrder::whereKey($unit->work_order_id)->where('packed_qty', '>', 0)->decrement('packed_qty');
                }
            }
            $unit->update(['carton_id' => null, 'pallet_id' => null, 'packed_at' => null]);
            if ($pallet) {
                $pallet->recomputeQualityStatus();
                CollectionBroadcaster::flush($pallet);
            }
            $this->serials->recordStep($unit, $operator, null, [
                'workstation_id' => $workstationId ?? $operator->workstation_id,
                'parameters' => ['event' => 'unpacked', 'carton_no' => $carton?->carton_no, 'pallet_no' => $pallet?->pallet_no, 'reason' => $reason],
                'notes' => $reason,
            ]);

            return $unit->fresh();
        });
    }

    private function palletForScan(SerialUnit $unit, User $operator, int $station): Pallet
    {
        $candidate = Pallet::where('work_order_id', $unit->work_order_id)->where('status', PalletStatus::Open)
            ->where(fn ($q) => $q->where('batch_id', $unit->batch_id)->orWhere(fn ($x) => $x->whereNull('batch_id')->where('qty', 0)))
            ->where(fn ($q) => $q->where('active_by_id', $operator->id)->orWhere(fn ($x) => $x->whereNull('active_by_id')->where('qty', 0)));
        $pallet = (clone $candidate)->where('active_by_id', $operator->id)->latest('id')->lockForUpdate()->first()
            ?? $candidate->oldest('id')->lockForUpdate()->first()
            ?? new Pallet(['tenant_id' => $unit->tenant_id, 'work_order_id' => $unit->work_order_id, 'status' => PalletStatus::Open, 'qty' => 0]);
        $pallet->fill(['batch_id' => $unit->batch_id, 'active_by_id' => $operator->id, 'active_workstation_id' => $station, 'activated_at' => now()])->save();

        return $pallet;
    }

    /**
     * The routing's packing step, if the order has one, gets the piece: that
     * is what makes packing a step with a station, a duration and a count like
     * any other, instead of activity beside the routing. A READY step is
     * started by the first piece.
     *
     * A step that cannot take the piece refuses the packing: the packing step
     * not reached yet, nothing left waiting at it, the order blocked or paused.
     * Packing it anyway would leave a unit marked done that the order's count
     * never sees. An order without a packing step, or whose packing steps are
     * all finished, packs without a count as before.
     *
     * @throws BindingException
     */
    private function countOnPackingStep(SerialUnit $unit, User $operator): void
    {
        $step = $this->packingStepFor($unit->work_order_id, $unit->batch_id);
        // Moving an already counted unit to new packaging does not produce another piece.
        if ($step && $unit->history()->where('parameters->event', 'unpacked')->exists()) {
            return;
        }
        if (! $step) {
            $notReached = $unit->work_order_id ? BatchStep::query()
                ->where('kind', TemplateStep::KIND_PACKING)
                ->where('status', BatchStep::STATUS_PENDING)
                ->whereHas('batch', fn ($q) => $q->where('work_order_id', $unit->work_order_id)
                    ->whereIn('status', [Batch::STATUS_PENDING, Batch::STATUS_IN_PROGRESS])
                    ->when($unit->batch_id, fn ($q) => $q->whereKey($unit->batch_id)))
                ->orderBy('step_number')
                ->first() : null;
            if ($notReached) {
                throw new BindingException(__('Unit :sn cannot be packed yet: nothing has reached packing step :name. Finish the steps before it first.', ['sn' => $unit->display_id, 'name' => $notReached->name]));
            }
            // The routing packs, but no batch runs it yet: nothing to count on.
            $workOrder = $unit->work_order_id ? WorkOrder::find($unit->work_order_id) : null;
            if ($workOrder && collect($workOrder->process_snapshot['steps'] ?? [])->contains('kind', TemplateStep::KIND_PACKING)
                && ! $workOrder->batches()->where('status', '!=', Batch::STATUS_CANCELLED)->exists()) {
                throw new BindingException(__('Unit :sn cannot be packed yet: order :order has no batch. Create a batch first.', ['sn' => $unit->display_id, 'order' => $workOrder->order_no]));
            }

            return;
        }

        try {
            if ($step->status === BatchStep::STATUS_READY) {
                $step = $this->batches->startStep($step, $operator);
            }
            $this->batches->recordQuantity($step, $operator, 1, 0);
        } catch (BindingException|QueryException $e) {
            throw $e;
        } catch (\Exception $e) {
            // The step's own refusal (flow rules throw \Exception, \DomainException
            // or a ValidationException), passed on to the bench.
            throw new BindingException(__('Unit :sn was not packed — packing step :name: :reason', [
                'sn' => $unit->display_id,
                'name' => $step->name,
                'reason' => $e instanceof ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage(),
            ]));
        }
    }

    /**
     * The packing steps a station works on right now: every order with a
     * packing step that is ready or running, with the step's configuration.
     * With a workstation selected only steps bound to it (or to none) show.
     *
     * @return array<int, array<string, mixed>>
     */
    public function openPackingSteps(?int $workstationId = null): array
    {
        return BatchStep::query()
            ->where('kind', TemplateStep::KIND_PACKING)
            ->whereIn('status', [BatchStep::STATUS_PENDING, BatchStep::STATUS_READY, BatchStep::STATUS_IN_PROGRESS])
            ->when($workstationId, fn ($q) => $q->where(fn ($w) => $w->whereNull('workstation_id')->orWhere('workstation_id', $workstationId)))
            ->with(['batch:id,work_order_id,batch_number,target_qty', 'batch.workOrder:id,order_no,product_type_id,planned_qty', 'batch.workOrder.productType:id,name', 'workstation:id,name'])
            ->whereHas('batch.workOrder', fn ($q) => $q->packable())
            ->orderBy('status')->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (BatchStep $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'status' => $s->status,
                'step_number' => $s->step_number,
                'config' => $s->config ?? [],
                'workstation' => $s->workstation?->name,
                'batch_number' => $s->batch?->batch_number,
                'target_qty' => (float) ($s->batch?->target_qty ?? 0),
                'passed_qty' => (float) $s->passed_qty,
                'work_order_id' => $s->batch?->work_order_id,
                'order_no' => $s->batch?->workOrder?->order_no,
                'product' => $s->batch?->workOrder?->productType?->name,
                'materials' => $this->packingMaterials($s),
            ])
            ->values()
            ->all();
    }

    /** @throws BindingException when the pallet is closed or belongs to another order */
    public function openCarton(User $operator, ?WorkOrder $workOrder = null, ?Pallet $pallet = null, ?int $workstationId = null): UnitCarton
    {
        if ($pallet && ! $pallet->isOpen()) {
            throw new BindingException(__('Pallet :no is not open.', ['no' => $pallet->pallet_no]));
        }
        if ($pallet && $workOrder && $pallet->work_order_id && $pallet->work_order_id !== $workOrder->id) {
            throw new BindingException(__('Pallet :no belongs to another work order.', ['no' => $pallet->pallet_no]));
        }
        UnitCarton::where('tenant_id', $operator->tenant_id)->where('active_by_id', $operator->id)
            ->update(['active_by_id' => null, 'activated_at' => null]);

        return UnitCarton::create([
            'tenant_id' => $operator->tenant_id,
            'work_order_id' => $workOrder?->id ?? $pallet?->work_order_id,
            'pallet_id' => $pallet?->id,
            'status' => UnitCarton::STATUS_OPEN,
            'created_by_id' => $operator->id,
            'active_by_id' => $operator->id,
            'active_workstation_id' => $workstationId ?? $operator->workstation_id,
            'activated_at' => now(),
        ]);
    }

    public function discardEmptyCarton(UnitCarton $carton, User $operator): void
    {
        DB::transaction(function () use ($carton, $operator) {
            $carton = UnitCarton::where('tenant_id', $operator->tenant_id)->lockForUpdate()->findOrFail($carton->id);
            Execution::require($carton->isOpen() && ! $carton->isShipped() && ! $carton->units()->exists(), '仅可作废未封箱的空箱。');
            $carton->update(['status' => UnitCarton::STATUS_CANCELLED, 'pallet_id' => null,
                'active_by_id' => null, 'active_workstation_id' => null, 'activated_at' => null]);
        });
    }

    /** Called inside the close transaction. Lock open cartons before their pallet. */
    public function lockPalletForClose(Pallet $pallet): Pallet
    {
        $open = $pallet->cartons()->where('tenant_id', $pallet->tenant_id)->where('status', UnitCarton::STATUS_OPEN);
        $ids = $open->orderBy('id')->lockForUpdate()->pluck('id');
        $pallet = Pallet::where('tenant_id', $pallet->tenant_id)->where('work_order_id', $pallet->work_order_id)
            ->where('batch_id', $pallet->batch_id)->lockForUpdate()->findOrFail($pallet->id);
        if ($pallet->isOpen() && $ids->isNotEmpty()) {
            $pallet->cartons()->whereKey($ids)->where('status', UnitCarton::STATUS_OPEN)->whereDoesntHave('units')
                ->update(['pallet_id' => null, 'active_by_id' => null, 'active_workstation_id' => null, 'activated_at' => null]);
        }

        return $pallet;
    }

    /** @throws BindingException on an empty carton - a box with nothing in it has no label to print */
    public function closeCarton(UnitCarton $carton, User $operator): UnitCarton
    {
        return DB::transaction(function () use ($carton, $operator) {
            // Under lock: the station's auto-close and a click on "Close" may land
            // together, and the box's packaging is booked once.
            $carton = UnitCarton::whereKey($carton->id)->lockForUpdate()->firstOrFail();
            if ($carton->status === UnitCarton::STATUS_CANCELLED) {
                throw new BindingException('已作废的包装箱不能封箱。');
            }
            if (! $carton->isOpen()) {
                return $carton;
            }
            if ($carton->units()->count() === 0) {
                throw new BindingException(__('Carton :no is empty.', ['no' => $carton->carton_no]));
            }
            $carton->update(['status' => UnitCarton::STATUS_CLOSED, 'closed_at' => now(), 'closed_by_id' => $operator->id, 'active_by_id' => null, 'active_workstation_id' => null, 'activated_at' => null]);
            $this->consumePackaging($carton->work_order_id, BomItem::PER_CARTON);

            return $carton->fresh();
        });
    }

    /**
     * Put a carton (and every unit in it) on a pallet. The pallet's piece count
     * grows by the carton's, so "pieces on pallet" stays true for serialised
     * goods that never went through the EAN scan.
     */
    public function assignCartonToPallet(UnitCarton $carton, Pallet $pallet, User $operator, ?int $workstationId = null): UnitCarton
    {
        return DB::transaction(function () use ($carton, $pallet, $operator, $workstationId) {
            if ($pallet->work_order_id) {
                Execution::lockForNoKeyUpdate(WorkOrder::where('tenant_id', $operator->tenant_id))->findOrFail($pallet->work_order_id);
            }
            $carton = UnitCarton::where('tenant_id', $operator->tenant_id)->lockForUpdate()->findOrFail($carton->id);
            $pallet = Pallet::where('tenant_id', $operator->tenant_id)->lockForUpdate()->findOrFail($pallet->id);
            if ($carton->status === UnitCarton::STATUS_CANCELLED || $carton->isShipped()) {
                throw new BindingException('已作废或已发运的包装箱不能装托。');
            }
            if (! $pallet->isOpen()) {
                throw new BindingException(__('Pallet :no is not open.', ['no' => $pallet->pallet_no]));
            }
            $batches = $carton->units()->whereNotNull('batch_id')->distinct()->pluck('batch_id');
            if ($batches->count() > 1 || ($pallet->batch_id && $batches->isNotEmpty() && ! $batches->contains($pallet->batch_id))) {
                throw new BindingException('同一托盘仅限混装同一批次的成品。');
            }
            if ($carton->pallet_id === $pallet->id) {
                return $carton;
            }
            if ($carton->pallet_id !== null) {
                throw new BindingException(__('Carton :no is already on pallet :pallet.', ['no' => $carton->carton_no, 'pallet' => $carton->pallet?->pallet_no]));
            }
            // A pallet belongs to an order, like a carton does: the two must agree.
            if ($carton->work_order_id && $pallet->work_order_id && $carton->work_order_id !== $pallet->work_order_id) {
                throw new BindingException(__('Carton :no belongs to another order than pallet :pallet.', ['no' => $carton->carton_no, 'pallet' => $pallet->pallet_no]));
            }
            // A unit already counted on another pallet does not move silently.
            $elsewhere = $carton->units()->whereNotNull('pallet_id')->where('pallet_id', '!=', $pallet->id)->first();
            if ($elsewhere) {
                throw new BindingException(__('Unit :sn is already on pallet :no.', ['sn' => $elsewhere->display_id, 'no' => $elsewhere->pallet?->pallet_no]));
            }

            // Only the units not yet on this pallet count and get a history row:
            // one may have been scanned straight onto it before the box was placed.
            $arriving = $carton->units()->where(fn ($q) => $q->whereNull('pallet_id')->orWhere('pallet_id', '!=', $pallet->id))
                ->orderBy('id')->lockForUpdate()->get();
            $pieces = $arriving->where('status', '!=', SerialUnit::STATUS_SCRAPPED)->count();
            $this->assertPalletRoom($pallet, $carton, $pieces);
            if (! $pallet->batch_id && $batches->isNotEmpty()) {
                $pallet->update(['batch_id' => $batches->first()]);
            }
            $carton->update(['pallet_id' => $pallet->id]);
            if ($pieces > 0) {
                $pallet->increment('qty', $pieces);
                CollectionBroadcaster::flush($pallet);
            }

            foreach ($arriving as $unit) {
                $unit->update(['pallet_id' => $pallet->id]);
                $this->serials->recordStep($unit, $operator, null, [
                    'workstation_id' => $workstationId ?? $operator->workstation_id,
                    'parameters' => ['event' => 'palletised', 'carton_no' => $carton->carton_no, 'pallet_no' => $pallet->pallet_no],
                ]);
            }
            // Only now are the carton's units on the pallet: its quality is theirs.
            $pallet->recomputeQualityStatus();

            return $carton->fresh();
        }, attempts: 3);
    }

    /**
     * The pallet left: every unit on it is shipped, scrap excepted. Called from
     * the pallet's own status transition so it holds whichever screen ships it.
     */
    public function markPalletShipped(Pallet $pallet, ?User $actor = null): int
    {
        return DB::transaction(function () use ($pallet, $actor) {
            $pallet = Pallet::whereKey($pallet->id)->lockForUpdate()->firstOrFail();
            $units = SerialUnit::where(fn ($q) => $q->where('pallet_id', $pallet->id)
                ->orWhereIn('carton_id', UnitCarton::where('pallet_id', $pallet->id)->select('id')))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $invalid = $units->first(fn (SerialUnit $u) => in_array($u->status, [SerialUnit::STATUS_BLOCKED, SerialUnit::STATUS_SCRAPPED], true));
            if ($invalid) {
                throw new \DomainException("托盘 {$pallet->pallet_no} 包含冻结或报废整机（{$invalid->display_id}），禁止发运。");
            }

            $toShip = $units->filter(fn (SerialUnit $u) => $u->status !== SerialUnit::STATUS_SHIPPED);
            foreach ($toShip as $unit) {
                $unit->update(['status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => $pallet->shipped_at ?? now()]);
                if ($actor) {
                    $this->serials->recordStep($unit, $actor, null, [
                        'parameters' => ['event' => 'shipped', 'pallet_no' => $pallet->pallet_no],
                    ]);
                }
            }

            return $toShip->count();
        });
    }

    /**
     * A loose carton left on a confirmed shipment: its units are shipped the
     * same way a pallet's are, and a held unit keeps its hold.
     */
    public function markCartonShipped(UnitCarton $carton, ?User $actor = null, ?\DateTimeInterface $at = null): int
    {
        Execution::require($carton->status !== UnitCarton::STATUS_CANCELLED, '已作废的包装箱不能发运。');
        app(SalesDispatchService::class)->assertShippingDocument(null, $carton);
        if ($carton->shipped_at === null) {
            $carton->update(['shipped_at' => $at ?? now()]);
        }

        $units = SerialUnit::where('carton_id', $carton->id)
            ->whereNotIn('status', [SerialUnit::STATUS_SCRAPPED, SerialUnit::STATUS_SHIPPED, SerialUnit::STATUS_BLOCKED])
            ->get();

        foreach ($units as $unit) {
            $unit->update(['status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => $at ?? now()]);
            if ($actor) {
                $this->serials->recordStep($unit, $actor, null, [
                    'parameters' => ['event' => 'shipped', 'carton_no' => $carton->carton_no],
                ]);
            }
        }

        return $units->count();
    }
}
