<?php

namespace App\Services\Execution;

use App\Models\ExecutionBadPartCase;
use App\Models\ExecutionMaterialVoucherLine;
use App\Models\LotSequence;
use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\StationTerminal;
use App\Models\User;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Traceability\SerialTraceService;
use App\Support\UnitSerialisation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LotSerialRegistry
{
    public function __construct(
        private MaterialHandoffService $handoff,
        private UnitSerialisation $serialisation,
    ) {}

    public function requiresSerialRegistration(ExecutionMaterialVoucherLine $line, MaterialLot $lot): bool
    {
        if ($line->is_consumable || ($line->supply_mode ?? 'factory_bind') !== 'factory_bind') {
            return false;
        }
        if ((int) $lot->material_id === (int) $line->material_id) {
            return ($line->capture_mode ?? $line->tracking_type ?? $lot->material?->tracking_type) === 'serial';
        }

        return $lot->material?->tracking_type === 'serial';
    }

    /**
     * @param  Collection<int, MaterialLot>  $lots
     * @param  Collection<int, ExecutionMaterialVoucherLine>|null  $voucherLines
     * @param  int[]  $excludeUnitIds  Receipts being considered for reversal.
     * @return array<int, array{available_registered: int, outstanding_binding: float, free_serials: int, serial_deficit: int, registered_count?: int, issued_quantity?: float}>
     */
    public function poolsForLots(?int $tenantId, Collection $lots, ?Collection $voucherLines = null, array $excludeUnitIds = [], bool $includeRegistrationDetails = false): array
    {
        return $this->poolsWithUnitsForLots($tenantId, $lots, $voucherLines, $excludeUnitIds, $includeRegistrationDetails)['pools'];
    }

    /** Inventory needs the same eligible SNs as issue, without repeating the availability queries. */
    public function poolsWithUnitsForLots(?int $tenantId, Collection $lots, ?Collection $voucherLines = null, array $excludeUnitIds = [], bool $includeRegistrationDetails = false): array
    {
        // Stocked semi-finished units and frozen vouchers retain serial tracking after a master change.
        $frozenSerials = $voucherLines?->filter(fn ($line) => $line->tenant_id === $tenantId && ! $line->is_consumable
            && ($line->supply_mode ?? 'factory_bind') === 'factory_bind' && ($line->capture_mode ?? $line->tracking_type) === 'serial')
            ->keyBy('material_id');
        $lotsById = (new EloquentCollection($lots->all()))->loadMissing('material:id,tenant_id,code,name,tracking_type')
            ->filter(fn (MaterialLot $lot) => $lot->tenant_id === $tenantId && $lot->material
                && ($lot->material->tracking_type === 'serial' || isset($frozenSerials[$lot->material_id])
                    || ($lot->extra_data['source'] ?? null) === SemiFinishedStockService::SOURCE))
            ->keyBy('id');
        if ($lotsById->isEmpty()) {
            return ['pools' => [], 'units' => collect()];
        }

        $registered = $this->registered($tenantId, $lotsById);
        $counts = $includeRegistrationDetails
            ? $registered->countBy(fn (SerialUnit $unit) => (int) $unit->extra_data['received_lot_id']) : null;
        $available = $this->availableRegistered($registered)->except($excludeUnitIds);

        return ['pools' => $this->pools($lotsById, $available, $counts), 'units' => $available];
    }

    /** Warehouse reminders follow the live material, never the frozen capture mode of a voucher. */
    public function missingSerialSummaryForLots(?int $tenantId, array $lotIds, array $lotSources = []): array
    {
        $missing = [];
        foreach (array_chunk(array_unique($lotIds), 500) as $ids) {
            $lots = MaterialLot::where('tenant_id', $tenantId)->whereKey($ids)
                ->with('material:id,tenant_id,code,name,tracking_type')->orderBy('id')->get()
                ->filter(fn (MaterialLot $lot) => $lot->material?->tracking_type === 'serial'
                    && $lot->material->tenant_id === $tenantId);
            if ($lots->isEmpty()) {
                continue;
            }
            $stopped = MaterialLotStopService::stoppedLots()->whereIn('l.material_lot_id', $lots->modelKeys())
                ->pluck('l.material_lot_id')->flip();
            $lots = $lots->filter(fn (MaterialLot $lot) => $this->canSupplement($lot, $stopped));
            $pools = $this->poolsForLots($tenantId, $lots, includeRegistrationDetails: true);
            foreach ($lots as $lot) {
                $pool = $pools[$lot->id];
                $capacity = $this->capacity($lot, $pool, $pool['registered_count']);
                $meta = $lotSources[$lot->id] ?? [];
                $sources = $meta['sources'] ?? [];
                // A dispatch alone only reserves issued pieces, not the entire stock of the lot.
                $count = $pool['serial_deficit'];
                if ($count === 0 && (! $sources || array_intersect($sources, ['receiving', 'inventory']))) {
                    $count = $capacity;
                }
                if ($count > 0) {
                    $missing[] = [
                        'lot_id' => $lot->id, 'lot_number' => $lot->lot_number, 'material_id' => $lot->material_id,
                        'material_code' => $lot->material->code, 'material_name' => $lot->material->name,
                        'registered_count' => $pool['registered_count'], 'available_registered' => $pool['available_registered'],
                        'outstanding_binding' => $pool['outstanding_binding'], 'quantity_received' => (float) $lot->quantity_received,
                        'issued_quantity' => $pool['issued_quantity'],
                        'serial_deficit' => $pool['serial_deficit'], 'supplementable_count' => $capacity,
                        'missing_count' => $count, 'can_supplement' => $capacity > 0,
                        'sources' => $sources, 'work_order_nos' => $meta['work_order_nos'] ?? [],
                    ];
                }
            }
        }

        return $missing;
    }

    private function pools(Collection $lotsById, Collection $availableUnits, ?Collection $registeredCounts = null): array
    {
        $lotIds = $lotsById->keys();
        $tenant = $lotsById->first()->tenant_id;
        $registered = $availableUnits->countBy(fn (SerialUnit $unit) => (int) $unit->extra_data['received_lot_id']);
        // Issued pieces reserve a serial even while the transfer is awaiting signature.
        $transfers = DB::table('execution_transfers as t')
            ->leftJoin('execution_material_voucher_lines as l', 'l.id', '=', 't.voucher_line_id')
            ->whereIn('t.material_lot_id', $lotIds)
            ->where(fn ($q) => $q->whereNotNull('t.requires_serial')->orWhereNull('l.id')->orWhere(fn ($line) => $line
                ->where('l.is_consumable', false)
                ->where(fn ($mode) => $mode->whereNull('l.supply_mode')->orWhere('l.supply_mode', 'factory_bind'))))
            ->get(['t.material_lot_id', 't.requires_serial', 't.quantity', 't.signed_at', 't.received_qty',
                't.supplemented_qty', 't.written_off_qty', 't.returned_qty', 'l.material_id as line_material_id',
                'l.tracking_type as line_tracking_type', 'l.capture_mode as line_capture_mode']);
        $netIssued = [];
        foreach ($transfers as $row) {
            $requiresSerial = $row->requires_serial;
            if ($requiresSerial === null && (int) $row->line_material_id === (int) $lotsById[$row->material_lot_id]->material_id) {
                $requiresSerial = ($row->line_capture_mode ?? $row->line_tracking_type ?? 'serial') === 'serial';
            }
            if ($requiresSerial !== null && ! (bool) $requiresSerial) {
                continue;
            }
            $amounts = $this->handoff->transferDecimilliunits($row);
            $netIssued[$row->material_lot_id] = ($netIssued[$row->material_lot_id] ?? 0)
                + max(0, $amounts['issued'] - $amounts['written_off'] - $amounts['returned']);
        }
        // A batch-only installation from a shared lot cannot discharge another line's SN reservation.
        $used = SerialUnitComponent::where('tenant_id', $tenant)->whereIn('material_lot_id', $lotIds)
            ->where(fn ($q) => $q->whereNull('captured_tracking_type')->orWhere('captured_tracking_type', 'serial'))
            ->where(fn ($q) => $q->whereNull('unbound_at')->orWhere('restores_lot_quota', false))
            ->selectRaw('material_lot_id, SUM(quantity) as used_qty')->groupBy('material_lot_id')
            ->pluck('used_qty', 'material_lot_id');
        // Removed components already retain their binding debit. Only unmounted cases add a debit here.
        $quarantined = $this->unmountedQuarantine($tenant, $lotIds)
            ->where(fn ($q) => $q->whereNull('quarantine_disposition')->orWhere('quarantine_disposition', '!=', 'reinspected_ok'))
            ->selectRaw('material_lot_id, SUM(quantity) as used_qty')->groupBy('material_lot_id')
            ->pluck('used_qty', 'material_lot_id');
        foreach ($quarantined as $lotId => $quantity) {
            $used[$lotId] = $used->get($lotId, 0) + $quantity;
        }

        $pools = [];
        foreach ($lotIds as $id) {
            $available = $registered->get($id, 0);
            $outstanding = max(0.0, round(($netIssued[$id] ?? 0) / 10000 - (float) $used->get($id, 0), 4));
            $ceilOutstanding = (int) ceil($outstanding);
            $pools[$id] = [
                'available_registered' => $available,
                'outstanding_binding' => $outstanding,
                'free_serials' => max(0, $available - $ceilOutstanding),
                'serial_deficit' => max(0, $ceilOutstanding - $available),
            ];
            if ($registeredCounts !== null) {
                $pools[$id]['registered_count'] = $registeredCounts->get($id, 0);
                $pools[$id]['issued_quantity'] = ($netIssued[$id] ?? 0) / 10000;
            }
        }

        return $pools;
    }

    /** Include already installed and unavailable components when limiting further registrations. */
    private function registered(?int $tenantId, Collection $lotsById): Collection
    {
        // SQLite distinguishes JSON numbers from strings. Older receipts can contain either.
        $ids = $lotsById->keys();

        return SerialUnit::where('tenant_id', $tenantId)
            ->whereIn('material_id', $lotsById->pluck('material_id')->unique())
            ->whereIn('extra_data->received_lot_id', $ids->concat($ids->map(fn ($id) => (string) $id)))
            ->whereNotNull('serial_no')->orderBy('id')
            ->get(['id', 'tenant_id', 'serial_no', 'material_id', 'status', 'extra_data', 'created_at'])
            ->filter(function (SerialUnit $unit) use ($lotsById) {
                $id = filter_var($unit->extra_data['received_lot_id'] ?? null, FILTER_VALIDATE_INT);

                return $id !== false && isset($lotsById[$id]) && (int) $unit->material_id === (int) $lotsById[$id]->material_id;
            })->keyBy('id')->toBase();
    }

    private function unmountedQuarantine(?int $tenant, Collection $lotIds): Builder
    {
        return ExecutionBadPartCase::where('tenant_id', $tenant)->whereIn('material_lot_id', $lotIds)
            ->whereNull('removed_component_id')->whereNotNull('quarantine_scanned_at')
            ->where(fn ($q) => $q->whereNull('capture_mode')->orWhere('capture_mode', 'serial'))
            ->where('status', '!=', ExecutionBadPartCase::CANCELLED);
    }

    /**
     * Engineering changes can freeze a card without changing the unit's completed status.
     * Use the same receipt and clearance checks at issue, installation and final inspection.
     *
     * @return Collection<int, int> Released receipt lot IDs keyed by serial unit ID.
     */
    public static function releasedSemiFinishedLots(?int $tenantId, Collection $unitIds): Collection
    {
        if ($unitIds->isEmpty()) {
            return collect();
        }

        $released = DB::table(SemiFinishedStockService::RECEIPTS.' as r')
            ->join('execution_cards as c', 'c.id', '=', 'r.card_id')
            ->join('serial_units as u', 'u.id', '=', 'r.serial_unit_id')
            ->where('r.tenant_key', $tenantId ?? 0)->where('u.tenant_id', $tenantId)
            ->whereColumn('c.serial_unit_id', 'r.serial_unit_id')->whereColumn('c.work_order_id', 'r.work_order_id')
            ->whereColumn('u.material_id', 'r.material_id')->where('u.status', SerialUnit::STATUS_COMPLETED)
            ->whereIntegerInRaw('r.serial_unit_id', $unitIds)
            ->whereNotExists(fn ($q) => $q->from('execution_holds as h')->whereColumn('h.batch_id', 'c.batch_id')
                ->whereNull('h.cleared_at')->where(fn ($hold) => $hold->whereNull('h.card_id')->orWhereColumn('h.card_id', 'c.id')))
            ->pluck('r.material_lot_id', 'r.serial_unit_id');

        // Preserve the original receipt and hold checks. A released recovery
        // changes the physical lot for this SN, never the production receipt.
        if ($released->isNotEmpty()) {
            $recoveries = DB::table('execution_component_recoveries as r')
                ->join('serial_unit_components as b', 'b.id', '=', 'r.binding_id')
                ->join('material_lots as l', 'l.id', '=', 'r.recovered_lot_id')
                ->join('serial_units as u', 'u.id', '=', 'b.component_serial_unit_id')
                ->whereIn('u.id', $released->keys())->where('b.tenant_id', $tenantId)
                ->where('l.tenant_id', $tenantId)->whereNull('l.deleted_at')
                ->whereColumn('l.material_id', 'u.material_id')->where('r.decision', 'released')
                ->orderBy('r.id')->get(['u.id', 'u.extra_data', 'r.recovered_lot_id']);
            foreach ($recoveries as $recovery) {
                $current = json_decode($recovery->extra_data ?? '{}', true)['received_lot_id'] ?? null;
                if ((int) $current === $recovery->recovered_lot_id) {
                    $released->put($recovery->id, $recovery->recovered_lot_id);
                }
            }
        }

        return $released;
    }

    private function availableRegistered(Collection $registered): Collection
    {
        $completed = $registered->where('status', SerialUnit::STATUS_COMPLETED);
        if ($completed->isEmpty()) {
            return collect();
        }

        $unitIds = $completed->keys();
        $installed = SerialUnitComponent::whereNull('unbound_at')
            ->whereIn('component_serial_unit_id', $unitIds)->pluck('component_serial_unit_id');
        $unavailable = DB::table('execution_component_recoveries as r')
            ->join('serial_unit_components as b', 'b.id', '=', 'r.binding_id')
            ->whereIn('b.component_serial_unit_id', $unitIds)->whereNotNull('r.removed_at')
            ->where(fn ($q) => $q->whereNull('r.decision')->orWhere('r.decision', 'rejected'))
            ->pluck('b.component_serial_unit_id');
        // All candidates are completed, so the non-terminal check in holds() is satisfied.
        $held = MaterialLotStopService::heldUnits()->whereIn('u.serial_unit_id', $unitIds)->pluck('u.serial_unit_id');
        $semiFinished = $completed->filter(fn ($unit) => ! empty($unit->extra_data['semi_finished_location_id']));
        $released = self::releasedSemiFinishedLots($completed->first()->tenant_id, $semiFinished->keys());
        $frozen = $semiFinished->filter(fn ($unit) => $released->get($unit->id) !== (int) $unit->extra_data['received_lot_id'])->keys();

        return $this->withoutQuarantinedParts($completed->except([...$installed, ...$unavailable, ...$held, ...$frozen]));
    }

    /** A direct scan must respect the same exclusion as the lot's available serial pool. */
    public function isQuarantined(SerialUnit $part): bool
    {
        return ! empty($part->extra_data['received_lot_id']) && $this->withoutQuarantinedParts(collect([$part]))->isEmpty();
    }

    private function withoutQuarantinedParts(Collection $parts): Collection
    {
        if ($parts->isEmpty()) {
            return $parts;
        }
        $lotIds = $parts->pluck('extra_data.received_lot_id')->unique();
        $quarantined = $this->unmountedQuarantine($parts->first()->tenant_id, $lotIds)
            ->where(fn ($q) => $q->whereNull('quarantine_disposition')->orWhereIn('quarantine_disposition', ['scrapped', 'returned_to_supplier']))
            ->whereNotNull('defective_identifier')->get(['material_lot_id', 'defective_identifier']);
        $excluded = [];
        foreach ($quarantined as $case) {
            $sn = mb_strtoupper((string) $this->serialisation->normalize($case->defective_identifier));
            $excluded[$case->material_lot_id][$sn] = true;
        }

        return $parts->reject(function (SerialUnit $unit) use ($excluded) {
            $lotId = (int) $unit->extra_data['received_lot_id'];

            return isset($excluded[$lotId]) && isset($excluded[$lotId][mb_strtoupper((string) $this->serialisation->normalize($unit->serial_no))]);
        });
    }

    private function lotState(MaterialLot $lot, bool $frozenSerial = false): array
    {
        $this->assertSerialMaterial($lot, $frozenSerial);
        $lots = collect([$lot->id => $lot]);
        $registered = $this->registered($lot->tenant_id, $lots);
        $available = $this->availableRegistered($registered);
        $pool = $this->pools($lots, $available)[$lot->id];

        return [$registered, $available, $pool];
    }

    public function listForLot(MaterialLot $lot): array
    {
        [$registered, $available, $pool] = $this->lotState($lot);

        return [
            'lot_id' => $lot->id, 'lot_number' => $lot->lot_number, 'status' => $lot->status,
            'material_id' => $lot->material_id, 'material_code' => $lot->material->code, 'material_name' => $lot->material->name,
            'quantity_received' => $lot->quantity_received, 'quantity_available' => $lot->quantity_available,
            'registered_count' => $registered->count(),
            'supplementable_count' => $this->canSupplement($lot) ? $this->capacity($lot, $pool, $registered->count()) : 0,
            'pool' => $pool, ...$pool,
            'serials' => $registered->map(fn (SerialUnit $unit) => [
                'id' => $unit->id, 'serial_no' => $unit->serial_no, 'status' => $unit->status,
                'available' => $available->has($unit->id), 'created_at' => $unit->created_at?->toIso8601String(),
                'registered_at_station' => (bool) ($unit->extra_data['registered_at_station'] ?? false),
                'auto_generated' => (bool) ($unit->extra_data['auto_generated'] ?? false),
                'delivery_note_no' => $unit->extra_data['delivery_note_no'] ?? null,
                'external_source' => $unit->extra_data['external_source'] ?? null,
            ])->values()->all(),
        ];
    }

    private function assertSerialMaterial(MaterialLot $lot, bool $frozenSerial = false): void
    {
        Execution::require($lot->material && $lot->material->tenant_id === $lot->tenant_id
            && ($frozenSerial || $lot->material->tracking_type === 'serial'),
            '仅序列号跟踪物料可登记零件 SN。');
    }

    private function canSupplement(MaterialLot $lot, ?Collection $stopped = null): bool
    {
        return in_array($lot->status, [MaterialLot::STATUS_RECEIVED, MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)
            && ! $lot->isExpired() && ! ($stopped?->has($lot->id) ?? MaterialLotStopService::isStopped($lot->id));
    }

    private function capacity(MaterialLot $lot, array $pool, int $registered): int
    {
        // Every manufactured unit already has its own production record and SN.
        if (($lot->extra_data['source'] ?? null) === SemiFinishedStockService::SOURCE) {
            return 0;
        }
        $received = (int) $lot->quantity_received;
        // A dispatch-only lot has no receipt. Installed pieces have already left outstanding_binding.
        if ($received === 0 && ($lot->extra_data['source'] ?? null) === 'erp_dispatch') {
            return $pool['serial_deficit'];
        }

        return max(0, max($received, (int) ceil($pool['outstanding_binding'])) - $registered);
    }

    public function serialsForLabels(MaterialLot $lot, ?array $serials = null): Collection
    {
        $this->assertSerialMaterial($lot);
        $units = $this->registered($lot->tenant_id, collect([$lot->id => $lot]));
        if ($serials !== null) {
            $selected = $this->normalize($serials);
            $units = $units->whereInStrict('serial_no', $selected);
            Execution::require($units->count() === count($selected), '所选零件序列号重复或不属于当前批次。');
        }

        return $units->values();
    }

    /** @return Collection<int, SerialUnit> */
    public function supplementLotSerials(
        MaterialLot $lot,
        array $serials = [],
        ?int $autoGenerateCount = null,
        ?User $actor = null,
        ?string $externalSource = null,
        ?string $deliveryNoteNo = null,
    ): Collection {
        abort_if($actor && $actor->tenant_id !== $lot->tenant_id, 404);

        return DB::transaction(function () use ($lot, $serials, $autoGenerateCount, $actor, $externalSource, $deliveryNoteNo) {
            $locked = MaterialLot::where('tenant_id', $lot->tenant_id)->lockForUpdate()->findOrFail($lot->id);

            return $this->supplementLocked($locked, $serials, $autoGenerateCount, [
                'registered_by_id' => $actor?->id, 'external_source' => $externalSource, 'delivery_note_no' => $deliveryNoteNo,
            ]);
        }, 3);
    }

    /** Allocate and register in one transaction, including the sequence advance. */
    public function generateSerialsForLot(MaterialLot $lot, int $count, ?User $actor = null, ?string $externalSource = null, ?string $deliveryNoteNo = null): Collection
    {
        return $this->supplementLotSerials($lot, [], $count, $actor, $externalSource, $deliveryNoteNo);
    }

    /** Caller holds the lot lock in the import transaction. A split dispatch uses its first transfer ID. */
    public function recordErpSerials(MaterialLot $lot, array $row, string $documentKey, bool $frozenSerial = false): void
    {
        $extra = $lot->extra_data ?? [];
        $source = array_filter([
            'external_source' => $row['external_source'] ?? null, 'delivery_note_no' => $row['delivery_note_no'] ?? null,
        ], fn ($value) => $value !== null);
        if (! empty($row['serials'])) {
            $serials = $this->normalize($row['serials']);
            Execution::require(count($serials) <= (float) $row['quantity'], '零件序列号数量不能超过本行单据数量。');
            $this->supplementLocked($lot, $serials, null, [
                ...$source, 'erp_receipt_no' => $row['erp_receipt_no'] ?? null, 'erp_external_key' => $row['external_reference'] ?? null,
            ], dispatch: isset($row['external_reference']), frozenSerial: $frozenSerial);
            // Keep the original set independent of later warehouse additions, binding and recovery.
            $extra['erp_serial_digests'][$documentKey] = hash('sha256', Execution::json($serials));
        }
        if ($source || ! empty($row['serials'])) {
            $lot->update(['extra_data' => [...$extra, ...$source]]);
        }
    }

    /** Only units created by these dispatches belong to the reversal. Receipts and later supplements stay intact. */
    public function rollbackErpSerials(MaterialLot $lot, Collection $transfers, bool $apply = false): void
    {
        Execution::require(! $apply || DB::transactionLevel() > 0, '零件序列号只能随发料批次一起回退。');
        Execution::require($transfers->isNotEmpty() && $transfers->every(fn ($t) => $t->material_lot_id === $lot->id
            && $t->issued_source === 'erp' && $t->erp_sync_batch_id && filled($t->erp_external_key)), '发料批次与零件序列号来源不符。');
        $units = SerialUnit::where('tenant_id', $lot->tenant_id)
            ->whereIn('extra_data->received_lot_id', [$lot->id, (string) $lot->id])
            ->whereIn('extra_data->erp_external_key', $transfers->pluck('erp_external_key')->uniqueStrict())
            ->orderBy('id')->when($apply, fn ($q) => $q->lockForUpdate())->get();
        $message = '本批同步的零件 SN 已被整机绑定或占用，请先撤销误绑后再回退。';
        if ($units->isNotEmpty()) {
            $ids = $units->modelKeys();
            Execution::require(($lot->extra_data['source'] ?? null) !== SemiFinishedStockService::SOURCE
                && $units->every(fn ($u) => $u->material_id === $lot->material_id && $u->status === SerialUnit::STATUS_COMPLETED
                    && ! $u->work_order_id && ! $u->batch_id && ! $u->carton_id && ! $u->pallet_id
                    && empty($u->extra_data['semi_finished_location_id'])), $message);
            // Recoveries reference bindings, including historical, unbound components.
            Execution::require(! DB::table('serial_unit_components')->whereIntegerInRaw('serial_unit_id', $ids)
                ->orWhereIntegerInRaw('component_serial_unit_id', $ids)->exists(), $message);
            foreach (['execution_cards', 'execution_lot_stop_units', SemiFinishedStockService::RECEIPTS] as $table) {
                Execution::require(! DB::table($table)->whereIntegerInRaw('serial_unit_id', $ids)->exists(), $message);
            }
            Execution::require(! ExecutionBadPartCase::withTrashed()->where('tenant_id', $lot->tenant_id)
                ->where(fn ($q) => $q->whereIntegerInRaw('serial_unit_id', $ids)
                    ->orWhere(fn ($q) => $q->where('material_lot_id', $lot->id)
                        ->whereIn('defective_identifier', $units->pluck('serial_no'))))->exists(), $message);
            if ($apply) {
                DB::table('execution_identifiers')->where('tenant_key', $lot->tenant_id ?? 0)->whereIntegerInRaw('serial_unit_id', $ids)->delete();
                SerialUnit::where('tenant_id', $lot->tenant_id)->whereIntegerInRaw('id', $ids)->delete();
            }
        }
        if ($apply && isset($lot->extra_data['erp_serial_digests'])) {
            $extra = $lot->extra_data;
            foreach ($transfers as $transfer) {
                unset($extra['erp_serial_digests']['dispatch:'.$transfer->id]);
            }
            $lot->update(['extra_data' => $extra]);
        }
    }

    public function assertErpReplayMatches(MaterialLot $lot, string $documentKey, array $serials): void
    {
        $saved = $lot->extra_data['erp_serial_digests'][$documentKey] ?? null;
        $incoming = $serials === [] ? null : hash('sha256', Execution::json($this->normalize($serials)));
        Execution::require($incoming === $saved, '同一 ERP 凭据的零件序列号与首笔不一致。');
    }

    private function supplementLocked(
        MaterialLot $lot,
        array $serials,
        ?int $generate,
        array $extra,
        bool $dispatch = false,
        bool $frozenSerial = false,
    ): Collection {
        Execution::require($this->canSupplement($lot), '该批次已隔离、拒收、过期或停用，不能补录零件序列号。');
        Execution::require(($serials === []) === ($generate !== null), '请在手工补录和自动生成中选择一种方式。');
        $count = $generate ?? count($serials);
        Execution::require($count >= 1 && $count <= 500, '每次可登记 1 至 500 个零件序列号。');

        [$registered, $available, $pool] = $this->lotState($lot, $frozenSerial);
        $capacity = $this->capacity($lot, $pool, $registered->count());
        if ($dispatch) {
            // Inbound and dispatch feeds may describe the same physical parts.
            $serials = array_values(array_diff($serials, $available->pluck('serial_no')->all()));
            $count = count($serials);
            if ($count === 0) {
                return collect();
            }
        }
        if ($extra['registered_at_station'] ?? false) {
            // Recheck both the shared pool and this order's allowance under the lot lock.
            $orderId = $extra['station_work_order_id'];
            $pending = $this->pendingStationSerials($available, $orderId);
            $capacity = min($capacity, $pool['serial_deficit'], $this->stationAllowance(
                $orderId, $lot->id, $this->handoff->netSigned($orderId, $lot->id), $pending->get($lot->id, 0)
            ));
        }
        Execution::require($count <= $capacity, "该批次最多还可补录 {$capacity} 个零件序列号。");
        $normalized = $this->normalize($generate === null ? $serials : $this->allocateSerials($lot, $generate));
        $this->assertUnused($lot->tenant_id, $normalized);

        return $this->register($lot, $normalized, [
            'revision' => $this->handoff->revision($lot), 'auto_generated' => $generate !== null,
            ...array_filter([
                ...$extra,
                'external_source' => $extra['external_source'] ?? $lot->extra_data['external_source'] ?? null,
                'delivery_note_no' => $extra['delivery_note_no'] ?? $lot->extra_data['delivery_note_no'] ?? null,
            ], fn ($value) => $value !== null),
        ]);
    }

    private function allocateSerials(MaterialLot $lot, int $count): array
    {
        $sequence = LotSequence::where('tenant_id', $lot->tenant_id)->where('purpose', LotSequence::PURPOSE_MATERIAL_SERIAL)
            ->whereNull('product_type_id')
            ->where(fn ($q) => $q->where('material_id', $lot->material_id)->orWhereNull('material_id'))
            ->orderByRaw('case when material_id is null then 1 else 0 end')->orderBy('id')->lockForUpdate()->first();
        if ($sequence) {
            return array_map(fn () => $sequence->generateNext(), range(1, $count));
        }

        // Different lots of the same material share the fallback counter, even without a sequence row.
        $prefix = $this->serialisation->normalize('MSN-'.$lot->material->code.'-'.now()->format('ymd').'-');
        Execution::require(mb_strlen($prefix) <= 96, '物料编码过长，请配置专用零件序列号规则。');
        if (DB::getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['material-serial:'.$lot->tenant_id.':'.$prefix]);
        }
        $range = [$prefix.'0001', $prefix.'9999'];
        $units = SerialUnit::where('tenant_id', $lot->tenant_id);
        $taken = (clone $units)->whereBetween('serial_no', $range)->pluck('serial_no')
            ->concat($units->whereBetween('psn', $range)->pluck('psn'))
            ->concat(DB::table('execution_identifiers')->where('tenant_key', $lot->tenant_id ?? 0)
                ->whereBetween('identifier', $range)->pluck('identifier'))->flip();
        $serials = [];
        for ($number = 1; $number <= 9999 && count($serials) < $count; $number++) {
            $sn = $prefix.sprintf('%04d', $number);
            if (! $taken->has($sn)) {
                $serials[] = $sn;
            }
        }
        Execution::require(count($serials) === $count, '当日默认零件序列号已不足，请配置专用发号规则。');

        return $serials;
    }

    private function pendingStationSerials(Collection $available, int $orderId): Collection
    {
        $station = $available->filter(fn (SerialUnit $part) => ! empty($part->extra_data['registered_at_station']));
        // Older station labels recorded only the parent unit.
        $legacy = $station->whereNull('extra_data.station_work_order_id')->pluck('extra_data.station_parent_unit_id')->filter()->unique();
        $parents = $legacy->isEmpty() ? [] : SerialUnit::where('tenant_id', $station->first()->tenant_id)
            ->where('work_order_id', $orderId)->whereKey($legacy->all())->pluck('id')->flip()->all();

        return $station->filter(fn (SerialUnit $part) => isset($part->extra_data['station_work_order_id'])
            ? (int) $part->extra_data['station_work_order_id'] === $orderId
            : isset($parents[(int) ($part->extra_data['station_parent_unit_id'] ?? 0)]))
            ->countBy(fn (SerialUnit $part) => (int) $part->extra_data['received_lot_id']);
    }

    private function stationAllowance(int $orderId, int $lotId, float $signed, int $pending): int
    {
        $balance = MaterialHandoffService::decimilliunits($signed)
            - MaterialHandoffService::decimilliunits($this->handoff->used($orderId, $lotId));

        return max(0, intdiv($balance, 10000) - $pending);
    }

    /** Read-only hint for a terminal scan. Never turn a known unit, lot or stock code into a new component. */
    public function inspectJitCandidate(SerialUnit $unit, array $job, ?string $code = null, ?int $materialId = null, ?int $lotId = null): ?array
    {
        if (! ($job['mine'] ?? false) || ($job['next']['kind'] ?? null) !== 'material'
            || ($job['unit'] ?? null) !== $unit->id || ($job['order_id'] ?? null) !== $unit->work_order_id) {
            return null;
        }
        $sn = $this->serialisation->normalize($code);
        if ($code !== null && (blank($sn) || mb_strlen($code) > 100 || PreassemblyInventory::isStockCode($sn)
            || $this->taken($unit->tenant_id, [$sn])->isNotEmpty()
            || MaterialLot::where('tenant_id', $unit->tenant_id)
                ->whereRaw("UPPER(REPLACE(lot_number, ' ', '')) = ?", [strtoupper(str_replace(' ', '', $sn))])->exists())) {
            return null;
        }

        $missing = collect($job['next']['materials'])->filter(fn ($item) => Execution::captureMode($item) === 'serial'
            && ! $item['invalid'] && $item['required'] >= $item['installed'] + 1
            && ($materialId === null || (int) $item['id'] === $materialId));
        if ($missing->isEmpty()) {
            return null;
        }
        $signed = $this->handoff->signedLots($unit->work_order_id)->filter(fn ($qty) => (float) $qty >= 1);
        $lots = MaterialLot::where('tenant_id', $unit->tenant_id)->whereIn('id', $signed->keys())
            ->when($lotId !== null, fn ($q) => $q->whereKey($lotId))
            ->whereIn('material_id', $missing->pluck('id'))->with('material')
            ->whereHas('material', fn ($q) => $q->where('tenant_id', $unit->tenant_id))
            ->whereIn('status', [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED])
            ->whereNotIn('id', MaterialLotStopService::stoppedLots())->orderBy('id')->get()->keyBy('id');
        if ($lots->isEmpty()) {
            return null;
        }
        $registered = $this->registered($unit->tenant_id, $lots);
        $available = $this->availableRegistered($registered);
        $pending = $this->pendingStationSerials($available, $unit->work_order_id);
        $pools = $this->pools($lots, $available);
        $counts = $registered->countBy(fn (SerialUnit $part) => (int) $part->extra_data['received_lot_id']);
        $candidates = [];
        foreach ($lots as $lot) {
            $pool = $pools[$lot->id];
            if (! $pool['serial_deficit'] || ! $this->capacity($lot, $pool, $counts->get($lot->id, 0)) || $lot->isExpired()) {
                continue;
            }
            $allowance = $this->stationAllowance($unit->work_order_id, $lot->id, $signed->get($lot->id), $pending->get($lot->id, 0));
            if ($allowance === 0) {
                continue;
            }
            $revision = $this->handoff->revision($lot);
            if ($missing->contains(fn ($item) => (int) $item['id'] === $lot->material_id && $item['revision'] === $revision)) {
                $candidates[] = [
                    'lot_id' => $lot->id, 'lot_number' => $lot->lot_number, 'material_id' => $lot->material_id,
                    'material_code' => $lot->material->code, 'material_name' => $lot->material->name,
                    'revision' => $revision, 'serial_deficit' => min($pool['serial_deficit'], $allowance),
                ];
            }
        }

        return $candidates === [] ? null : ['serial_no' => $sn, 'candidates' => $candidates];
    }

    public function registerJitAtStation(StationTerminal $terminal, User $actor, array $data): array
    {
        Execution::require(filled($data['serial_no'] ?? null), '请扫描未登记的零件序列号。');

        return $this->registerAtStation($terminal, $actor, $data, generate: false);
    }

    public function generateAndRegisterAtStation(StationTerminal $terminal, User $actor, array $data): array
    {
        return $this->registerAtStation($terminal, $actor, $data, generate: true);
    }

    public static function canGenerateAtStation(User $actor): bool
    {
        return $actor->hasAnyRole(['Admin', 'Supervisor']) || Execution::can($actor, Execution::SUPERVISE) || Execution::can($actor, Execution::QUALITY);
    }

    private function generationApprover(StationTerminal $terminal, User $actor, array $data): User
    {
        if (self::canGenerateAtStation($actor)) {
            return $actor;
        }
        abort_unless(isset($data['badge_code'], $data['quality_method'], $data['quality_credential']), 403, '请由主管或质量员刷卡并核验个人凭据。');
        $badges = app(StationBadgeAccess::class);
        $kind = $data['kind'] ?? null;
        if ($kind === null) {
            $owner = $badges->signingUser($actor->tenant_id, $data['badge_code'], secondary: true);
            $kind = $owner && Execution::can($owner, Execution::QUALITY) ? 'ipqc' : 'supervisor';
        }
        Execution::require(in_array($kind, ['supervisor', 'ipqc'], true), '次签人须为主管或质量员。');
        $signer = $badges->secondarySigner($terminal, [
            'method' => 'badge', 'badge_code' => $data['badge_code'], 'kind' => $kind,
        ]);

        return app(UnitQualitySignature::class)->verifyInspectionCredential(
            $actor, $signer->id, $data['quality_method'], $data['quality_credential']
        );
    }

    private function registerAtStation(StationTerminal $terminal, User $actor, array $data, bool $generate): array
    {
        Execution::authorize($actor, Execution::OPERATE);
        abort_unless($actor->isUserAccount() && ! $actor->force_password_change && $terminal->tenant_id === $actor->tenant_id
            && $terminal->active_user_id === $actor->id && filled($terminal->session_id)
            && (! isset($data['station_id']) || (int) $data['station_id'] === $terminal->workstation_id), 403);
        $approver = $generate ? $this->generationApprover($terminal, $actor, $data) : null;

        return app(LinesideWarehouseService::class)->transaction(function () use ($terminal, $actor, $data, $generate, $approver) {
            $station = $terminal->workstation;
            $parent = SerialUnit::where('tenant_id', $actor->tenant_id)->findOrFail($data['unit_id']);
            $order = Execution::order((int) $parent->work_order_id, $actor, shiftSupport: true);
            abort_unless($order->line_id === $station->line_id && $order->execution_release_id, 404);
            $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)
                ->lockForUpdate()->findOrFail($parent->id);
            $unit->setRelation('workOrder', $order);
            $job = app(StationTerminalWork::class)->forUnit($unit, $station, $actor, (int) $data['step'], hash('sha256', $terminal->session_id));
            abort_unless($job && $job['step'] === (int) $data['step'] && $job['cycle'] === (int) $data['cycle']
                && $job['release'] === (int) $data['release'], 409, '当前工序、轮次或工单版本已变化，请重新扫描本台实物。');
            Execution::require($job['mine'], '请先扫描本台实物编号开始或接手作业。');
            $candidate = $this->inspectJitCandidate($unit, $job, $generate ? null : $data['serial_no'],
                $data['material_id'] ?? null, $data['lot_id'] ?? null);
            Execution::require($candidate !== null, '条码已登记或当前工序没有已签收且缺少序列号的匹配批次。');
            Execution::require(count($candidate['candidates']) === 1, '存在多个缺码批次，请选择本件实际物料和来源批次。');
            $choice = $candidate['candidates'][0];
            $lot = MaterialLot::where('tenant_id', $actor->tenant_id)->where('material_id', $choice['material_id'])
                ->lockForUpdate()->findOrFail($choice['lot_id']);
            $lot->assertUsableForProduction(allowConsumed: true);
            // A live downgrade can only be overridden by this card's frozen, matching BOM line.
            $frozenSerial = $lot->material?->tracking_type !== 'serial'
                && collect(Execution::directBom(Execution::plan($job['release'])))->contains(fn ($row) => (int) $row['step'] === $job['step']
                    && (int) $row['id'] === $lot->material_id && $row['revision'] === $this->handoff->revision($lot)
                    && Execution::requiresMaterialBinding($row) && Execution::captureMode($row) === 'serial');
            $component = $this->supplementLocked($lot, $generate ? [] : [$candidate['serial_no']], $generate ? 1 : null, [
                'registered_at_station' => true, 'registered_by_id' => $actor->id, 'workstation_id' => $station->id,
                'station_parent_unit_id' => $unit->id, 'station_work_order_id' => $order->id, 'authorized_by_id' => $approver?->id,
            ], frozenSerial: $frozenSerial)->sole();
            $context = ['workstation_id' => $station->id, 'step_number' => $job['step'], 'quantity' => 1, 'reject_duplicate' => true];
            $binding = null;
            if ($generate) {
                // The operator must affix the printed label and scan it before installation.
                app(UnitProductionService::class)->verifyBinding($unit, $lot, $component, $context, $actor, false, shiftSupport: true);
            } else {
                $binding = app(SerialTraceService::class)->bindComponent($unit, $component->serial_no, $actor, $context, shiftSupport: true);
                Execution::require($binding->component_serial_unit_id === $component->id, '零件序列号登记与绑定结果不一致。');
            }

            return [
                'unit_id' => $unit->id, 'lot_id' => $lot->id, 'material_id' => $lot->material_id,
                'serial_unit_id' => $component->id, 'serial_no' => $component->serial_no,
                'binding_id' => $binding?->id, 'bound' => $binding !== null, 'authorized_by_id' => $approver?->id,
            ];
        }, 3);
    }

    /** The caller holds the lot lock through dispatch and registration. */
    public function prepareForIssue(MaterialLot $lot, ExecutionMaterialVoucherLine $line, float $quantity, array $rawSerials): array
    {
        $semiFinished = ($lot->extra_data['source'] ?? null) === SemiFinishedStockService::SOURCE;
        if (! $this->requiresSerialRegistration($line, $lot)) {
            Execution::require(! $semiFinished, '库存半成品须按逐件绑定 SN 的物料明细发料。');
            Execution::require($rawSerials === [], '仅需逐台绑码的序列号物料需要录入零件 SN。');

            return [];
        }
        Execution::require((float) (int) $quantity === $quantity && (int) $quantity >= 1, '序列号物料发料数量须为正整数。');
        abort_unless($line->tenant_id === $lot->tenant_id, 404);
        $frozenSerial = (int) $lot->material_id === (int) $line->material_id && ($line->capture_mode ?? $line->tracking_type) === 'serial';
        [, , $pool] = $this->lotState($lot, $frozenSerial);
        $missing = max(0, (int) ceil(round($pool['outstanding_binding'] + $quantity, 4)) - $pool['available_registered']);
        if ($missing === 0) {
            Execution::require($rawSerials === [], '该批次已登记足够零件序列号，无需重复录入。');

            return [];
        }

        Execution::require(! $semiFinished, '本批次可用半成品 SN 不足，请核对入库或冻结记录，不能补录。');
        $normalized = $this->normalize($rawSerials);
        Execution::require(count($normalized) === $missing, "该核心件批次（{$lot->lot_number}）缺少零件序列号，发料须补录 {$missing} 个零件 SN。");
        $this->assertUnused($lot->tenant_id, $normalized);

        return $normalized;
    }

    private function taken(?int $tenantId, array $normalized): Collection
    {
        $units = SerialUnit::where('tenant_id', $tenantId);

        return (clone $units)->whereIn('serial_no', $normalized)->pluck('serial_no')
            ->concat($units->whereIn('psn', $normalized)->pluck('psn'))
            ->concat(DB::table('execution_identifiers')->where('tenant_key', $tenantId ?? 0)
                ->whereIn('identifier', $normalized)->pluck('identifier'))->flip();
    }

    private function assertUnused(?int $tenantId, array $normalized): void
    {
        $taken = $this->taken($tenantId, $normalized);
        foreach ($normalized as $sn) {
            Execution::require(! PreassemblyInventory::isStockCode($sn), '零件序列号不能使用预装件库存码格式。');
            Execution::require(! $taken->has($sn), "零件序列号 {$sn} 已登记，请核对后重新录入。");
        }
    }

    public function registerForIssue(MaterialLot $lot, ExecutionMaterialVoucherLine $line, int $transferId, ?string $revision, array $normalizedSerials): void
    {
        $this->register($lot, $normalizedSerials, [
            'revision' => $revision, 'issue_transfer_id' => $transferId,
            'issue_voucher_line_id' => $line->id, 'registered_at_issue' => true,
        ]);
    }

    /** The caller holds the lot lock. Claim in serial order across competing lots. */
    private function register(MaterialLot $lot, array $normalizedSerials, array $extra): Collection
    {
        Execution::require($normalizedSerials === [] || ($lot->extra_data['source'] ?? null) !== SemiFinishedStockService::SOURCE,
            '库存半成品只能使用生产入库时的原始 SN。');
        $created = collect();
        foreach ($normalizedSerials as $sn) {
            try {
                $unit = SerialUnit::create([
                    'serial_no' => $sn, 'tenant_id' => $lot->tenant_id, 'material_id' => $lot->material_id,
                    'status' => SerialUnit::STATUS_COMPLETED,
                    'extra_data' => ['received_lot_id' => $lot->id, ...$extra],
                ]);
            } catch (UniqueConstraintViolationException) {
                // A concurrent issue against another lot may have claimed this SN first.
                throw ValidationException::withMessages(['execution' => "零件序列号 {$sn} 已登记，请核对后重新录入。"]);
            }
            Execution::claim($unit, $sn);
            $created->push($unit);
        }

        return $created;
    }

    public function assertReplayMatches(MaterialLot $lot, int $transferId, array $rawSerials): void
    {
        $incoming = $this->normalize($rawSerials);
        $saved = SerialUnit::where('tenant_id', $lot->tenant_id)->where('material_id', $lot->material_id)
            ->whereNotNull('extra_data')->get(['serial_no', 'extra_data'])
            ->filter(fn (SerialUnit $unit) => ($unit->extra_data['issue_transfer_id'] ?? null) == $transferId)
            ->pluck('serial_no')->sort(SORT_STRING)->values()->all();
        Execution::require($incoming === $saved, '重复发料的零件序列号与首笔不一致。');
    }

    private function normalize(array $rawSerials): array
    {
        $normalized = [];
        foreach ($rawSerials as $raw) {
            Execution::require(is_string($raw) && mb_strlen($raw) <= 100, '零件序列号须为不超过 100 个字符的字符串。');
            $sn = $this->serialisation->normalize($raw);
            Execution::require($sn !== null && preg_match('/\S/u', $sn) === 1, '零件序列号不能为空或重复。');
            $normalized[] = $sn;
        }

        Execution::require(count($normalized) === count(array_unique($normalized)), '零件序列号不能为空或重复。');
        sort($normalized, SORT_STRING);

        return $normalized;
    }
}
