<?php

namespace App\Services\Traceability;

use App\Models\BatchStep;
use App\Models\ExecutionBadPartCase;
use App\Models\ExecutionUnitShortage;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\Pallet;
use App\Models\ScrapReason;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\UnitCarton;
use App\Models\UnitStepHistory;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\LinesideWarehouseService;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Execution\SemiFinishedStockService;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\StepMaterials;
use App\Services\Execution\UnitLabelService;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\UnitQualityService;
use App\Services\Execution\UnitQualitySignature;
use App\Services\Packaging\UnitPackingService;
use App\Services\Quality\ComponentRecoveryService;
use App\Services\Quality\MaterialLotStopService;
use App\Support\UnitSerialisation;
use App\Sync\CollectionBroadcaster;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Per-unit (serial) genealogy. Registers serialised units and records a
 * "birth certificate" entry each time a unit is processed at a workstation,
 * with a parameter (sensor/measurement) snapshot.
 */
class SerialTraceService
{
    /**
     * Register a new serialised unit (or return the existing one for the serial).
     */
    public function registerUnit(string $serialNo, array $attributes = []): SerialUnit
    {
        // Tenant comes from the global scope on the lookup and from HasTenant on
        // the insert - naming it here would search "tenant X AND tenant NULL".
        if (! empty($attributes['work_order_id']) && WorkOrder::whereKey($attributes['work_order_id'])->whereNotNull('execution_release_id')->exists()) {
            $existing = SerialUnit::where('serial_no', $serialNo)->where('work_order_id', $attributes['work_order_id'])->first();
            Execution::require((bool) $existing, '受控整机须在首站扫描过程码上线，再到末站绑定成品 SN。');

            return $existing;
        }

        return SerialUnit::firstOrCreate(
            ['serial_no' => $serialNo],
            [
                'psn' => $attributes['psn'] ?? null,
                'work_order_id' => $attributes['work_order_id'] ?? null,
                'batch_id' => $attributes['batch_id'] ?? null,
                'material_id' => $attributes['material_id'] ?? null,
                'status' => $attributes['status'] ?? SerialUnit::STATUS_IN_PRODUCTION,
                'produced_at' => $attributes['produced_at'] ?? null,
                'extra_data' => $attributes['extra_data'] ?? null,
            ]
        );
    }

    /**
     * Register a sub-assembly by its own serial where it is made (a board, a
     * module), so the product it goes into later is linked to a unit with a
     * history - not to a bare number. It has no process serial and does not
     * follow the product's serial format; it is complete once registered.
     *
     * @throws BindingException when the serial is already taken
     */
    public function registerSubassembly(string $serialNo, Material $material, WorkOrder $workOrder, User $operator, ?int $workstationId = null): SerialUnit
    {
        $serialNo = app(UnitSerialisation::class)->normalize($serialNo) ?? '';

        return DB::transaction(function () use ($serialNo, $material, $workOrder, $operator, $workstationId) {
            if ($serialNo === '') {
                throw new BindingException(__('Scan the serial number of the sub-assembly.'));
            }
            $owner = SerialUnit::where('serial_no', $serialNo)->lockForUpdate()->first()
                ?? SerialUnit::where('psn', $serialNo)->lockForUpdate()->first();
            if ($owner) {
                throw new BindingException(__('Serial :sn is already registered (:material, order :order).', [
                    'sn' => $serialNo,
                    'material' => $owner->material?->name ?? '—',
                    'order' => $owner->workOrder?->order_no ?? '—',
                ]));
            }

            try {
                $unit = SerialUnit::create([
                    'serial_no' => $serialNo,
                    'material_id' => $material->id,
                    'work_order_id' => $workOrder->id,
                    'status' => SerialUnit::STATUS_COMPLETED,
                    'produced_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                // The same label scanned at two benches at once: one wins, the other is told.
                throw new BindingException(__('Serial :sn is already registered (:material, order :order).', ['sn' => $serialNo, 'material' => '—', 'order' => '—']));
            }
            $this->recordStep($unit, $operator, null, [
                'workstation_id' => $workstationId,
                'parameters' => ['event' => 'subassembly_registered', 'material' => $material->code],
            ]);

            return $unit->fresh();
        });
    }

    /**
     * Record a processing event for a unit at a workstation. The high-precision
     * timestamp guarantees ordering even for sub-second consecutive steps.
     */
    public function recordStep(SerialUnit $unit, User $operator, ?BatchStep $step, array $data = [], bool $deviceReport = false, array $evidence = [], array $report = [], ?int $operationNumber = null): UnitStepHistory
    {
        return DB::transaction(function () use ($unit, $operator, $step, $data, $deviceReport, $evidence, $report, $operationNumber) {
            if ($step && ($unit->workOrder?->execution_release_id || $step->batch->workOrder?->execution_release_id)) {
                Execution::require(false, '该工单必须通过逐台工序入口验证前序、资质和必检项。');
            }
            $entry = $unit->history()->create([
                'batch_step_id' => $step?->id,
                // `exact_workstation`: the caller knows the bench, or knows it is unknown
                // (a tester log from an unregistered station) - no fallback to the operator's.
                'workstation_id' => ! empty($data['exact_workstation'])
                    ? ($data['workstation_id'] ?? null)
                    : ($data['workstation_id'] ?? $step?->workstation_id ?? $operator->workstation_id),
                'operator_id' => $operator->id,
                'parameters' => $data['parameters'] ?? null,
                'result' => $data['result'] ?? null,
                'notes' => $data['notes'] ?? null,
                // An import passes the tester's own time so history reads in the
                // order things happened, not the order files were loaded.
                // Stored in the app's timezone whatever zone the caller's stamp
                // carries (a tester's "…Z"), so history sorts with station rows.
                'processed_at' => ($data['processed_at'] ?? now())->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s.u'),
            ]);

            if ($unit->workOrder?->execution_release_id && ($data['parameters']['event'] ?? '') === 'test') {
                Execution::require($deviceReport, '受控工单的测试记录必须从设备或质量补录入口提交。');
                if (empty($data['skip_fail_policy'])) {
                    app(UnitQualityService::class)->capture($unit, $entry, $operator, $evidence, $report, $operationNumber);
                }

                return $entry;
            }
            // `skip_fail_policy`: a verdict kept as history only (an import of old
            // tester logs), which must not block or scrap units long since shipped.
            if (! $unit->workOrder?->execution_release_id && ($data['result'] ?? null) === 'fail'
                && ($data['parameters']['event'] ?? null) !== 'scrapped' && empty($data['skip_fail_policy'])) {
                $this->applyFailPolicy($unit, $entry, $operator);
            }
            // A hold from failed tests waits for a retest: a pass lifts it (policy
            // `block`) and the unit goes back to where it was - packed units stay
            // packed. A hold someone put on by hand (a non-conformity) is not a
            // test's to lift.
            $unit->refresh();
            // Only a test's pass - not an inspection or step marked "pass" elsewhere.
            if (($data['result'] ?? null) === 'pass' && ($data['parameters']['event'] ?? null) === 'test'
                && $unit->status === SerialUnit::STATUS_BLOCKED
                && ($unit->extra_data['hold']['source'] ?? 'test') !== 'manual'
                && $this->passLiftsHold($unit->extra_data['hold'] ?? [], $entry)) {
                $unit->update([
                    'status' => $unit->packed_at ? SerialUnit::STATUS_COMPLETED : SerialUnit::STATUS_IN_PRODUCTION,
                    'extra_data' => array_diff_key($unit->extra_data ?? [], ['hold' => true]) ?: null,
                ]);
                // The release shows in the history next to the pass that made it.
                $this->recordStep($unit, $operator, null, [
                    'workstation_id' => $entry->workstation_id,
                    'exact_workstation' => true,
                    'processed_at' => $entry->processed_at,
                    'parameters' => array_filter(['event' => 'unblocked', 'hold_source' => 'test', 'released_by' => 'test', 'station' => $entry->parameters['station'] ?? null]),
                ]);
            }
            // A verdict on a unit already on a pallet changes what that pallet may
            // do. Read the pallet from the database: the caller's instance may
            // predate the packing.
            if (($data['result'] ?? null) !== null) {
                $palletId = SerialUnit::whereKey($unit->id)->value('pallet_id');
                if ($palletId && ($pallet = Pallet::find($palletId))) {
                    $pallet->recomputeQualityStatus();
                    CollectionBroadcaster::flush($pallet);
                }
            }

            return $entry;
        });
    }

    /**
     * What a failed verdict does to the unit is the plant's call (settings):
     * scrap at once, count attempts and block once the limit is reached so a
     * retest can still clear it, or just keep the verdict. Scrapped is final.
     */
    private function applyFailPolicy(SerialUnit $unit, UnitStepHistory $entry, User $operator): void
    {
        $settings = app(UnitSerialisation::class);
        $policy = $settings->get('unit_test_fail_policy');

        if ($policy === UnitSerialisation::FAIL_SCRAP) {
            // A late or re-imported log does not scrap a unit that already left (shipped) or is scrapped.
            [$unit, $carton, $pallet] = app(UnitPackingService::class)->lockForRecovery($unit);
            if (! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true)) {
                $unit->update(['status' => SerialUnit::STATUS_SCRAPPED]);
                $this->takeOutOfPacking($unit, $carton, $pallet);
            }

            return;
        }
        if ($policy !== UnitSerialisation::FAIL_BLOCK) {
            return; // record only
        }

        $limit = max(1, (int) $settings->get('unit_test_max_attempts'));

        $fails = $settings->get('unit_test_attempts_scope') === UnitSerialisation::ATTEMPTS_TEST
            ? $this->failsSinceLastPassAt($unit, $entry)
            : $unit->history()->where('result', 'fail')->count();
        if ($fails >= $limit && ! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true)) {
            $unit->refresh();
            $wasBlocked = $unit->status === SerialUnit::STATUS_BLOCKED;
            $unit->update([
                'status' => SerialUnit::STATUS_BLOCKED,
                // A hand-made hold stays what it is; otherwise the tests put it on -
                // remembering which test and when, so only that test's later pass lifts it.
                'extra_data' => array_merge($unit->extra_data ?? [], ['hold' => $unit->extra_data['hold'] ?? array_filter([
                    'source' => 'test',
                    'at' => $entry->processed_at?->toIso8601String() ?? now()->toIso8601String(),
                    'workstation_id' => $entry->workstation_id,
                    'station' => $entry->parameters['station'] ?? null,
                ], fn ($v) => $v !== null)]),
            ]);
            // The hold is a moment in the unit's history, not only its status:
            // it reads right after the fail that put it on, with the count.
            if (! $wasBlocked) {
                $this->recordStep($unit, $operator, null, [
                    'workstation_id' => $entry->workstation_id,
                    'exact_workstation' => true,
                    'processed_at' => $entry->processed_at,
                    'parameters' => array_filter([
                        'event' => 'blocked', 'hold_source' => 'test',
                        'station' => $entry->parameters['station'] ?? null,
                        'failed_attempts' => $fails, 'max_attempts' => $limit,
                    ], fn ($v) => $v !== null),
                ]);
            }
        }
    }

