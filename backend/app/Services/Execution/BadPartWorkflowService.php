<?php

namespace App\Services\Execution;

use App\Models\BatchStep;
use App\Models\ExecutionBadPartCase as BadPartCase;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\ExecutionMaterialVoucherLine;
use App\Models\Material;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\User;
use App\Services\Traceability\SerialTraceService;
use App\Support\InspectionPermissions;
use App\Support\UnitSerialisation;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BadPartWorkflowService
{
    public function __construct(
        private MaterialVoucherService $vouchers,
        private SerialTraceService $trace,
        private UnitQualityService $quality,
        private MaterialHandoffService $handoff,
        private SubstituteApprovals $substitutes,
    ) {}

    public function register(array $payload, User $actor): BadPartCase
    {
        abort_unless(Execution::can($actor, Execution::OPERATE) || Execution::can($actor, Execution::QUALITY), 403);
        $reason = trim((string) ($payload['defect_reason'] ?? ''));
        $category = $payload['defect_category'] ?? null;
        $identifier = $payload['defective_identifier'] ?? null;
        Execution::require($reason !== '' && ($category === null || (is_string($category) && mb_strlen($category) <= 64))
            && ($identifier === null || (is_string($identifier) && mb_strlen($identifier) <= 128)), 'Enter a defect reason and valid category and identifier lengths.');

        return DB::transaction(function () use ($payload, $actor, $reason, $category, $identifier) {
            $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->findOrFail($payload['serial_unit_id'] ?? 0);
            $order = Execution::order($unit->work_order_id, $actor, shiftSupport: true);
            $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($unit->id);
            $card = Execution::card($unit);
            Execution::require(! $unit->packed_at && ! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true), 'Select an unpacked unit still in production.');
            $plan = Execution::plan($card->release_id);

            $componentId = $payload['removed_component_id'] ?? $payload['component_id'] ?? null;
            $component = $componentId === null ? null : $unit->components()->where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($componentId);
            if ($component) {
                Execution::require(! $component->restores_lot_quota, '已撤销的误扫记录不能登记为坏件。');
                Execution::require(! BadPartCase::withTrashed()->where('tenant_id', $actor->tenant_id)->where('removed_component_id', $component->id)->exists(),
                    'This removed component already has a bad-part case.');
            }

            $substitute = $component?->substitute_approval_id
                ? DB::table('execution_substitute_approvals')->find($component->substitute_approval_id)
                : null;
            $boundStep = $component?->batch_step_id ? BatchStep::findOrFail($component->batch_step_id)->step_number : null;
            $step = isset($payload['step_no']) ? (int) $payload['step_no'] : $boundStep;
            $materialId = $substitute->primary_material_id ?? $component?->material_id ?? $payload['material_id'] ?? null;
            $revision = $substitute ? $substitute->primary_revision : $component?->actual_revision;
            $quantity = $component && $substitute ? $this->substitutes->equivalent($substitute, (float) $component->quantity) : $component?->quantity;
            Execution::require(($boundStep === null || $boundStep === $step)
                && (! isset($payload['material_id']) || (int) $payload['material_id'] === (int) $materialId)
                && ($quantity === null || ! isset($payload['quantity']) || (float) $payload['quantity'] === (float) $quantity),
                'The step, material and quantity must match the removed binding.');
            $quantity = $quantity ?? $payload['quantity'] ?? 1;
            Execution::require(is_numeric($quantity) && is_finite((float) $quantity) && (float) $quantity >= 0.0001
                && (float) $quantity <= 99999999999.9999 && round((float) $quantity, 4) === (float) $quantity,
                'Enter a valid defective quantity with up to four decimal places.');
            $materialCode = null;
            if ($materialId) {
                Material::withTrashed()->where('tenant_id', $actor->tenant_id)->findOrFail($materialId);
                $matches = collect(Execution::directBom($plan))->where('id', $materialId)
                    ->when($step !== null, fn ($rows) => $rows->where('step', $step))
                    ->when($component || array_key_exists('material_revision', $payload),
                        fn ($rows) => $rows->whereStrict('revision', $component ? $revision : $payload['material_revision']));
                Execution::require($matches->count() === 1, 'Select one matching material, revision and step from the locked BOM.');
                ['code' => $materialCode, 'revision' => $revision, 'step' => $step] = $matches->first();
            }
            if ($step !== null) {
                Execution::unitStep($plan, $step);
            }

            if ($component && ! $component->unbound_at) {
                $station = $this->installationStation($card, $step, $payload);
                $this->trace->unbindComponent($component, $actor, $reason, $station,
                    shiftSupport: true, qualityRegistration: Execution::can($actor, Execution::QUALITY));
            }
            $rework = Execution::openRework($card);
            if ($payload['raise_hold'] ?? false) {
                $retest = (int) ($payload['retest_step_no'] ?? 0);
                Execution::require($step !== null && $retest > 0, 'Select the affected operation and its downstream retest to raise a hold.');
                if (! $rework) {
                    $this->quality->openRework($unit, $step, $retest, $reason, $actor);
                    $rework = Execution::openRework($card);
                }
                Execution::require($rework->target_step === $step && $rework->test_step === $retest, 'The open rework has a different operation or retest.');
            }
            $card = Execution::card($unit);
            $case = BadPartCase::create([
                'tenant_id' => $actor->tenant_id,
                'case_no' => 'BAD-'.now()->format('Ym').'-'.Str::ulid(),
                'work_order_id' => $order->id,
                'serial_unit_id' => $unit->id,
                'card_id' => $card->id,
                'step_no' => $step,
                'cycle' => $step === null ? $card->cycle : Execution::stepCycle($card, $step),
                'removed_component_id' => $component?->id,
                'material_id' => $materialId,
                'material_code' => $materialCode,
                'material_revision' => $revision,
                'defective_identifier' => $component?->identifier ?? $identifier,
                'quantity' => $quantity,
                'defect_category' => $category,
                'defect_reason' => $reason,
                'status' => BadPartCase::REGISTERED,
                'rework_id' => $rework && $rework->target_step === $step ? $rework->id : null,
                'reported_by' => $actor->id,
                'reported_at' => now(),
            ]);
            Execution::event($unit, $actor, 'bad_part_registered', ['case_id' => $case->id, 'removed_component_id' => $component?->id]);

            return $case;
        });
    }

    public static function canCancel(User $actor): bool
    {
        return Execution::can($actor, Execution::QUALITY) || Execution::can($actor, Execution::OPERATE)
            || Execution::can($actor, Execution::SUPERVISE);
    }

    public function cancel(BadPartCase $case, string $reason, User $actor): BadPartCase
    {
        abort_unless(self::canCancel($actor), 403);
        $reason = trim($reason);
        Execution::require($reason !== '', '请填写坏件单作废原因。');

        return DB::transaction(function () use ($case, $reason, $actor) {
            $case = $this->lockCase($case, $actor);
            if ($case->status === BadPartCase::CANCELLED) {
                return $case;
            }
            Execution::require(in_array($case->status, [BadPartCase::REGISTERED, BadPartCase::QUARANTINED, BadPartCase::REISSUE_REQUESTED], true),
                '仅未复装关闭的待处置坏件单可作废。');
            if ($case->emergency_voucher_id) {
                $voucher = $case->emergencyVoucher()->where('tenant_id', $actor->tenant_id)->where('work_order_id', $case->work_order_id)
                    ->where('bad_part_case_id', $case->id)->lockForUpdate()->firstOrFail();
                if (! in_array($voucher->status, [Voucher::CANCELLED, Voucher::CLOSED], true)) {
                    if ($this->vouchers->hasIssuedMaterial($voucher)) {
                        Execution::require(! $this->vouchers->hasNetIssuedMaterial($voucher), '补发单已有在途实发物料，请先完成退料或核销再作废坏件单。');
                        $voucher->update(['status' => Voucher::CLOSED, 'exception_reason' => $reason]);
                    } else {
                        $voucher->update(['status' => Voucher::CANCELLED, 'cancelled_reason' => $reason]);
                    }
                }
            }
            $case->update(['status' => BadPartCase::CANCELLED, 'closed_by' => $actor->id, 'closed_at' => now()]);
            $unit = $case->serialUnit()->where('tenant_id', $actor->tenant_id)->where('work_order_id', $case->work_order_id)->firstOrFail();
            Execution::event($unit, $actor, 'bad_part_cancelled', ['case_id' => $case->id, 'reason' => $reason]);

            return $case;
        });
    }

    public function scanToQuarantine(BadPartCase $case, string $binCode, User $actor): BadPartCase
    {
        abort_unless(self::canQuarantine($actor), 403);
        $binCode = trim($binCode);
        Execution::require($binCode !== '' && mb_strlen($binCode) <= 128, 'Scan a valid quarantine bin code.');

        return DB::transaction(function () use ($case, $binCode, $actor) {
            $case = $this->lockCase($case, $actor);
            if ($case->quarantine_scanned_at && $case->quarantine_bin_code === $binCode) {
                return $case;
            }
            Execution::require($case->status === BadPartCase::REGISTERED, 'The bad part is no longer awaiting quarantine.');
            $bin = ReceivingLocation::where('tenant_id', $actor->tenant_id)->where('code', $binCode)
                ->where('is_active', true)->where('is_quarantine', true)->with('warehouse')->first();
            Execution::require($bin?->warehouse?->is_active && $bin->warehouse->tenant_id === $actor->tenant_id
                && $bin->warehouse->acceptsMaterials(), 'Scan an active material quarantine bin in this organization.');
            $case->update([
                'quarantine_location_id' => $bin->id,
                'quarantine_bin_code' => $bin->code,
                'quarantine_scanned_by' => $actor->id,
                'quarantine_scanned_at' => now(),
                'status' => BadPartCase::QUARANTINED,
            ]);

            return $case;
        });
    }

    public static function canQuarantine(User $actor): bool
    {
        return Execution::can($actor, Execution::OPERATE) || Execution::can($actor, Execution::QUALITY)
            || Execution::can($actor, InspectionPermissions::RECEIVE);
    }

    private function installationStation(object $card, ?int $step, array $payload): ?int
    {
        if (isset($payload['station_id'])) {
            return (int) $payload['station_id'];
        }

        return $step === null ? null : app(StationAssignments::class)->actual(
            $card, Execution::unitStep(Execution::plan($card->release_id), $step),
        );
    }

    public function requestEmergencyReissue(BadPartCase $case, User $actor, ?string $notes = null): Voucher
    {
        return $this->vouchers->createEmergencyReissue($case, $actor, notes: $notes);
    }

    /**
     * Link existing bindings or scan replacements. A multi-part scan supplies
     * each physical quantity and any substitute approval in the replacements list.
     */
    public function recordReinstall(BadPartCase $case, array $payload, User $actor): BadPartCase
    {
        Execution::authorize($actor, Execution::OPERATE);

        return app(LinesideWarehouseService::class)->transaction(function () use ($case, $payload, $actor) {
            $case = $this->lockCase($case, $actor);
            $entries = $payload['replacements'] ?? [$payload];
            $ids = $payload['replacement_binding_ids'] ?? null;
            if ($ids !== null) {
                Execution::require(is_array($ids) && array_is_list($ids) && $ids !== [] && ! isset($payload['replacements'])
                    && collect($ids)->every(fn ($id) => filter_var($id, FILTER_VALIDATE_INT) !== false && (int) $id > 0),
                    '请选择已安装的新件绑定记录。');
                $entries = array_map(fn ($id) => ['replacement_binding_id' => (int) $id], $ids);
            }
            Execution::require(is_array($entries) && array_is_list($entries) && $entries !== []
                && collect($entries)->every(fn ($entry) => is_array($entry)), 'Select or scan the installed replacements.');
            $unit = $case->serialUnit()->where('tenant_id', $actor->tenant_id)->lockForUpdate()->firstOrFail();
            if (in_array($case->status, [BadPartCase::REINSTALLED, BadPartCase::CLOSED], true)) {
                $recorded = $case->installedReplacementIds();
                $previous = $unit->components()->where('tenant_id', $actor->tenant_id)->whereKey($recorded)->get();
                $matchedIds = [];
                foreach ($entries as $entry) {
                    $available = $previous->whereNotIn('id', $matchedIds);
                    if (isset($entry['replacement_binding_id'])) {
                        $match = $available->firstWhere('id', (int) $entry['replacement_binding_id']);
                    } else {
                        $identifier = app(UnitSerialisation::class)->normalize((string) ($entry['replacement_identifier'] ?? ''));
                        $match = $available->first(fn ($row) => $row->identifier === $identifier
                            && (! isset($entry['quantity']) || (float) $entry['quantity'] === (float) $row->quantity)
                            && (! isset($entry['substitute_approval_id']) || (int) $entry['substitute_approval_id'] === $row->substitute_approval_id));
                    }
                    Execution::require($match !== null, '该坏件单已登记其他复装记录。');
                    $matchedIds[] = $match->id;
                }
                sort($matchedIds);
                sort($recorded);
                Execution::require($matchedIds === $recorded, '该坏件单已登记其他复装记录。');

                return $case;
            }
            Execution::require($case->status === BadPartCase::REISSUED, 'Receive the emergency material before recording reinstallation.');
            $voucher = $case->emergencyVoucher()->where('tenant_id', $actor->tenant_id)->where('bad_part_case_id', $case->id)->lockForUpdate()->firstOrFail();
            $line = $voucher->lines()->where('tenant_id', $actor->tenant_id)->lockForUpdate()->sole();
            $card = Execution::card($unit);
            $station = $this->installationStation($card, $case->step_no, $payload);
            $defaultQuantity = count($entries) === 1 ? $line->qty_requested : 1;
            if ($ids !== null) {
                $bindings = $unit->components()->where('tenant_id', $actor->tenant_id)->installed()
                    ->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
                Execution::require($bindings->count() === count($ids), '请选择本台仍在装且不重复的复装记录。');
            } else {
                $bindings = collect($entries)->map(function (array $entry) use ($unit, $case, $actor, $station, $defaultQuantity) {
                    if (isset($entry['replacement_binding_id'])) {
                        return $unit->components()->where('tenant_id', $actor->tenant_id)->installed()->lockForUpdate()->findOrFail($entry['replacement_binding_id']);
                    }
                    $identifier = trim((string) ($entry['replacement_identifier'] ?? ''));
                    Execution::require($identifier !== '' && $station !== null, '请在本台本工序实际认领的安装工位扫描新件。');

                    return $this->trace->bindComponent($unit, $identifier, $actor, [
                        'step_number' => $case->step_no,
                        'workstation_id' => $station,
                        'quantity' => $entry['quantity'] ?? $defaultQuantity,
                        'substitute_approval_id' => $entry['substitute_approval_id'] ?? null,
                    ], shiftSupport: true);
                })->sortBy('id')->values();
            }
            $this->verifyReplacementSources($case, $line, $unit, $bindings);
            $single = $bindings->count() === 1 ? $bindings->sole() : null;

            $reworkId = $payload['rework_id'] ?? $case->rework_id ?? Execution::openRework($card)?->id;
            if ($reworkId !== null) {
                $rework = DB::table('execution_reworks')->where('card_id', $card->id)->where('target_step', $case->step_no)->where('id', $reworkId)->firstOrFail();
                if (isset($payload['repair_notes']) && $rework->status === 'claimed') {
                    $this->quality->repair($unit, 'complete', (string) $payload['repair_notes'], $actor, $station);
                }
            }
            $line->update(['replacement_binding_id' => $single?->id]);
            $case->update([
                'replacement_binding_id' => $single?->id,
                'replacement_binding_ids' => $bindings->pluck('id')->all(),
                'replacement_identifier' => $single?->identifier,
                'rework_id' => $reworkId,
                'reinstalled_at' => $bindings->max('bound_at'),
                'retest_after_id' => DB::table('execution_tests')->where('card_id', $card->id)->max('id') ?? 0,
                'reinspection_after_id' => DB::table('execution_ipqc')->where('card_id', $card->id)->max('id') ?? 0,
                'status' => BadPartCase::REINSTALLED,
            ]);
            Execution::event($unit, $actor, 'bad_part_reinstalled', [
                'case_id' => $case->id, 'replacement_binding_id' => $single?->id, 'replacement_binding_ids' => $case->replacement_binding_ids,
            ]);

            return $case;
        });
    }

    private function verifyReplacementSources(BadPartCase $case, ExecutionMaterialVoucherLine $line, SerialUnit $unit, Collection $bindings): void
    {
        Execution::require($bindings->pluck('id')->unique()->count() === $bindings->count(), 'Select each installed replacement once.');
        $stepId = $unit->batch->steps()->where('step_number', $case->step_no)->value('id');
        $removedSerial = $case->removedComponent?->component_serial_unit_id;
        $transfers = DB::table('execution_transfers as t')->leftJoin('execution_substitute_approvals as a', 'a.id', '=', 't.substitute_approval_id')
            ->where('t.work_order_id', $case->work_order_id)->where('t.voucher_line_id', $line->id)->whereNotNull('t.signed_at')
            ->get(['t.*', 'a.primary_quantity', 'a.actual_quantity']);
        $installed = BigRational::zero();
        $bySource = [];
        foreach ($bindings as $binding) {
            Execution::require($binding->id > $case->replacement_binding_after_id && $stepId && $binding->batch_step_id === $stepId
                && (! $removedSerial || $removedSerial !== $binding->component_serial_unit_id), 'Each replacement must be a new binding at the affected operation.');
            $source = $binding->material_lot_id.':'.$binding->substitute_approval_id;
            $matching = $transfers->whereStrict('material_lot_id', $binding->material_lot_id)->whereStrict('substitute_approval_id', $binding->substitute_approval_id)
                ->filter(fn ($row) => Carbon::parse($row->signed_at)->lte($binding->bound_at));
            $quantity = MaterialHandoffService::decimilliunits($binding->quantity);
            $bySource[$source] = ($bySource[$source] ?? 0) + $quantity;
            $received = $matching->sum(fn ($row) => $this->handoff->transferDecimilliunits($row)['net_received']);
            Execution::require($quantity > 0 && $received >= $bySource[$source], 'Each replacement lot and approval must have enough signed emergency material.');
            $installed = $installed->plus($this->substitutes->projectDecimilliunits($binding->substitute_approval_id ? $matching->first() : null, $quantity))->simplified();
            Execution::require(! BadPartCase::withTrashed()->where('tenant_id', $case->tenant_id)
                ->where(fn ($query) => $query->where('replacement_binding_id', $binding->id)->orWhereJsonContains('replacement_binding_ids', $binding->id))
                ->exists(), 'A replacement binding is already linked to a bad-part case.');
        }
        Execution::require($installed->isEqualTo(BigDecimal::of($line->qty_requested)->withPointMovedRight(4)),
            'The installed bindings must account for the full emergency replacement quantity.');
    }

    public function recordRetestAndClose(BadPartCase $case, array $payload, User $actor): BadPartCase
    {
        Execution::authorize($actor, Execution::QUALITY);
        $testId = isset($payload['retest_id']) ? (int) $payload['retest_id'] : null;
        $inspectionId = isset($payload['reinspection_id']) ? (int) $payload['reinspection_id'] : null;
        $structuredHoldId = isset($payload['structured_reinspection_hold_id']) ? (int) $payload['structured_reinspection_hold_id'] : null;
        $verifiedPassId = isset($payload['verified_pass_id']) ? (int) $payload['verified_pass_id'] : null;
        $evidenceIds = array_values(array_filter([$testId, $inspectionId, $structuredHoldId, $verifiedPassId], fn ($id) => $id !== null));
        Execution::require(count($evidenceIds) === 1 && $evidenceIds[0] > 0, '请选择一条通过的复测、复检或工序完工记录。');

        return DB::transaction(function () use ($case, $testId, $inspectionId, $structuredHoldId, $verifiedPassId, $actor) {
            $case = $this->lockCase($case, $actor);
            if ($case->status === BadPartCase::CLOSED) {
                Execution::require($case->retest_id === $testId && $case->reinspection_id === $inspectionId
                    && $case->structured_reinspection_hold_id === $structuredHoldId && $case->verified_pass_id === $verifiedPassId,
                    '该坏件单已使用其他质量凭据关闭。');

                return $case;
            }
            $unit = $case->serialUnit()->where('tenant_id', $actor->tenant_id)->lockForUpdate()->firstOrFail();
            $bindingIds = $case->installedReplacementIds();
            Execution::require($case->status === BadPartCase::REINSTALLED && $case->reinstalled_at && $bindingIds !== []
                && $unit->components()->where('tenant_id', $actor->tenant_id)->installed()->whereKey($bindingIds)->count() === count($bindingIds),
                'Keep every emergency replacement installed before closing the case.');
            $this->quality->verifyBadPartRetest($unit, $case, $testId, $inspectionId, $structuredHoldId, $verifiedPassId);
            $case->update([
                'retest_id' => $testId,
                'reinspection_id' => $inspectionId,
                'structured_reinspection_hold_id' => $structuredHoldId,
                'verified_pass_id' => $verifiedPassId,
                'status' => BadPartCase::CLOSED,
                'closed_by' => $actor->id,
                'closed_at' => now(),
            ]);
            Execution::event($unit, $actor, 'bad_part_closed', [
                'case_id' => $case->id, 'retest_id' => $testId, 'reinspection_id' => $inspectionId, 'structured_reinspection_hold_id' => $structuredHoldId,
                'verified_pass_id' => $verifiedPassId,
            ]);

            return $case;
        });
    }

    private function lockCase(BadPartCase $case, User $actor): BadPartCase
    {
        $order = Execution::order($case->work_order_id, $actor, shiftSupport: true);

        return BadPartCase::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)->lockForUpdate()->findOrFail($case->id);
    }

    public static function assertNoOpenCases(SerialUnit $unit): void
    {
        $hasOpen = DB::table('execution_bad_part_cases')
            ->where('serial_unit_id', $unit->id)
            ->whereNull('deleted_at')
            ->whereNotIn('status', [BadPartCase::CLOSED, BadPartCase::CANCELLED])
            ->exists();

        Execution::require(! $hasOpen, '该整机存在未关闭的不良件处置单，请先完成闭环处置。');
    }
}
