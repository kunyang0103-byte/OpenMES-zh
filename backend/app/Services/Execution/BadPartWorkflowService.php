<?php

namespace App\Services\Execution;

use App\Models\BatchStep;
use App\Models\ExecutionBadPartCase as BadPartCase;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\Material;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\User;
use App\Services\Traceability\SerialTraceService;
use App\Support\InspectionPermissions;
use Illuminate\Support\Carbon;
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
            $order = Execution::order($unit->work_order_id, $actor);
            $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($unit->id);
            $card = Execution::card($unit);
            Execution::require(! $unit->packed_at && ! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true), 'Select an unpacked unit still in production.');
            $plan = Execution::plan($card->release_id);

            $componentId = $payload['removed_component_id'] ?? $payload['component_id'] ?? null;
            $component = $componentId === null ? null : $unit->components()->where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($componentId);
            if ($component) {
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
            Execution::require(is_numeric($quantity) && is_finite((float) $quantity) && (float) $quantity >= 0.001
                && (float) $quantity <= 99999999999.999 && round((float) $quantity, 3) === (float) $quantity,
                'Enter a valid defective quantity with up to three decimal places.');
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
                $station = isset($payload['station_id']) ? (int) $payload['station_id'] : null;
                $this->trace->unbindComponent($component, $actor, $reason, $station);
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

    public function scanToQuarantine(BadPartCase $case, string $binCode, User $actor): BadPartCase
    {
        abort_unless(Execution::can($actor, Execution::OPERATE) || Execution::can($actor, InspectionPermissions::RECEIVE), 403);
        $binCode = trim($binCode);
        Execution::require($binCode !== '' && mb_strlen($binCode) <= 64, 'Scan a valid quarantine bin code.');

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

    public function requestEmergencyReissue(BadPartCase $case, User $actor, ?string $notes = null): Voucher
    {
        return $this->vouchers->createEmergencyReissue($case, $actor, notes: $notes);
    }

    /**
     * Link an existing installation or scan it at the station. For a substitute,
     * the scan supplies the approval and physical quantity used for installation.
     */
    public function recordReinstall(BadPartCase $case, array $payload, User $actor): BadPartCase
    {
        Execution::authorize($actor, Execution::OPERATE);

        return DB::transaction(function () use ($case, $payload, $actor) {
            $case = $this->lockCase($case, $actor);
            $bindingId = isset($payload['replacement_binding_id']) ? (int) $payload['replacement_binding_id'] : null;
            $identifier = trim((string) ($payload['replacement_identifier'] ?? ''));
            if ($case->replacement_binding_id && in_array($case->status, [BadPartCase::REINSTALLED, BadPartCase::CLOSED], true)) {
                Execution::require($bindingId === $case->replacement_binding_id || ($bindingId === null && $identifier === $case->replacement_identifier),
                    'The case already records a different replacement binding.');

                return $case;
            }
            Execution::require($case->status === BadPartCase::REISSUED, 'Receive the emergency material before recording reinstallation.');
            $unit = $case->serialUnit()->where('tenant_id', $actor->tenant_id)->lockForUpdate()->firstOrFail();
            $voucher = $case->emergencyVoucher()->where('tenant_id', $actor->tenant_id)->where('bad_part_case_id', $case->id)->firstOrFail();
            $line = $voucher->lines()->where('tenant_id', $actor->tenant_id)->sole();
            $card = Execution::card($unit);
            $station = isset($payload['station_id']) ? (int) $payload['station_id'] : null;
            $binding = $bindingId === null ? null : $unit->components()->where('tenant_id', $actor->tenant_id)->installed()->findOrFail($bindingId);
            if (! $binding) {
                Execution::require($identifier !== '' && $station !== null, 'Scan the replacement identifier at its installation station.');
                $binding = $this->trace->bindComponent($unit, $identifier, $actor, [
                    'step_number' => $case->step_no,
                    'workstation_id' => $station,
                    'quantity' => $payload['quantity'] ?? $line->qty_requested,
                    'substitute_approval_id' => $payload['substitute_approval_id'] ?? null,
                ]);
            }
            $boundStep = $unit->batch->steps()->whereKey($binding->batch_step_id)->value('step_number');
            $removedSerial = $case->removedComponent?->component_serial_unit_id;
            Execution::require($binding->id > $case->replacement_binding_after_id && $boundStep === $case->step_no
                && (! $removedSerial || $removedSerial !== $binding->component_serial_unit_id), 'The replacement must be a new binding at the affected operation.');
            $transfers = DB::table('execution_transfers')->whereIn('id', $line->linked_transfer_ids ?? [])
                ->where('work_order_id', $case->work_order_id)->where('voucher_line_id', $line->id)
                ->where('material_lot_id', $binding->material_lot_id)->where('substitute_approval_id', $binding->substitute_approval_id)
                ->whereNotNull('signed_at')->get();
            $received = $transfers->filter(fn ($row) => Carbon::parse($row->signed_at)->lte($binding->bound_at))
                ->sum(fn ($row) => $this->handoff->transferQuantities($row)['net_qty']);
            $approval = $binding->substitute_approval_id ? DB::table('execution_substitute_approvals')->find($binding->substitute_approval_id) : null;
            $equivalent = $approval ? $this->substitutes->equivalent($approval, (float) $binding->quantity) : (float) $binding->quantity;
            Execution::require($received >= (float) $binding->quantity && $equivalent === (float) $line->qty_requested,
                'The replacement binding must account for the received emergency material.');
            Execution::require(! BadPartCase::withTrashed()->where('tenant_id', $actor->tenant_id)->where('replacement_binding_id', $binding->id)->exists(),
                'This replacement binding is already linked to a bad-part case.');

            $reworkId = $payload['rework_id'] ?? $case->rework_id ?? Execution::openRework($card)?->id;
            if ($reworkId !== null) {
                $rework = DB::table('execution_reworks')->where('card_id', $card->id)->where('target_step', $case->step_no)->where('id', $reworkId)->firstOrFail();
                if (isset($payload['repair_notes']) && $rework->status === 'claimed') {
                    $this->quality->repair($unit, 'complete', (string) $payload['repair_notes'], $actor, $station);
                }
            }
            $line->update(['replacement_binding_id' => $binding->id]);
            $case->update([
                'replacement_binding_id' => $binding->id,
                'replacement_identifier' => $binding->identifier,
                'rework_id' => $reworkId,
                'reinstalled_at' => $binding->bound_at,
                'retest_after_id' => DB::table('execution_tests')->where('card_id', $card->id)->max('id') ?? 0,
                'reinspection_after_id' => DB::table('execution_ipqc')->where('card_id', $card->id)->max('id') ?? 0,
                'status' => BadPartCase::REINSTALLED,
            ]);
            Execution::event($unit, $actor, 'bad_part_reinstalled', ['case_id' => $case->id, 'replacement_binding_id' => $binding->id]);

            return $case;
        });
    }

    public function recordRetestAndClose(BadPartCase $case, array $payload, User $actor): BadPartCase
    {
        Execution::authorize($actor, Execution::QUALITY);
        $testId = isset($payload['retest_id']) ? (int) $payload['retest_id'] : null;
        $inspectionId = isset($payload['reinspection_id']) ? (int) $payload['reinspection_id'] : null;
        Execution::require(($testId === null) !== ($inspectionId === null), 'Select one passing retest or re-inspection record.');

        return DB::transaction(function () use ($case, $testId, $inspectionId, $actor) {
            $case = $this->lockCase($case, $actor);
            if ($case->status === BadPartCase::CLOSED) {
                Execution::require($case->retest_id === $testId && $case->reinspection_id === $inspectionId, 'The case was closed with different quality evidence.');

                return $case;
            }
            Execution::require($case->status === BadPartCase::REINSTALLED && $case->replacementBinding?->unbound_at === null
                && $case->replacement_binding_id && $case->reinstalled_at, 'Record an installed emergency replacement before closing the case.');
            $unit = $case->serialUnit()->where('tenant_id', $actor->tenant_id)->lockForUpdate()->firstOrFail();
            $this->quality->verifyBadPartRetest($unit, $case, $testId, $inspectionId);
            $case->update([
                'retest_id' => $testId,
                'reinspection_id' => $inspectionId,
                'status' => BadPartCase::CLOSED,
                'closed_by' => $actor->id,
                'closed_at' => now(),
            ]);
            Execution::event($unit, $actor, 'bad_part_closed', ['case_id' => $case->id, 'retest_id' => $testId, 'reinspection_id' => $inspectionId]);

            return $case;
        });
    }

    private function lockCase(BadPartCase $case, User $actor): BadPartCase
    {
        $order = Execution::order($case->work_order_id, $actor);

        return BadPartCase::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)->lockForUpdate()->findOrFail($case->id);
    }
}