    /**
     * Failed verdicts of this test: at the same station as the verdict just
     * recorded, after that station's last pass (by the tester's own time - logs
     * can arrive out of order). A scrap is not a test and does not count.
     */
    private function failsSinceLastPassAt(SerialUnit $unit, UnitStepHistory $entry): int
    {
        $atStation = fn () => $this->sameTest($unit->history()->reorder(), $entry->workstation_id, $entry->parameters['station'] ?? null);

        $lastPass = $atStation()->where('result', 'pass')->max('processed_at');

        return $atStation()->where('result', 'fail')
            ->where(fn ($q) => $q->whereNull('parameters->event')->orWhere('parameters->event', '!=', 'scrapped'))
            ->when($lastPass, fn ($q) => $q->where('processed_at', '>', $lastPass))
            ->count();
    }

    /**
     * Rows of the same test: the same workstation, or - for a tester the plant
     * has no workstation for - the same station code in its log.
     */
    private function sameTest($query, ?int $workstationId, ?string $station)
    {
        if ($workstationId) {
            return $query->where('workstation_id', $workstationId);
        }

        return $query->whereNull('workstation_id')
            ->when($station !== null, fn ($q) => $q->where('parameters->station', $station), fn ($q) => $q->whereNull('parameters->station'));
    }

    /**
     * Whether a pass lifts a test hold. Counting per test, only a pass of the
     * test that put the hold on, and no older than the failure that did; every
     * failure of the unit counting, any pass does (a hold from before the test
     * was remembered also lifts on any pass).
     */
    private function passLiftsHold(array $hold, UnitStepHistory $pass): bool
    {
        // By the tester's own time in either scope: an older pass arriving late
        // (logs come out of order) does not undo a newer hold.
        $newer = ! isset($hold['at']) || ! $pass->processed_at || $pass->processed_at->greaterThanOrEqualTo(Carbon::parse($hold['at']));
        if (app(UnitSerialisation::class)->get('unit_test_attempts_scope') !== UnitSerialisation::ATTEMPTS_TEST
            || (! isset($hold['workstation_id']) && ! isset($hold['station']))) {
            return $newer;
        }
        $sameTest = isset($hold['workstation_id'])
            ? (int) $pass->workstation_id === (int) $hold['workstation_id']
            : $pass->workstation_id === null && ($pass->parameters['station'] ?? null) === $hold['station'];

        return $sameTest && $newer;
    }

    public static function lockProcessSerial(?int $tenantId, ?string $psn, bool $force = false): void
    {
        if ($psn !== null && $psn !== '' && ($force || app(UnitSerialisation::class)->get('unit_psn_unique')) && DB::getDriverName() === 'pgsql') {
            DB::selectOne('select pg_advisory_xact_lock(hashtext(?))', ['serial_psn:'.($tenantId ?? 0).':'.$psn], false);
        }
    }

    private function serialTransaction(\Closure $operation): mixed
    {
        try {
            return DB::transaction($operation, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw new BindingException('该编号已由其他整机占用，请核对后重试。');
        }
    }

    /**
     * Start a unit on its process serial alone - the line numbers the unit at
     * its first station, before the product label (and its SN) exists. The PSN
     * is the unit's identity until then, so it must be free.
     *
     * @throws BindingException
     */
    public function startUnit(string $psn, User $operator, array $context = []): SerialUnit
    {
        $psn = app(UnitSerialisation::class)->normalize($psn) ?? '';

        return $this->serialTransaction(function () use ($psn, $operator, $context) {
            if (! empty($context['work_order_id']) && ($order = WorkOrder::find($context['work_order_id']))?->execution_release_id) {
                return app(UnitProductionService::class)->launch($order, $psn, $operator, $context['workstation_id'] ?? null);
            }
            if ($psn === '') {
                throw new BindingException(__('Scan or issue the process serial first.'));
            }
            self::lockProcessSerial($operator->tenant_id, $psn, force: true);
            $owner = SerialUnit::where('tenant_id', $operator->tenant_id)->where('psn', $psn)->lockForUpdate()->first();
            if ($owner) {
                throw new BindingException(__('Process serial :psn already belongs to unit :sn.', ['psn' => $psn, 'sn' => $owner->display_id]));
            }

            $unit = SerialUnit::create([
                'tenant_id' => $operator->tenant_id,
                'serial_no' => null,
                'psn' => $psn,
                'work_order_id' => $context['work_order_id'] ?? null,
                'status' => SerialUnit::STATUS_IN_PRODUCTION,
            ]);
            $this->recordStep($unit, $operator, null, [
                'workstation_id' => $context['workstation_id'] ?? null,
                'parameters' => ['event' => 'started', 'psn' => $psn],
            ]);

            return $unit->fresh();
        });
    }

    /**
     * Bind a unit's serial number to its process serial number at a station:
     * the moment the pre-printed label goes onto the product. Registers the
     * unit on first sight, records the event in its history, and applies the
     * plant's rules - a process serial owned by another unit is refused when
     * process serials are unique, and a unit already carrying a different
     * process serial is only re-bound with `force`, which callers reserve for
     * supervisors and record with a reason.
     *
     * @return array{unit: SerialUnit, created: bool, rebound: bool, serial_assigned: bool}
     *
     * @throws BindingException
     */
    public function bindProcessSerial(string $serialNo, ?string $psn, User $operator, array $context = []): array
    {
        $settings = app(UnitSerialisation::class);
        $serialNo = $settings->normalize($serialNo);
        $psn = $settings->normalize($psn);

        return $this->serialTransaction(function () use ($serialNo, $psn, $operator, $context, $settings) {
            self::lockProcessSerial($operator->tenant_id, $psn);
            $started = $psn === null ? null : SerialUnit::where('tenant_id', $operator->tenant_id)->where('psn', $psn)
                ->whereExists(fn ($query) => $query->from('execution_cards')->whereColumn('serial_unit_id', 'serial_units.id'))->first();
            if ($started) {
                $plan = Execution::plan(Execution::card($started)->release_id);
                Execution::require(UnitProductionService::finalBindingStep($plan) === null,
                    'Bind the final serial number at the configured route operation.');
            }
            $lockedLabel = DB::table('execution_unit_labels as l')->join('execution_cards as c', 'c.id', '=', 'l.card_id')
                ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')->where('u.tenant_id', $operator->tenant_id)
                ->whereIn('l.serial_no', array_filter([$serialNo, $psn]))->exists();
            Execution::require(! $lockedLabel, '最终 SN 已在贴标工序锁定，请到工位回扫或办理原号补打。');
            $unit = SerialUnit::where('tenant_id', $operator->tenant_id)->where('serial_no', $serialNo)->lockForUpdate()->first();
            // A unit started on its PSN earlier gets its SN now: the product label.
            $waiting = $psn !== null
                ? SerialUnit::where('tenant_id', $operator->tenant_id)->where('psn', $psn)->whereNull('serial_no')->when($unit, fn ($q) => $q->whereKeyNot($unit->id))->lockForUpdate()->first()
                : null;
            $managedUnit = $waiting?->workOrder?->execution_release_id ? $waiting : ($unit?->workOrder?->execution_release_id ? $unit : null);
            $managedOrder = ! empty($context['work_order_id']) ? WorkOrder::find($context['work_order_id']) : null;
            if ($managedUnit || $managedOrder?->execution_release_id) {
                Execution::authorize($operator, Execution::OPERATE);
                Execution::require($managedUnit && (! $managedOrder || $managedOrder->id === $managedUnit->work_order_id)
                    && $managedUnit->psn === $psn && (! $managedUnit->serial_no || $managedUnit->serial_no === $serialNo)
                    && (! $unit || $unit->id === $managedUnit->id), '成品编号必须与本台已上线过程码一对一绑定。');
                $card = Execution::card($managedUnit);
                $plan = Execution::plan($card->release_id);
                Execution::require(UnitProductionService::finalBindingStep($plan) === null,
                    'Bind the final serial number at the configured route operation.');
                Execution::require(! UnitLabelService::required($plan), '本台最终 SN 已在贴标工序锁定，请到工位回扫或办理原号补打。');
                $last = collect($plan['steps'])->last();
                $pending = Execution::pendingSteps($card, $plan);
                Execution::eligible($managedUnit, $card);
                Execution::require($pending === [] || array_column($pending, 'number') === [$last['number']], '请在到达末站后完成贴标。');
                app(StationAssignments::class)->at($managedUnit, $card, $last, $operator,
                    (int) ($context['workstation_id'] ?? $operator->workstation_id));
            }
            // A number issued ahead of the line (a batch of SN labels) is only a
            // placeholder until its label goes onto a unit: scanned together with
            // the PSN of a unit started earlier, the started unit takes the number.
            if ($unit && $waiting && $this->isUnclaimedIssue($unit, $waiting)) {
                $this->absorbIssue($unit, $waiting);
                $unit = null;
            }
            if ($unit && $waiting) {
                // Two units would claim one PSN: the one waiting for its label and
                // the one that already carries this SN. A person has to sort that out.
                throw new BindingException(__('Process serial :psn belongs to a unit still waiting for its serial number, and :sn is already another unit.', ['psn' => $psn, 'sn' => $serialNo]));
            }
            $gotSerial = false;
            if (! $unit && $waiting) {
                $unit = $waiting;
                $unit->serial_no = $serialNo;
                $gotSerial = true;
            }

            if ($unit && in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true)) {
                throw new BindingException(__('Unit :sn is :status and can no longer be bound.', ['sn' => $unit->display_id, 'status' => $unit->status_label]));
            }
            // A held unit does not move on to its label: that would read as the next
            // step done while it waits for a retest or a release. A supervisor's
            // re-binding (a mixed-up PSN) is a correction, not a step, and still goes.
            if ($unit && $unit->status === SerialUnit::STATUS_BLOCKED && empty($context['force'])) {
                // With a different PSN on the scan the station still offers the
                // supervisor's re-bind, the one way this refusal can be overridden.
                throw new BindingException(__('Unit :sn is blocked - it cannot move on until it passes a retest or a supervisor releases it.', ['sn' => $unit->display_id]),
                    rebindable: $psn !== null && $unit->psn !== null && $unit->psn !== $psn);
            }

            if ($psn !== null && $settings->get('unit_psn_unique')) {
                $owner = SerialUnit::where('tenant_id', $operator->tenant_id)->where('psn', $psn)->when($unit, fn ($q) => $q->whereKeyNot($unit->id))->first();
                if ($owner) {
                    throw new BindingException(__('Process serial :psn already belongs to unit :sn.', ['psn' => $psn, 'sn' => $owner->display_id]));
                }
            }

            $rebound = false;
            $previousPsn = $unit?->psn;
            if ($unit) {
                if ($psn !== null && $unit->psn !== null && $unit->psn !== $psn) {
                    if (empty($context['force'])) {
                        throw new BindingException(__('Unit :sn is already bound to process serial :psn.', ['sn' => $serialNo, 'psn' => $unit->psn]), rebindable: true);
                    }
                    $rebound = true;
                }
                $unit->fill(array_filter([
                    'psn' => $psn ?? $unit->psn,
                    'work_order_id' => $unit->work_order_id ?: ($context['work_order_id'] ?? null),
                ], fn ($v) => $v !== null));
                $created = false;
            } else {
                // A concurrent first label must conflict, never inherit the winner's PSN.
                $unit = SerialUnit::create([
                    'tenant_id' => $operator->tenant_id,
                    'serial_no' => $serialNo,
                    'psn' => $psn,
                    'work_order_id' => $context['work_order_id'] ?? null,
                    'status' => SerialUnit::STATUS_IN_PRODUCTION,
                ]);
                $created = true;
            }

            if ($managedUnit) {
                Execution::claim($unit, $serialNo);
            }
            $unit->extra_data = array_merge($unit->extra_data ?? [], ['label_applied_at' => now()->toIso8601String()]);
            $unit->save();

            $this->recordStep($unit, $operator, null, [
                'workstation_id' => $context['workstation_id'] ?? null,
                'parameters' => array_filter([
                    'event' => $rebound ? 'process_serial_rebound' : 'label_applied',
                    'psn' => $psn,
                    'previous_psn' => $rebound ? $previousPsn : null,
                ]),
                'notes' => $rebound ? ($context['reason'] ?? null) : null,
            ]);

            return ['unit' => $unit->fresh(), 'created' => $created, 'rebound' => $rebound, 'serial_assigned' => $gotSerial];
        });
    }

    /**
     * A unit that is nothing but a number issued in a batch of labels: still in
     * production, never labelled, packed, given components or processed - its
     * history holds the issue and nothing else - and on the same order as the
     * unit waiting for its serial (or one of the two has no order).
     */
    private function isUnclaimedIssue(SerialUnit $issued, SerialUnit $waiting): bool
    {
        if ($issued->status !== SerialUnit::STATUS_IN_PRODUCTION
            || $issued->carton_id !== null
            || $issued->pallet_id !== null
            || $issued->packed_at !== null
            || ! empty($issued->extra_data['label_applied_at'])
            || $issued->components()->exists()
            || $issued->installedIn()->exists()) {
            return false;
        }
        if ($issued->work_order_id && $waiting->work_order_id && $issued->work_order_id !== $waiting->work_order_id) {
            return false;
        }
        $events = $issued->history()->get()->map(fn (UnitStepHistory $h) => $h->parameters['event'] ?? null);

        return $events->isNotEmpty() && $events->every(fn ($event) => $event === 'issued');
    }

    /**
     * Hand an issued number over to the unit started on its PSN: the issue
     * entry moves to that unit's history (keeping the PSN printed with the
     * number, if any, as superseded) and the placeholder goes, so the serial is
     * free for the started unit.
     */
    private function absorbIssue(SerialUnit $issued, SerialUnit $waiting): void
    {
        foreach ($issued->history()->get() as $entry) {
            $entry->update([
                'serial_unit_id' => $waiting->id,
                // Only the added keys are filtered: the entry's own parameters stay as recorded.
                'parameters' => ($entry->parameters ?? []) + array_filter([
                    'serial_no' => $issued->serial_no,
                    'superseded_psn' => $issued->psn,
                ], fn ($v) => $v !== null && $v !== ''),
            ]);
        }
        if (! $waiting->work_order_id && $issued->work_order_id) {
            $waiting->work_order_id = $issued->work_order_id;
        }
        $issued->delete();
    }

    /**
     * Bind a component onto a unit by the identifier on the component's label.
     * The identifier is resolved to what the system already knows - another
     * serialised unit, or a material lot - and kept as scanned either way, so a
     * bought-in part with only a vendor serial still traces. A component that is
     * itself a serialised unit can only be inside one parent at a time.
     *
     * @throws BindingException
     */
    public function bindComponent(SerialUnit $unit, string $identifier, User $operator, array $context = [], bool $shiftSupport = false): SerialUnitComponent
    {
        $identifier = app(UnitSerialisation::class)->normalize($identifier) ?? '';

        return DB::transaction(function () use ($unit, $identifier, $operator, $context, $shiftSupport) {
            if (in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true)) {
                throw new BindingException(__('Unit :sn is :status and can no longer be bound.', ['sn' => $unit->display_id, 'status' => $unit->status_label]));
            }
            if ($identifier === '' || $identifier === $unit->serial_no || $identifier === $unit->psn) {
                throw new BindingException(__('A unit cannot be a component of itself.'));
            }

            $controlled = (bool) $unit->workOrder?->execution_release_id;
            if ($controlled) {
                Execution::order($unit->work_order_id, $operator, lock: false, shiftSupport: $shiftSupport);
            }

            $lockedUnits = $this->lockBindingUnits($unit, $identifier, $operator);
            $unit = $lockedUnits->get($unit->id);

            if (in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true) || MaterialLotStopService::holds($unit)) {
                throw new BindingException(__('Unit :sn cannot accept components while subject to a stop or terminal status.', ['sn' => $unit->display_id]));
            }
            $installed = $unit->components()->installed()->where('identifier', $identifier);
            if (! $controlled && ($existing = $installed->first())) {
                return $existing;
            }

            // A sub-assembly is known by its SN, or by its PSN while it has none.
            $componentUnit = SerialUnit::findByIdentifier($identifier);
            if ($componentUnit && $componentUnit->id === $unit->id) {
                throw new BindingException(__('A unit cannot be a component of itself.'));
            }
            // Lot numbers are stored as typed; compare both sides folded (case,
            // spacing) so the match does not depend on the normalise setting.
            $lot = $componentUnit ? null : Execution::lockForNoKeyUpdate(
                MaterialLot::where('tenant_id', $operator->tenant_id)
                    ->whereRaw("UPPER(REPLACE(lot_number, ' ', '')) = ?", [strtoupper(str_replace(' ', '', $identifier))])
            )->first();

            $sourceLot = $componentUnit?->extra_data['received_lot_id'] ?? null;
            if ($sourceLot) {
                $lot = Execution::lockForNoKeyUpdate(
                    MaterialLot::where('tenant_id', $operator->tenant_id)->whereKey($sourceLot)
                        ->where('material_id', $componentUnit->material_id)
                )->firstOrFail();
            } elseif (! $controlled && $componentUnit?->work_order_id && DB::table('execution_cards as c')
                ->join('execution_releases as r', 'r.id', '=', 'c.release_id')
                ->where('c.serial_unit_id', $componentUnit->id)->where('r.plan->end_mode', 'semi_finished')->exists()) {
                throw new BindingException('受控半成品须先入库，再由受控工单领料并签收后安装。');
            }
            if ($lot) {
                if (($lot->extra_data['source'] ?? null) === SemiFinishedStockService::SOURCE) {
                    if (! $controlled) {
                        throw new BindingException('库存半成品须由受控工单领料并签收后安装。');
                    }
                    if ($componentUnit?->serial_no !== $identifier || (float) ($context['quantity'] ?? 1) !== 1.0) {
                        throw new BindingException('请逐件扫描半成品入库时的原始 SN。');
                    }
                    $released = LotSerialRegistry::releasedSemiFinishedLots($operator->tenant_id, collect([$componentUnit->id]));
                    if ($released->get($componentUnit->id) !== $lot->id) {
                        throw new BindingException('该半成品未完成入库或尚未放行，不能安装。');
                    }
                }
                try {
                    $lot->assertUsableForProduction(allowConsumed: true);
                } catch (\DomainException $e) {
                    throw new BindingException($e->getMessage());
                }
            }
            if ($controlled) {
                Execution::require(! $componentUnit || $componentUnit->tenant_id === $unit->tenant_id,
                    '部件不属于当前工单租户。');
                $card = Execution::card($unit);
                $plan = Execution::plan($card->release_id);
                $production = app(UnitProductionService::class);
                $current = $production->bindingStep($unit, $card, $plan, $context, $operator);
                $stepId = $unit->batch->steps()->where('step_number', $current['number'])->firstOrFail()->id;
                $singleStep = collect(Execution::directBom($plan))->where('id', $lot?->material_id ?? $componentUnit?->material_id)->count() === 1;
                $matches = $installed->where(fn ($q) => $q->where('batch_step_id', $stepId)
                    ->when($singleStep, fn ($q) => $q->orWhereNull('batch_step_id')))->orderBy('id')->get();
                $approvalId = isset($context['substitute_approval_id']) ? (int) $context['substitute_approval_id'] : null;
                $quantity = (float) ($context['quantity'] ?? 1);
                $context['step_number'] = $current['number'];
                $context['batch_step_id'] = $stepId;
                $lotOnly = $lot !== null && $componentUnit === null;
                if ($matches->isNotEmpty() && (! $lotOnly || app(StepMaterials::class)->wouldExceedBom(
                    $unit, $plan, $current['number'], $lot, $approvalId, $quantity
                ))) {
                    Execution::require(empty($context['reject_duplicate']), $lotOnly
                        ? '该物料在本工序已绑齐或将超出 BOM 需求量，请勿重复扫描。'
                        : '该批次/条码已绑定到当前工序，请勿重复扫描。');
                    $existing = $matches->first(fn ($row) => (float) $row->quantity === $quantity && $row->substitute_approval_id === $approvalId);
                    Execution::require($existing !== null, '同一部件重复扫码时数量或替代批准不一致。');
                    $production->verifyBinding($unit, $lot, $componentUnit, $context, $operator, true, $shiftSupport);

                    return $existing;
                }
                ['revision' => $actualRevision, 'approval' => $approval] = $production->verifyBindingDetailed(
                    $unit, $lot, $componentUnit, $context, $operator, false, $shiftSupport
                );
                $approvalId = $approval?->id;
            }
            if ($componentUnit) {
                // Locked: two benches scanning the same board into two products at
                // once must not both find it free.
                $componentUnit = $lockedUnits->get($componentUnit->id)
                    ?? throw new BindingException('部件已发生变化，请重新扫描。');
                if (($componentUnit->extra_data['received_lot_id'] ?? null) !== $sourceLot) {
                    throw new BindingException(__('The component lot changed while it was scanned. Scan the component again.'));
                }
                if ($sourceLot && app(LotSerialRegistry::class)->isQuarantined($componentUnit)) {
                    throw new BindingException('该零件序列号已隔离、报废或退回供应商，不能安装。');
                }
                // A sub-assembly that is held, scrapped or gone does not go into a product.
                if (in_array($componentUnit->status, [...SerialUnit::TERMINAL_STATUSES, SerialUnit::STATUS_BLOCKED], true)
                    || MaterialLotStopService::holds($componentUnit)
                    || ComponentRecoveryService::unavailable($componentUnit)) {
                    throw new BindingException(__('Component :id is :status and cannot be installed.', ['id' => $identifier, 'status' => $componentUnit->status_label]));
                }
                $elsewhere = SerialUnitComponent::installed()->where('component_serial_unit_id', $componentUnit->id)->with('unit:id,serial_no,psn')->first();
                if ($elsewhere) {
                    throw new BindingException(__('Component :id is already installed in unit :sn.', ['id' => $identifier, 'sn' => $elsewhere->unit->display_id]));
                }
                // A unit cannot end up inside something it contains (A ⊃ B ⊃ A).
                if ($this->contains($componentUnit, $unit)) {
                    throw new BindingException(__('Unit :sn is already inside :id - it cannot also contain it.', ['sn' => $unit->display_id, 'id' => $identifier]));
                }
            }

            // The historical fact follows the physical links, including free-form identifiers.
            $capturedTrackingType = $componentUnit !== null ? 'serial' : ($lot !== null ? 'batch' : 'none');
            $component = $unit->components()->create([
                'identifier' => $identifier,
                'captured_tracking_type' => $capturedTrackingType,
                'component_serial_unit_id' => $componentUnit?->id,
                'material_lot_id' => $lot?->id,
                'material_id' => $context['material_id'] ?? $lot?->material_id ?? $componentUnit?->material_id,
                'actual_revision' => $actualRevision ?? null,
                'substitute_approval_id' => $approvalId ?? null,
                'quantity' => $context['quantity'] ?? 1,
                'batch_step_id' => $context['batch_step_id'] ?? null,
                'workstation_id' => $context['workstation_id'] ?? null,
                'bound_by_id' => $operator->id,
                'bound_at' => now(),
            ]);

            $this->recordStep($unit, $operator, null, [
                'workstation_id' => $context['workstation_id'] ?? null,
                'parameters' => array_filter([
                    'event' => 'component_bound',
                    'captured_tracking_type' => $capturedTrackingType,
                    'binding_id' => $component->id,
                    'identifier' => $identifier,
                    'material' => $component->material?->code,
                    'material_revision' => $component->actual_revision,
                    'substitute_approval_id' => $component->substitute_approval_id,
                    'kind' => $componentUnit ? 'serial_unit' : ($lot ? 'material_lot' : 'identifier'),
                ]),
            ]);
            if ($controlled && $lot !== null) {
                app(LinesideWarehouseService::class)->component($unit->workOrder, $component, $operator);
            }

            return $component;
        }, 3);
    }

    /**
     * Use the containers locked by lockForRecovery() before the unit. Scrap
     * frees space in both containers and triggers a pallet quality check.
     * Keep the original links on the unit for the packing list and trace.
     *
     * @return array{carton_no?: string, pallet_no?: string} what it was taken out of
     */
    private function takeOutOfPacking(SerialUnit $unit, ?UnitCarton $carton, ?Pallet $pallet): array
    {
        if ($unit->packed_at && $unit->work_order_id) {
            WorkOrder::whereKey($unit->work_order_id)->where('packed_qty', '>', 0)->decrement('packed_qty');
        }
        $from = [];
        if ($carton) {
            if ($carton->qty > 0) {
                $carton->decrement('qty');
                CollectionBroadcaster::flush($carton); // decrement bypasses model events
            }
            $from['carton_no'] = $carton->carton_no;
        }
        if ($pallet) {
            if ($pallet->qty > 0) {
                $pallet->decrement('qty');
            }
            $pallet->recomputeQualityStatus();
            CollectionBroadcaster::flush($pallet); // decrement and saveQuietly bypass model events
            $from['pallet_no'] = $pallet->pallet_no;
        }

        return $from;
    }

    /**
     * Permanently scrap a unit and record the reason, operator and station in its history.
     *
     * @throws BindingException when the unit already left the line
     */
    public function scrapUnit(SerialUnit $unit, User $operator, string $reason, ?int $workstationId = null): SerialUnit
    {
        return DB::transaction(function () use ($unit, $operator, $reason, $workstationId) {
            [$unit, $carton, $pallet] = app(UnitPackingService::class)->lockForRecovery($unit);
            if ($unit->workOrder?->execution_release_id) {
                $recorded = DB::table('execution_scrap_decisions as d')->join('execution_cards as c', 'c.id', '=', 'd.original_card_id')
                    ->where('c.serial_unit_id', $unit->id)->exists();
                if (! $recorded) {
                    throw new BindingException('逐台整机须先登记已生效的企业报废批准依据。');
                }
            }
            if ($unit->status === SerialUnit::STATUS_SHIPPED) {
                throw new BindingException(__('Unit :sn is :status and can no longer be bound.', ['sn' => $unit->display_id, 'status' => $unit->status_label]));
            }
            if ($unit->status !== SerialUnit::STATUS_SCRAPPED) {
                $unit->update(['status' => SerialUnit::STATUS_SCRAPPED]);
                $packed = $this->takeOutOfPacking($unit, $carton, $pallet);
                $this->recordStep($unit, $operator, null, [
                    'workstation_id' => $workstationId ?? $operator->workstation_id,
                    'parameters' => array_filter(['event' => 'scrapped', ...$packed]),
                    'result' => 'fail',
                    'notes' => $reason,
                ]);
            }

            return $unit->fresh();
        });
    }

    /**
     * Hold a non-conforming unit with an error code: nothing downstream takes
     * it (packing, the pallet's quality gate) until a supervisor releases it.
     * A passing retest does not lift this hold - it was not the test's.
     *
     * @throws BindingException
     */
    public function blockUnit(SerialUnit $unit, User $operator, ScrapReason $reason, ?string $note = null, ?int $workstationId = null): SerialUnit
    {
        return DB::transaction(function () use ($unit, $operator, $reason, $note, $workstationId) {
            $unit = SerialUnit::whereKey($unit->id)->lockForUpdate()->firstOrFail();
            if (in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true)) {
                throw new BindingException(__('Unit :sn is :status and can no longer be bound.', ['sn' => $unit->display_id, 'status' => $unit->status_label]));
            }
            if ($unit->status === SerialUnit::STATUS_BLOCKED) {
                throw new BindingException(__('Unit :sn is already blocked.', ['sn' => $unit->display_id]));
            }
            $unit->update([
                'status' => SerialUnit::STATUS_BLOCKED,
                'extra_data' => array_merge($unit->extra_data ?? [], ['hold' => [
                    'source' => 'manual', 'reason_code' => $reason->code, 'reason' => $reason->name,
                    'by_id' => $operator->id, 'at' => now()->toIso8601String(),
                ]]),
            ]);
            $this->recordStep($unit, $operator, null, [
                'workstation_id' => $workstationId ?? $operator->workstation_id,
                'parameters' => ['event' => 'blocked', 'reason_code' => $reason->code, 'reason' => $reason->name, 'category' => $reason->category],
                'notes' => $note,
            ]);
            $this->recomputePallet($unit);

            return $unit->fresh();
        });
    }

    /**
     * Release a held unit (by hand or after failed tests) - a supervisor's call,
     * with the reason. It goes back to where it was: packed units stay packed.
     *
     * @throws BindingException
     */
    public function unblockUnit(SerialUnit $unit, User $operator, string $note, ?int $workstationId = null, ?Request $request = null): SerialUnit
    {
        return DB::transaction(function () use ($unit, $operator, $note, $workstationId, $request) {
            $unit = SerialUnit::whereKey($unit->id)->lockForUpdate()->firstOrFail();
            $hold = $unit->extra_data['hold'] ?? [];
            $blocked = $unit->status === SerialUnit::STATUS_BLOCKED;
            $submittedChallenge = $request?->has('quality_challenge');
            $card = $unit->workOrder?->execution_release_id && ($blocked || $submittedChallenge) ? Execution::card($unit) : null;
            if ($card && $blocked) {
                $this->assertManualReleaseOpen($card);
            }
            $signatureId = null;
            $requiresSignature = $this->requiresReleaseSignature($unit);
            if ($card && ($requiresSignature || $submittedChallenge)) {
                if (! $request) {
                    throw ValidationException::withMessages(['quality_challenge' => '请发起本人签字核验。']);
                }
                Execution::require(! $blocked || $requiresSignature, '该台冻结记录已变动，请重新核对。');
                [$operator, $subject, $payload] = $this->releaseSignatureTarget($unit, $card, $operator, $note, $workstationId);
                $signatureId = app(UnitQualitySignature::class)->record($request, $operator, $subject, $payload, allowNew: $requiresSignature);
                if ($signatureId === null) {
                    return $unit;
                }
            }
            if (! $blocked) {
                throw new BindingException(__('Unit :sn is not blocked.', ['sn' => $unit->display_id]));
            }
            $unit->update([
                'status' => UnitQualityService::statusAfterRelease($unit, $card),
                'extra_data' => array_diff_key($unit->extra_data ?? [], ['hold' => true]) ?: null,
            ]);
            $this->recordStep($unit, $operator, null, [
                'workstation_id' => $workstationId ?? $operator->workstation_id,
                'parameters' => array_filter(['event' => 'unblocked', 'reason_code' => $hold['reason_code'] ?? null,
                    'hold_source' => $hold['source'] ?? 'test', 'signature_id' => $signatureId]),
                'notes' => $note,
            ]);
            $this->recomputePallet($unit);

            return $unit->fresh();
        });
    }

    public function requiresReleaseSignature(SerialUnit $unit): bool
    {
        $hold = $unit->extra_data['hold'] ?? null;

        return $unit->status === SerialUnit::STATUS_BLOCKED && $unit->workOrder?->execution_release_id
            && is_array($hold) && $hold !== [] && ($hold['source'] ?? null) !== 'test';
    }

    public function prepareUnblockSignature(Request $request, SerialUnit $unit, User $operator, string $note, ?int $workstationId = null): array
    {
        return DB::transaction(function () use ($request, $unit, $operator, $note, $workstationId) {
            $unit = SerialUnit::whereKey($unit->id)->lockForUpdate()->firstOrFail();
            Execution::require($this->requiresReleaseSignature($unit), '该台当前无待签字解除的人工冻结。');
            $card = Execution::card($unit);
            $this->assertManualReleaseOpen($card);
            [$operator, $subject, $payload] = $this->releaseSignatureTarget($unit, $card, $operator, $note, $workstationId);

            return app(UnitQualitySignature::class)->prepare($request, $operator, $subject, $payload);
        });
    }

    private function releaseSignatureTarget(SerialUnit $unit, object $card, User $operator, string $note, ?int $workstationId): array
    {
        $actor = User::findOrFail($operator->id);
        abort_unless($actor->isUserAccount() && $actor->hasAnyRole(['Supervisor', 'Admin']) && ! $actor->force_password_change, 403);
        Execution::order((int) $unit->work_order_id, $actor, lock: false);

        return [$actor, ['action' => 'unblock-unit', 'serial_unit_id' => $unit->id, 'card_id' => $card->id, 'cycle' => (int) $card->cycle], [
            'note' => $note,
            'workstation' => $workstationId ?? $actor->workstation_id,
            'release' => $card->release_id,
            'blocked_event' => $unit->history()->where('parameters->event', 'blocked')->reorderDesc('id')->value('id'),
        ]];
    }

    private function assertManualReleaseOpen(object $card): void
    {
        Execution::require(! Execution::holds($card)->exists() && ! Execution::openRework($card), '该台有未关闭的巡检冻结或返工，不能手动解锁。');
    }

    /** A unit's hold changes what the pallet it sits on may do. */
    private function recomputePallet(SerialUnit $unit): void
    {
        $palletId = SerialUnit::whereKey($unit->id)->value('pallet_id');
        if ($palletId && ($pallet = Pallet::find($palletId))) {
            $pallet->recomputeQualityStatus();
            CollectionBroadcaster::flush($pallet);
        }
    }

    /** Resolve the whole binding graph before locking even the parent unit. */
    public function lockBindingUnits(SerialUnit $parent, string $identifier, User $actor): Collection
    {
        $child = SerialUnit::findByIdentifier(app(UnitSerialisation::class)->normalize($identifier));
        if ($child && $child->id === $parent->id) {
            throw new BindingException(__('A unit cannot be a component of itself.'));
        }
        $ids = [$parent->id];
        if ($child && $child->tenant_id === $actor->tenant_id) {
            $ids = [...$ids, $child->id, ...$this->reachableSubunitIds($child, $actor->tenant_id)];
        }
        $units = SerialUnit::where('tenant_id', $actor->tenant_id)->whereIn('id', $ids);
        $orders = WorkOrder::where('tenant_id', $actor->tenant_id)->whereIn('id', (clone $units)->select('work_order_id'));
        Execution::lockForNoKeyUpdate($orders->orderBy('id'))->get(['id']);
        $locked = Execution::lockForNoKeyUpdate($units->orderBy('id'))->get()->keyBy('id');
        abort_unless($locked->has($parent->id), 404);

        return $locked;
    }

    /** Pre-lock parent and bound child unit in ascending ID order before unbinding. */
    public function lockUnbindingUnits(SerialUnit $parent, int $componentId, User $actor): Collection
    {
        $component = SerialUnitComponent::where('tenant_id', $actor->tenant_id)
            ->where('serial_unit_id', $parent->id)
            ->find($componentId);
        $ids = array_values(array_unique(array_filter([
            $parent->id,
            $component?->component_serial_unit_id,
        ])));
        $units = SerialUnit::where('tenant_id', $actor->tenant_id)->whereIn('id', $ids);
        $orders = WorkOrder::where('tenant_id', $actor->tenant_id)->whereIn('id', (clone $units)->select('work_order_id'));
        Execution::lockForNoKeyUpdate($orders->orderBy('id'))->get(['id']);
        $locked = Execution::lockForNoKeyUpdate($units->orderBy('id'))->get()->keyBy('id');
        abort_unless($locked->has($parent->id), 404);

        return $locked;
    }

    /**
     * Collect all reachable installed sub-assembly unit IDs from $root (including
     * both serial_unit_components and execution_preassembly_bindings) so locks
     * can be taken in ascending ID order. Fails closed if depth > 50 or a cycle exists.
     *
     * @return list<int>
     */
    private function reachableSubunitIds(SerialUnit $root, ?int $tenantId): array
    {
        $seen = [$root->id => true];
        $frontier = [$root->id];
        $depth = 0;

        while ($frontier !== []) {
            $next = [];
            foreach ($frontier as $parentId) {
                foreach ($this->childUnitIds($parentId, $tenantId) as $childId) {
                    if (isset($seen[$childId])) {
                        throw new BindingException('检测到已存在的环形装配依赖，已拒绝继续绑定。');
                    }
                    $seen[$childId] = true;
                    $next[] = $childId;
                }
            }
            if ($next === []) {
                break;
            }
            $depth++;
            if ($depth > 50) {
                throw new BindingException('部件嵌套层级超过安全上限（50 层），无法确认是否存在循环装配。');
            }
            $frontier = $next;
        }

        unset($seen[$root->id]);

        return array_keys($seen);
    }

    /**
     * Active child SerialUnit IDs directly installed inside $parentUnitId across
     * both serial_unit_components and execution_preassembly_bindings.
     *
     * @return list<int>
     */
    private function childUnitIds(int $parentUnitId, ?int $tenantId): array
    {
        $direct = SerialUnitComponent::installed()
            ->where('tenant_id', $tenantId)
            ->where('serial_unit_id', $parentUnitId)
            ->whereNotNull('component_serial_unit_id')
            ->pluck('component_serial_unit_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $preassembly = [];
        if (Schema::hasTable('execution_preassembly_bindings')) {
            $hasDetach = Schema::hasColumn('execution_preassembly_bindings', 'detached_at');
            $preassembly = DB::table('execution_preassembly_bindings as binding')
                ->join('execution_preassembly_parts as part', 'part.id', '=', 'binding.preassembly_part_id')
                ->join('execution_cards as source', 'source.id', '=', 'part.source_card_id')
                ->join('execution_cards as destination', 'destination.id', '=', 'binding.card_id')
                ->join('serial_units as child', 'child.id', '=', 'source.serial_unit_id')
                ->join('serial_units as parent', 'parent.id', '=', 'destination.serial_unit_id')
                ->where('parent.id', $parentUnitId)
                ->where('parent.tenant_id', $tenantId)
                ->where('child.tenant_id', $tenantId)
                ->when($hasDetach, fn ($q) => $q->whereNull('binding.detached_at'))
                ->pluck('child.id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        return array_values(array_unique([...$direct, ...$preassembly]));
    }

    /**
     * Whether $needle sits somewhere inside $haystack's installed sub-assemblies (any depth).
     *
     * @param  array<int, bool>  $path
     */
    private function contains(SerialUnit $haystack, SerialUnit $needle, int $depth = 0, array $path = []): bool
    {
        if ($depth > 50) {
            throw new BindingException('部件嵌套层级超过安全上限（50 层），无法确认是否存在循环装配。');
        }
        if ($haystack->id === $needle->id) {
            return true;
        }
        $path[$haystack->id] = true;

        $childIds = $this->childUnitIds($haystack->id, $haystack->tenant_id);
        if (in_array($needle->id, $childIds, true)) {
            return true;
        }

        foreach (SerialUnit::where('tenant_id', $haystack->tenant_id)->whereIn('id', $childIds)->get() as $child) {
            if (isset($path[$child->id])) {
                throw new BindingException('检测到已存在的环形装配依赖，已拒绝继续绑定。');
            }
            if ($this->contains($child, $needle, $depth + 1, $path)) {
                return true;
            }
        }

        return false;
    }

    /** @throws BindingException when the product has shipped or been scrapped - its genealogy is final */
    public function unbindComponent(SerialUnitComponent $component, User $operator, ?string $reason = null, ?int $workstationId = null, bool $approvedScrapRemoval = false, bool $shiftSupport = false, bool $qualityRegistration = false, bool $restoreQuota = false): SerialUnitComponent
    {
        return DB::transaction(function () use ($component, $operator, $reason, $workstationId, $approvedScrapRemoval, $shiftSupport, $qualityRegistration, $restoreQuota) {
            if ($component->unit->workOrder?->execution_release_id || $approvedScrapRemoval) {
                Execution::order($component->unit->work_order_id, $operator, lock: false, shiftSupport: $shiftSupport && ! $approvedScrapRemoval);
            }
            $unitIds = array_values(array_unique(array_filter([
                $component->serial_unit_id,
                $component->component_serial_unit_id,
            ])));
            sort($unitIds);
            $lockedUnits = collect();
            foreach ($unitIds as $unitId) {
                $lockedUnits->put($unitId, Execution::lockForNoKeyUpdate(SerialUnit::where('tenant_id', $operator->tenant_id))->findOrFail($unitId));
            }
            $parent = $lockedUnits->get($component->serial_unit_id);
            $component = Execution::lockForNoKeyUpdate(SerialUnitComponent::where('tenant_id', $operator->tenant_id))->findOrFail($component->id);
            $component->setRelation('unit', $parent);
            if ($restoreQuota) {
                Execution::require(! $approvedScrapRemoval && ! $qualityRegistration && $component->material_lot_id !== null,
                    '仅已签收批次的误扫物料可撤销误绑并恢复余量。');
                Execution::require(! in_array($parent->status, [...SerialUnit::TERMINAL_STATUSES, SerialUnit::STATUS_BLOCKED], true)
                    && (! $component->unbound_at || $component->restores_lot_quota), '整机已冻结、已结束或物料已拆除，无法撤销误扫。');
                if (! $component->unbound_at && $component->component_serial_unit_id !== null) {
                    $child = $lockedUnits->get($component->component_serial_unit_id);
                    Execution::require($child?->status === SerialUnit::STATUS_COMPLETED && ! MaterialLotStopService::holds($child),
                        '该序列号零件已冻结或状态异常，无法撤销误绑，请联系质量人员处理。');
                }
                Execution::require(! ExecutionBadPartCase::withTrashed()->where('tenant_id', $operator->tenant_id)
                    ->where(fn ($query) => $query->where('removed_component_id', $component->id)
                        ->orWhere('replacement_binding_id', $component->id)->orWhereJsonContains('replacement_binding_ids', $component->id))
                    ->exists(), '已登记坏件或复装的物料不能撤销误扫。');
                $credited = ExecutionUnitShortage::where('tenant_id', $operator->tenant_id)
                    ->whereIn('card_id', DB::table('execution_cards')->where('serial_unit_id', $parent->id)->select('id'))
                    ->where('status', '!=', ExecutionUnitShortage::STATUS_CANCELLED)->whereNotNull('resolution_binding_ids')
                    ->get(['resolution_binding_ids'])->contains(fn (ExecutionUnitShortage $row) => in_array(
                        $component->id, array_map('intval', $row->resolution_binding_ids ?? []), true
                    ));
                Execution::require(! $credited, '已用于补齐欠料的物料不能撤销误扫。');
                if ($parent->workOrder?->execution_release_id && $component->batch_step_id) {
                    $card = Execution::card($parent);
                    $number = $parent->batch->steps()->findOrFail($component->batch_step_id)->step_number;
                    Execution::require(! DB::table('execution_passes')->where('card_id', $card->id)->where('step_no', $number)
                        ->where('cycle', Execution::stepCycle($card, $number))->whereNull('invalidated_at')->whereNotNull('finished_at')->exists(),
                        '本轮工序已完工，无法撤销误扫。');
                }
            }
            if ($approvedScrapRemoval) {
                Execution::authorize($operator, Execution::OPERATE);
                Execution::require($parent->status === SerialUnit::STATUS_SCRAPPED && trim($reason ?? '') !== ''
                    && DB::table('execution_component_recoveries')->where('binding_id', $component->id)->whereNotNull('approved_at')->exists(),
                    '请由质量预先指定可拆回的已报废整机部件。');
            } elseif ($parent->workOrder?->execution_release_id) {
                app(UnitProductionService::class)->verifyRemoval($component, $operator, $workstationId, $reason ?? '', $shiftSupport, $qualityRegistration);
            }
            if ($component->unbound_at !== null) {
                return $component;
            }
            // What left the plant (or was scrapped) keeps the parts it had: removing
            // one would rewrite the record and free the part for another product.
            if (! $approvedScrapRemoval && in_array($parent->status, SerialUnit::TERMINAL_STATUSES, true)) {
                throw new BindingException(__('Unit :sn is :status and can no longer be bound.', ['sn' => $component->unit->display_id, 'status' => $component->unit->status_label]));
            }
            if ($component->component_serial_unit_id && ! $lockedUnits->has($component->component_serial_unit_id)) {
                Execution::lockForNoKeyUpdate(SerialUnit::where('tenant_id', $operator->tenant_id))->findOrFail($component->component_serial_unit_id);
            }
            $component->update(['unbound_at' => now(), 'unbound_by_id' => $operator->id, 'unbind_reason' => $reason,
                'restores_lot_quota' => $restoreQuota]);
            if (! $restoreQuota && ($approvedScrapRemoval || $parent->workOrder?->execution_release_id)) {
                app(ComponentRecoveryService::class)->recordRemoval($component, $operator);
            }
            $this->recordStep($component->unit, $operator, null, [
                'workstation_id' => $workstationId ?? $operator->workstation_id,
                'parameters' => ['event' => 'component_unbound', 'binding_id' => $component->id,
                    'identifier' => $component->identifier, 'restore_quota' => $restoreQuota],
                'notes' => $reason,
            ]);
            if ($restoreQuota && $component->material_lot_id !== null && $parent->workOrder?->execution_release_id) {
                app(LinesideWarehouseService::class)->component($parent->workOrder, $component, $operator, restore: true);
            }

            return $component;
        }, 3);
    }

    /**
     * Full chronological process history for a unit (the birth certificate).
     */
    public function getHistory(SerialUnit $unit): SerialUnit
    {
        return $unit->load([
            'workOrder:id,order_no,product_type_id',
            'workOrder.productType:id,name,code',
            'batch:id,batch_number,lot_number',
            'material:id,name,code',
            'carton:id,carton_no',
            'pallet:id,pallet_no',
            'history.workstation:id,name,code,line_id',
            'history.workstation.line:id,name,code',
            'history.operator:id,name',
            'history.batchStep:id,name,step_number',
        ]);
    }
}
