<?php

namespace App\Services\Execution;

use App\Models\BatchStep;
use App\Models\ExecutionBadPartCase as BadPartCase;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\ExecutionMaterialVoucherLine;
use App\Models\Line;
use App\Models\LinesideMovement;
use App\Models\LinesideWarehouse;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Quality\ComponentRecoveryService;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Traceability\SerialTraceService;
use App\Services\Warehouse\StockDocumentService;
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
            && ($identifier === null || (is_string($identifier) && mb_strlen($identifier) <= 128)), '请填写缺陷原因，并核对缺陷类别和坏件标识的长度。');

        return DB::transaction(function () use ($payload, $actor, $reason, $category, $identifier) {
            $defect = UnitQualityService::defectCode($actor, $payload['defect_code_id'] ?? null);
            $base = [
                'tenant_id' => $actor->tenant_id, 'case_no' => 'BAD-'.now()->format('Ym').'-'.Str::ulid(),
                'defect_code_id' => $defect?->id, 'defect_category' => $category ?? $defect?->category, 'defect_reason' => $reason,
                'status' => BadPartCase::REGISTERED, 'reported_by' => $actor->id, 'reported_at' => now(),
            ];
            if (! isset($payload['serial_unit_id'])) {
                return $this->registerUnboxing($payload, $actor, $base);
            }
            $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->findOrFail($payload['serial_unit_id']);
            $order = Execution::order($unit->work_order_id, $actor, shiftSupport: true);
            abort_if(isset($payload['work_order_id']) && (int) $payload['work_order_id'] !== $order->id, 404);
            $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)->lockForUpdate()->findOrFail($unit->id);
            $card = Execution::card($unit);
            Execution::require(! $unit->packed_at && ! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true), '请选择尚未包装的在制整机。');
            Execution::require(! SemiFinishedStockService::stored($card->id), '半成品已入库，请先撤销入库。若已安装，请从上级整机登记坏件。');
            $plan = Execution::plan($card->release_id);

            $componentId = $payload['removed_component_id'] ?? $payload['component_id'] ?? null;
            $component = $componentId === null ? null : $unit->components()->where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($componentId);
            if ($component) {
                Execution::require(! $component->restores_lot_quota, '已撤销的误扫记录不能登记为坏件。');
                Execution::require(! BadPartCase::withTrashed()->where('tenant_id', $actor->tenant_id)->where('removed_component_id', $component->id)->exists(),
                    '该拆回件已登记坏件单。');
                Execution::require(! isset($payload['material_lot_id']) || (int) $payload['material_lot_id'] === $component->material_lot_id,
                    '物料批次与原装件不一致。');
                Execution::require(! DB::table('execution_component_recoveries')->where('binding_id', $component->id)->whereNotNull('decision')->exists(),
                    '该拆回件已完成质量判定，不能再次登记。');
            }

            $substitute = $component?->substitute_approval_id
                ? DB::table('execution_substitute_approvals')->where('tenant_id', $actor->tenant_id)->where('id', $component->substitute_approval_id)->firstOrFail()
                : null;
            $boundStep = $component?->batch_step_id ? BatchStep::findOrFail($component->batch_step_id)->step_number : null;
            $step = isset($payload['step_no']) ? (int) $payload['step_no'] : $boundStep;
            $materialId = $substitute->primary_material_id ?? $component?->material_id ?? $payload['material_id'] ?? null;
            $revision = $substitute ? $substitute->primary_revision : $component?->actual_revision;
            $quantity = $component && $substitute ? $this->substitutes->equivalent($substitute, (float) $component->quantity) : $component?->quantity;
            Execution::require(($boundStep === null || $boundStep === $step)
                && (! isset($payload['material_id']) || (int) $payload['material_id'] === (int) $materialId)
                && ($quantity === null || ! isset($payload['quantity']) || (float) $payload['quantity'] === (float) $quantity),
                '工序、物料和数量须与原装件绑定记录一致。');
            $quantity = $quantity ?? $payload['quantity'] ?? 1;
            $this->requireQuantity($quantity);
            $materialCode = null;
            $matched = null;
            $captureMode = $component?->captured_tracking_type;
            if ($materialId) {
                $material = Material::withTrashed()->where('tenant_id', $actor->tenant_id)->findOrFail($materialId);
                $matches = collect(Execution::directBom($plan))->where('id', $materialId)
                    ->when($step !== null, fn ($rows) => $rows->where('step', $step))
                    ->when($component || array_key_exists('material_revision', $payload),
                        fn ($rows) => $rows->whereStrict('revision', $component ? $revision : $payload['material_revision']));
                Execution::require($matches->count() === 1, '请从锁定的物料清单中选择唯一匹配的物料、版本和工序。');
                $matched = $matches->first();
                $captureMode ??= Execution::captureMode($matched, $material->tracking_type);
                ['code' => $materialCode, 'revision' => $revision, 'step' => $step] = $matched;
            }
            if ($step !== null) {
                Execution::unitStep($plan, $step);
            }
            if (! $component && isset($payload['material_lot_id'])) {
                Execution::require($matched !== null, '请同时选择该批次的物料。');
                $lot = $this->signedLot($order, $payload['material_lot_id'], $materialId, $quantity, $revision);
                $identifier = $this->unmountedIdentifier($lot, $identifier, $quantity, $captureMode);
            }

            $rework = Execution::openRework($card);
            $raiseHold = $payload['raise_hold'] ?? false;
            if ($raiseHold) {
                $retest = (int) ($payload['retest_step_no'] ?? 0);
                Execution::require($step !== null && $retest > 0, '请选择受影响工序及后续复检工序。');
                if ($rework) {
                    Execution::require($rework->target_step === $step && $rework->test_step === $retest, '已开启返工单的返工或复检工序不一致。');
                } else {
                    Execution::authorize($actor, Execution::QUALITY);
                }
            }
            $completedStation = null;
            if ($component && ! $component->unbound_at) {
                if ($raiseHold && ! $rework && $step !== null && DB::table('execution_passes')
                    ->where(['card_id' => $card->id, 'step_no' => $step])->whereNull('invalidated_at')->whereNotNull('finished_at')->exists()) {
                    // Opening rework invalidates the completed pass and releases its station claim.
                    Execution::require($matched !== null && $matched['id'] === ($substitute->primary_material_id ?? $component->material_id),
                        '该组件缺少锁定 BOM 物料记录。');
                    $completedStation = app(StationAssignments::class)->actual($card, Execution::unitStep($plan, $step));
                    Execution::require($completedStation && (! isset($payload['station_id']) || (int) $payload['station_id'] === $completedStation),
                        '请在本台本工序实际认领的工位办理。');
                } else {
                    $this->trace->unbindComponent($component, $actor, mb_substr($reason, 0, 500), $this->installationStation($card, $step, $payload),
                        shiftSupport: true, qualityRegistration: Execution::can($actor, Execution::QUALITY));
                }
            }
            if ($raiseHold && ! $rework) {
                $this->quality->openRework($unit, $step, $retest, $reason, $actor,
                    maxReworkOverrideReason: $payload['max_rework_override_reason'] ?? null);
                $rework = Execution::openRework($card);
                Execution::require($rework?->target_step === $step && $rework->test_step === $retest, '返工单未按指定工序开启。');
            }
            $card = Execution::card($unit);
            if ($completedStation !== null) {
                $this->removeOnNewHold($component, $unit, $card, $plan, $rework, $completedStation, $actor, $reason);
            }
            $case = BadPartCase::create([
                ...$base,
                'work_order_id' => $order->id,
                'serial_unit_id' => $unit->id,
                'card_id' => $card->id,
                'step_no' => $step,
                'cycle' => $step === null ? $card->cycle : Execution::stepCycle($card, $step),
                'removed_component_id' => $component?->id,
                'material_lot_id' => $component?->material_lot_id ?? $payload['material_lot_id'] ?? null,
                'replacement_binding_after_id' => $unit->components()->where('tenant_id', $actor->tenant_id)->max('id') ?? 0,
                'material_id' => $materialId,
                'material_code' => $materialCode,
                'material_revision' => $revision,
                'capture_mode' => $captureMode,
                'defective_identifier' => $component?->identifier ?? $identifier,
                'quantity' => $quantity,
                'rework_id' => $rework && $rework->target_step === $step ? $rework->id : null,
            ]);
            Execution::event($unit, $actor, 'bad_part_registered', ['case_id' => $case->id, 'removed_component_id' => $component?->id]);

            return $case;
        }, 3);
    }

    /** Quality removes the failed part on the original bench. The new repair remains unclaimed for production. */
    private function removeOnNewHold(SerialUnitComponent $component, SerialUnit $unit, object $card, array $plan,
        object $rework, int $station, User $actor, string $reason): void
    {
        Execution::require($rework->status === 'open' && $rework->opened_by === $actor->id
            && Execution::readyStep($card, $plan, $rework->target_step) !== null
            && Execution::holds($card)->where(['card_id' => $card->id, 'step_no' => $rework->test_step])->exists(),
            '请先冻结整机并为原装件工序开启返工。');
        Execution::assertReworkHolds($unit->refresh(), $card, $rework);
        Execution::require(Workstation::active()->where('tenant_id', $actor->tenant_id)
            ->where('line_id', $unit->workOrder->line_id)->whereKey($station)->exists(), '工位未启用或不属于本工单产线。');

        // The order, parent and binding are already locked by register(). Preserve the child lock,
        // recovery and genealogy of a normal removal without granting a repair claim to the inspector.
        if ($component->component_serial_unit_id !== null) {
            Execution::lockForNoKeyUpdate(SerialUnit::where('tenant_id', $actor->tenant_id))->findOrFail($component->component_serial_unit_id);
        }
        // Both trace columns are limited to 500 characters. The case and the ticket retain the full reason.
        $note = mb_substr($reason, 0, 500);
        $component->update(['unbound_at' => now(), 'unbound_by_id' => $actor->id, 'unbind_reason' => $note, 'restores_lot_quota' => false]);
        app(ComponentRecoveryService::class)->recordRemoval($component, $actor);
        $this->trace->recordStep($unit, $actor, null, [
            'workstation_id' => $station, 'notes' => $note,
            'parameters' => ['event' => 'component_unbound', 'binding_id' => $component->id,
                'identifier' => $component->identifier, 'restore_quota' => false],
        ]);
    }

    private function requireQuantity(mixed $quantity): void
    {
        Execution::require(is_numeric($quantity) && is_finite((float) $quantity) && (float) $quantity >= 0.0001
            && (float) $quantity <= 99999999999.9999 && round((float) $quantity, 4) === (float) $quantity,
            '坏件数量须为正数，最多保留四位小数。');
    }

    private function registerUnboxing(array $payload, User $actor, array $base): BadPartCase
    {
        Execution::require(isset($payload['work_order_id'], $payload['material_id'], $payload['material_lot_id'], $payload['quantity'])
            && ! isset($payload['component_id']) && ! isset($payload['removed_component_id']) && ! ($payload['raise_hold'] ?? false),
            '开箱坏件须填写工单、物料、批次和数量，不能关联整机拆件或发起单台返工。');
        $this->requireQuantity($payload['quantity']);
        $order = Execution::order($payload['work_order_id'], $actor, shiftSupport: true);
        Execution::require(in_array($order->status, [WorkOrder::STATUS_ACCEPTED, WorkOrder::STATUS_IN_PROGRESS], true),
            '请为开箱坏件选择已下达或生产中的工单。');
        $material = Material::where('tenant_id', $actor->tenant_id)->findOrFail($payload['material_id']);
        $lot = $this->signedLot($order, $payload['material_lot_id'], $material->id, $payload['quantity'], $payload['material_revision'] ?? null);
        $revision = $this->handoff->revision($lot);
        $step = isset($payload['step_no']) ? (int) $payload['step_no'] : null;
        $matches = $this->unmountedBomRows($order->execution_release_id, $material->id, $revision, $step);
        if ($order->execution_release_id) {
            $steps = $matches->pluck('step')->filter()->unique();
            Execution::require($step === null || $steps->contains($step), '该工序未使用所选物料和版本。');
            $step ??= $steps->count() === 1 ? $steps->first() : null;
        }
        $captureMode = $this->unmountedCaptureMode($matches, $material->tracking_type);

        return BadPartCase::create([
            ...$base, 'work_order_id' => $order->id, 'serial_unit_id' => null, 'card_id' => null, 'step_no' => $step,
            'material_id' => $material->id, 'material_code' => $material->code, 'material_revision' => $revision,
            'material_lot_id' => $lot->id, 'quantity' => $payload['quantity'], 'capture_mode' => $captureMode,
            'defective_identifier' => $this->unmountedIdentifier($lot, $payload['defective_identifier'] ?? null, $payload['quantity'], $captureMode)
                ?? ($captureMode === 'serial' ? null : $lot->lot_number),
        ]);
    }

    private function unmountedBomRows(?int $releaseId, int $materialId, ?string $revision, ?int $step): Collection
    {
        return collect($releaseId ? Execution::directBom(Execution::plan($releaseId)) : [])
            ->where('id', $materialId)->whereStrict('revision', $revision)
            ->when($step !== null, fn ($rows) => $rows->where('step', $step));
    }

    private function unmountedCaptureMode(Collection $matches, ?string $liveTracking): string
    {
        $modes = $matches->map(fn ($row) => Execution::captureMode($row, $liveTracking))->unique();
        Execution::require($modes->count() <= 1, '该物料有多种追溯采集方式，请指定坏件所属工序。');

        return $modes->count() === 1 ? $modes->first() : ($liveTracking ?? 'none');
    }

    /** The signed lot stays locked through registration or quarantine, as it does during binding. */
    private function unmountedIdentifier(MaterialLot $lot, ?string $identifier, string|float $quantity, string $captureMode): ?string
    {
        if ($identifier === null || $captureMode !== 'serial') {
            return $identifier;
        }
        $sn = app(UnitSerialisation::class)->normalize($identifier);
        Execution::require(filled($sn), '请扫描有效的坏件序列号。');
        $units = SerialUnit::where('tenant_id', $lot->tenant_id);
        $part = (clone $units)->where('serial_no', $sn)->first();
        if ($part) {
            Execution::require($part->material_id === $lot->material_id && (int) ($part->extra_data['received_lot_id'] ?? 0) === $lot->id,
                '该零件序列号不属于所选物料批次。');
            Execution::require((float) $quantity === 1.0 && $part->status === SerialUnit::STATUS_COMPLETED,
                '已登记序列号的坏件须逐件登记，且零件状态须可用。');
        } else {
            Execution::require(! $units->where('material_id', $lot->material_id)->whereNotNull('serial_no')
                ->whereIn('extra_data->received_lot_id', [$lot->id, (string) $lot->id])->exists(),
                '请扫描所选批次已登记的零件序列号。');
        }
        Execution::require(! SerialUnitComponent::where('tenant_id', $lot->tenant_id)->installed()
            ->where(fn ($q) => $q->where('identifier', $sn)->when($part, fn ($q) => $q->orWhere('component_serial_unit_id', $part->id)))
            ->exists(), '该序列号零件已在装，请从原整机登记拆件。');
        $quarantined = $part ? app(LotSerialRegistry::class)->isQuarantined($part)
            : BadPartCase::where('tenant_id', $lot->tenant_id)->where('material_lot_id', $lot->id)->where('defective_identifier', $sn)
                ->whereNull('removed_component_id')->whereNotNull('quarantine_scanned_at')->where('status', '!=', BadPartCase::CANCELLED)
                ->where(fn ($q) => $q->whereNull('capture_mode')->orWhere('capture_mode', 'serial'))
                ->where(fn ($q) => $q->whereNull('quarantine_disposition')->orWhereIn('quarantine_disposition', ['scrapped', 'returned_to_supplier']))
                ->exists();
        Execution::require(! $quarantined, '该零件序列号已隔离、报废或退回供应商。');

        return $sn;
    }

    public function signedLots(WorkOrder $order): Collection
    {
        return $this->lotBalances($order, includeSerialDeficit: true)->filter(fn ($lot) => $lot['available_quantity'] > 0)->values();
    }

    /** Removed bindings keep their original debit. Unmounted defects reserve stock directly. */
    private function lotBalances(WorkOrder $order, ?array $lotIds = null, ?int $exceptCase = null, bool $includeSerialDeficit = false): Collection
    {
        $transfers = $this->handoff->signedBindingTransfers($order->id)
            ->where('d.tenant_id', $order->tenant_id)->whereNull('t.substitute_approval_id')
            ->when($lotIds !== null, fn ($q) => $q->whereIn('t.material_lot_id', $lotIds))
            ->get(['t.*'])->groupBy('material_lot_id');
        if ($transfers->isEmpty()) {
            return collect();
        }
        $used = SerialUnitComponent::where('tenant_id', $order->tenant_id)->whereNull('substitute_approval_id')
            ->whereIn('serial_unit_id', SerialUnit::where('tenant_id', $order->tenant_id)->where('work_order_id', $order->id)->select('id'))
            ->whereIn('material_lot_id', $transfers->keys())->where(fn ($q) => $q->whereNull('unbound_at')->orWhere('restores_lot_quota', false))
            ->groupBy('material_lot_id')->selectRaw('material_lot_id, sum(quantity) as qty')->pluck('qty', 'material_lot_id');
        $reserved = BadPartCase::where('tenant_id', $order->tenant_id)->where('work_order_id', $order->id)
            ->whereIn('material_lot_id', $transfers->keys())->whereNull('removed_component_id')->where('status', '!=', BadPartCase::CANCELLED)
            ->when($exceptCase !== null, fn ($q) => $q->whereKeyNot($exceptCase))
            ->groupBy('material_lot_id')->selectRaw('material_lot_id, sum(quantity) as qty')->pluck('qty', 'material_lot_id');

        $lots = MaterialLot::where('tenant_id', $order->tenant_id)->whereKey($transfers->keys())
            ->with(['material' => fn ($q) => $q->where('tenant_id', $order->tenant_id)->select('id', 'code', 'name', 'tracking_type')])
            ->orderBy('lot_number')->get()->filter(fn ($lot) => $lot->material !== null);
        $pools = $includeSerialDeficit ? app(LotSerialRegistry::class)->poolsForLots($order->tenant_id, $lots) : [];

        return $lots->map(function ($lot) use ($transfers, $used, $reserved, $pools) {
            $rows = $transfers->get($lot->id);
            $received = $rows->sum(fn ($row) => $this->handoff->transferDecimilliunits($row)['net_received']);
            $available = $received - MaterialHandoffService::decimilliunits($used->get($lot->id, 0))
                - MaterialHandoffService::decimilliunits($reserved->get($lot->id, 0));

            return [
                'id' => $lot->id, 'material_lot_id' => $lot->id, 'lot_number' => $lot->lot_number,
                'material_id' => $lot->material_id, 'material_code' => $lot->material->code, 'material_name' => $lot->material->name,
                'material_revision' => $rows->first()->actual_revision ?? $lot->extra_data['revision'] ?? null,
                'net_received' => $received / 10000, 'available_quantity' => $available / 10000,
                'serial_deficit' => $pools[$lot->id]['serial_deficit'] ?? null,
            ];
        });
    }

    private function signedLot(WorkOrder $order, int $lotId, int $materialId, string|float $quantity, ?string $revision, ?int $exceptCase = null): MaterialLot
    {
        $lot = MaterialLot::where('tenant_id', $order->tenant_id)->where('material_id', $materialId)->lockForUpdate()->findOrFail($lotId);
        Execution::require($revision === null || $revision === $this->handoff->revision($lot), '物料版本与实收批次不一致。');
        $row = $this->lotBalances($order, [$lot->id], $exceptCase)->first();
        Execution::require($row && MaterialHandoffService::decimilliunits($row['available_quantity']) >= MaterialHandoffService::decimilliunits($quantity),
            '该批次在本工单没有足够的已签收可用数量。');

        return $lot;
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
            [$case, $order, $unit] = $this->lockCase($case, $actor);
            if ($case->status === BadPartCase::CANCELLED) {
                return $case;
            }
            Execution::require($case->quarantine_disposition === null, '已完成隔离处置的坏件单不能作废。');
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
            if ($case->quarantine_scanned_at && ! $case->removed_component_id) {
                $this->reverseQuarantine($case, $order, $actor, $reason);
            }
            $case->update(['status' => BadPartCase::CANCELLED, 'closed_by' => $actor->id, 'closed_at' => now()]);
            if ($unit) {
                Execution::event($unit, $actor, 'bad_part_cancelled', ['case_id' => $case->id, 'reason' => $reason]);
            }

            return $case;
        });
    }

    public function scanToQuarantine(BadPartCase $case, string $binCode, User $actor): BadPartCase
    {
        abort_unless(self::canQuarantine($actor), 403);
        $binCode = trim($binCode);
        Execution::require($binCode !== '' && mb_strlen($binCode) <= 128, '请扫描有效的隔离库位码。');

        return DB::transaction(function () use ($case, $binCode, $actor) {
            [$case, $order, $unit] = $this->lockCase($case, $actor);
            Execution::require($case->status !== BadPartCase::CANCELLED, '已作废的坏件单不能隔离。');
            if ($case->quarantine_scanned_at && $case->quarantine_bin_code === $binCode) {
                return $case;
            }
            Execution::require($case->status === BadPartCase::REGISTERED, '该坏件已不在待隔离状态。');
            $bin = ReceivingLocation::where('tenant_id', $actor->tenant_id)->where('code', $binCode)
                ->where('is_active', true)->where('is_quarantine', true)->with('warehouse')->first();
            Execution::require($bin?->warehouse?->is_active && $bin->warehouse->tenant_id === $actor->tenant_id
                && $bin->warehouse->acceptsMaterials(), '请扫描本组织启用的物料隔离库位。');
            if (! $case->removed_component_id) {
                Execution::require($case->material_lot_id !== null && $case->material_id !== null, '未安装坏件须指定已签收的物料批次后再隔离。');
                $lot = $this->signedLot($order, $case->material_lot_id, $case->material_id, $case->quantity, $case->material_revision, $case->id);
                if ($case->capture_mode === null) {
                    $releaseId = $unit ? Execution::card($unit)->release_id : $order->execution_release_id;
                    $matches = $this->unmountedBomRows($releaseId, $case->material_id, $case->material_revision, $case->step_no);
                    $case->capture_mode = $this->unmountedCaptureMode($matches, $lot->material?->tracking_type);
                }
                $case->defective_identifier = $this->unmountedIdentifier($lot, $case->defective_identifier, $case->quantity, $case->capture_mode);
            }
            $this->postQuarantine($case, $order, $actor);
            $case->update([
                'quarantine_location_id' => $bin->id,
                'quarantine_bin_code' => $bin->code,
                'quarantine_scanned_by' => $actor->id,
                'quarantine_scanned_at' => now(),
                'status' => BadPartCase::QUARANTINED,
            ]);
            if ($unit) {
                Execution::event($unit, $actor, 'bad_part_quarantined', ['case_id' => $case->id, 'bin' => $bin->code]);
            }

            return $case;
        }, 3);
    }

    private function postQuarantine(BadPartCase $case, WorkOrder $order, User $actor): void
    {
        $binding = $case->removedComponent;
        $lotId = $binding?->material_lot_id ?? $case->material_lot_id;
        if ($lotId === null || ! $order->line_id || ! $case->material_id) {
            return;
        }
        $material = Material::withTrashed()->where('tenant_id', $order->tenant_id)->findOrFail($binding?->material_id ?? $case->material_id);
        $quantity = $binding?->quantity ?? $case->quantity;
        $source = LinesideMovement::where('tenant_id', $order->tenant_id)->where('work_order_id', $order->id)
            ->where('material_id', $material->id)->where('material_lot_id', $lotId);
        $original = $binding
            ? $source->where('movement_type', 'component_bind')->where('idempotency_key', "component_bind:{$binding->id}")->first()
            : $source->whereIn('movement_type', ['receive_transfer', 'receive_supplement'])->latest('id')->first();
        if ($binding && ! $original) {
            return;
        }
        $line = Line::where('tenant_id', $order->tenant_id)->findOrFail($order->line_id);
        $warehouse = app(LinesideWarehouseService::class)->resolveForLine($line);
        $entry = [
            'line_id' => $order->line_id,
            'work_order_id' => $order->id, 'serial_unit_id' => $case->serial_unit_id, 'material_id' => $material->id,
            'material_revision' => $binding ? $binding->actual_revision : $case->material_revision,
            'material_lot_id' => $lotId, 'uom' => $original?->uom ?? $material->unit_of_measure,
            'category' => $original?->category ?? ($material->is_manufactured ? 'semi_finished' : 'main_material'),
            'reference' => $case->case_no, 'reason' => $case->defect_reason, 'performed_by' => $actor->id,
            'project_ref' => $order->erp_project_no ?: $order->customer_order_no,
        ];
        $entries = [];
        if ($binding) {
            // Reclassify the original debit. A physical removal never restores the signed BOM quota.
            $entries[] = [...$entry, 'movement_type' => 'bind_restore', 'quantity_delta' => $quantity,
                'idempotency_key' => "bad_part_unbind:{$case->id}"];
        }
        $entries[] = [...$entry, 'movement_type' => 'bad_part_quarantine', 'quantity_delta' => '-'.$quantity,
            'idempotency_key' => "bad_part_quarantine:{$case->id}"];
        app(LinesideLedger::class)->post($warehouse, $entries);
    }

    private function reverseQuarantine(BadPartCase $case, WorkOrder $order, User $actor, string $reason): void
    {
        $debit = LinesideMovement::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)
            ->where('idempotency_key', "bad_part_quarantine:{$case->id}")->first();
        if (! $debit) {
            return;
        }
        $warehouse = LinesideWarehouse::where('tenant_id', $actor->tenant_id)->findOrFail($debit->lineside_warehouse_id);
        app(LinesideLedger::class)->post($warehouse, [[
            ...$debit->only('work_order_id', 'serial_unit_id', 'material_id', 'material_lot_id', 'material_revision', 'uom', 'category', 'reference', 'project_ref'),
            'line_id' => $debit->line_id ?? $order->line_id,
            'movement_type' => 'bind_restore', 'quantity_delta' => (string) LinesideLedger::quantity($debit->quantity_delta)->negated(),
            'idempotency_key' => "bad_part_cancel:{$case->id}", 'performed_by' => $actor->id, 'reason' => $reason,
        ]]);
    }

    public static function canQuarantine(User $actor): bool
    {
        return Execution::can($actor, Execution::OPERATE) || Execution::can($actor, Execution::QUALITY)
            || Execution::can($actor, InspectionPermissions::RECEIVE);
    }

    public static function canDispose(User $actor): bool
    {
        return Execution::can($actor, Execution::QUALITY) || Execution::can($actor, Execution::SUPERVISE);
    }

    public function disposeQuarantined(BadPartCase $case, string $disposition, User $actor, ?string $notes = null, ?string $reference = null): BadPartCase
    {
        abort_unless(self::canDispose($actor), 403);
        $labels = ['scrapped' => '报废', 'returned_to_supplier' => '退回供应商', 'reinspected_ok' => '复检合格'];
        Execution::require(isset($labels[$disposition]) && mb_strlen($notes ?? '') <= 1500 && mb_strlen($reference ?? '') <= 120,
            '请核对隔离处置方式、处置说明和凭证编号。');

        return DB::transaction(function () use ($case, $disposition, $actor, $notes, $reference, $labels) {
            [$case, $order, $unit] = $this->lockCase($case, $actor, lockPart: $disposition === 'reinspected_ok');
            Execution::require($case->quarantine_scanned_at && $case->quarantine_disposition === null && $case->status !== BadPartCase::CANCELLED,
                '仅可处置已扫码隔离、尚未判定且未作废的坏件。');
            $recovery = $case->removed_component_id ? DB::table('execution_component_recoveries')
                ->where('binding_id', $case->removed_component_id)->lockForUpdate()->first() : null;
            Execution::require(! $recovery || ($recovery->removed_at && ! $recovery->decision && ! $recovery->decided_at),
                '拆回件尚未拆除或已判定，请核对拆回记录。');
            $document = $disposition === 'reinspected_ok' ? $this->restoreLot($case, $order, $actor) : null;
            $now = now();
            if ($recovery) {
                // The same physical piece cannot also generate a second receipt via salvage.
                DB::table('execution_component_recoveries')->where('id', $recovery->id)->update([
                    'decision' => $document ? 'released' : 'rejected', 'decided_at' => $now, 'decided_by' => $actor->id,
                    'decision_reason' => $labels[$disposition].' '.$case->case_no.' '.$notes,
                    'stock_document_id' => $document?->id,
                    'recovered_lot_id' => $document ? ($case->material_lot_id ?? $case->removedComponent?->material_lot_id) : null,
                ]);
            }
            $changes = [
                'quarantine_disposition' => $disposition, 'quarantine_disposition_notes' => $notes, 'quarantine_disposition_ref' => $reference,
                'quarantine_disposed_by' => $actor->id, 'quarantine_disposed_at' => $now, 'quarantine_stock_document_id' => $document?->id,
            ];
            // A unit still needs its own replacement and retest, even when the physical part has left quarantine.
            if (! $unit && $case->status !== BadPartCase::REISSUE_REQUESTED) {
                $changes += ['status' => BadPartCase::CLOSED, 'closed_by' => $actor->id, 'closed_at' => $now];
            }
            $case->update($changes);
            if ($unit) {
                Execution::event($unit, $actor, 'bad_part_disposed', ['case_id' => $case->id, 'disposition' => $disposition,
                    'reference' => $reference, 'notes' => $notes, 'stock_document_id' => $document?->id]);
            }

            return $case;
        }, 3);
    }

    private function restoreLot(BadPartCase $case, WorkOrder $order, User $actor): StockDocument
    {
        $binding = $case->removedComponent;
        $lotId = $binding?->material_lot_id ?? $case->material_lot_id;
        Execution::require($lotId && (! $binding || ($binding->unbound_at && ! $binding->restores_lot_quota)),
            '缺少原始物料批次或有效拆件记录，无法恢复库存。');
        $material = Material::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($binding?->material_id ?? $case->material_id);
        $lot = MaterialLot::where('tenant_id', $actor->tenant_id)->where('material_id', $material->id)
            ->lockForUpdate()->findOrFail($lotId);
        $quantity = $binding?->quantity ?? $case->quantity;
        $this->requireQuantity($quantity);
        $revision = $binding ? $binding->actual_revision : $case->material_revision;
        Execution::require($this->usableLot($lot) && $revision === $this->handoff->revision($lot)
            && $lot->warehouse()->where('tenant_id', $actor->tenant_id)->active()->forIssuableMaterials()->exists(),
            '原批次已停用、过期、版本不符或原物料仓不可用，不能恢复库存。');
        Execution::require(BigDecimal::of($lot->quantity_available)->plus($quantity)->isLessThanOrEqualTo($lot->quantity_received),
            '复检回库数量超过原批次已领用数量。');
        if ($binding && ($binding->component_serial_unit_id || ($binding->captured_tracking_type ?? $material->tracking_type) === 'serial')) {
            $part = $binding->componentUnit;
            Execution::require($part?->serial_no && $part->material_id === $material->id && (float) $quantity === 1.0
                && $part->status === SerialUnit::STATUS_COMPLETED && ! MaterialLotStopService::holds($part)
                && ! $part->installedIn()->installed()->exists(), '该序列号零件已重新安装或不可用，无法回库。');
        }
        $stock = app(StockDocumentService::class);
        // Like salvage, this is a quality receipt linked by case, not a return against an execution transfer.
        $document = $stock->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_RECEIPT, 'tenant_id' => $actor->tenant_id,
            'warehouse_id' => $lot->warehouse_id, 'source_key' => "bad_part_reinspection:{$case->id}",
            'notes' => "坏件复检合格回库 {$case->case_no} 工单 {$order->order_no}",
            'lines' => [['material_id' => $material->id, 'material_lot_id' => $lot->id, 'lot_number' => $lot->lot_number,
                'quantity' => $quantity, 'unit_of_measure' => $material->unit_of_measure]],
        ], $actor);

        return $stock->post($document, $actor);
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

    public static function canRequestEmergencyReissue(BadPartCase $case): bool
    {
        return $case->emergency_voucher_id !== null || $case->status === BadPartCase::QUARANTINED
            || ($case->isLinesideReplenishment() && $case->quarantine_scanned_at !== null)
            || ($case->serial_unit_id === null && $case->quarantine_scanned_at !== null && $case->status === BadPartCase::CLOSED
                && in_array($case->quarantine_disposition, ['scrapped', 'returned_to_supplier'], true));
    }

    public function requestEmergencyReissue(BadPartCase $case, User $actor, ?string $notes = null): Voucher
    {
        Execution::authorize($actor, Execution::OPERATE);

        return DB::transaction(function () use ($case, $actor, $notes) {
            [$case] = $this->lockCase($case, $actor);
            Execution::require(self::canRequestEmergencyReissue($case), '请先确认坏件物料并扫码隔离后再申请补发。');

            return $this->vouchers->createEmergencyReissue($case, $actor, notes: $notes);
        }, 3);
    }

    /**
     * Link existing bindings or scan replacements. A multi-part scan supplies
     * each physical quantity and any substitute approval in the replacements list.
     */
    public function recordReinstall(BadPartCase $case, array $payload, User $actor): BadPartCase
    {
        Execution::authorize($actor, Execution::OPERATE);

        return app(LinesideWarehouseService::class)->transaction(function () use ($case, $payload, $actor) {
            [$case, , $unit] = $this->lockCase($case, $actor);
            Execution::require($unit !== null, '开箱坏件没有关联整机，无需复装。');
            $mode = $payload['replacement_source_mode'] ?? $case->replacement_source_mode ?? 'emergency_voucher';
            Execution::require(in_array($mode, ['emergency_voucher', 'lineside_pool'], true), '请选择紧急补发单或线边已签收物料。');
            $entries = $payload['replacements'] ?? [$payload];
            $ids = $payload['replacement_binding_ids'] ?? null;
            if ($ids !== null) {
                Execution::require(is_array($ids) && array_is_list($ids) && $ids !== [] && ! isset($payload['replacements'])
                    && collect($ids)->every(fn ($id) => filter_var($id, FILTER_VALIDATE_INT) !== false && (int) $id > 0),
                    '请选择已安装的新件绑定记录。');
                $entries = array_map(fn ($id) => ['replacement_binding_id' => (int) $id], $ids);
            }
            Execution::require(is_array($entries) && array_is_list($entries) && $entries !== []
                && collect($entries)->every(fn ($entry) => is_array($entry)), '请选择或扫描已安装的新件。');
            if (in_array($case->status, [BadPartCase::REINSTALLED, BadPartCase::CLOSED], true)) {
                Execution::require(($case->replacement_source_mode ?? 'emergency_voucher') === $mode, '该坏件单已登记其他复装来源。');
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
            Execution::require($case->quarantine_scanned_at && $case->step_no && $case->material_id
                && in_array($case->status, [BadPartCase::QUARANTINED, BadPartCase::REISSUE_REQUESTED, BadPartCase::REISSUED], true),
                '请先确认物料和工序并完成坏件隔离。');
            $line = null;
            if ($mode === 'emergency_voucher') {
                Execution::require($case->status === BadPartCase::REISSUED, '请先签收紧急补发物料或选择线边已签收物料。');
                $voucher = $case->emergencyVoucher()->where('tenant_id', $actor->tenant_id)->where('work_order_id', $case->work_order_id)
                    ->where('bad_part_case_id', $case->id)->where('voucher_type', Voucher::EMERGENCY_REISSUE)->lockForUpdate()->firstOrFail();
                $line = $voucher->lines()->where('tenant_id', $actor->tenant_id)->lockForUpdate()->sole();
            }
            $card = Execution::card($unit);
            $step = Execution::unitStep(Execution::plan($card->release_id), $case->step_no);
            $station = app(StationAssignments::class)->at($unit, $card, $step, $actor, $payload['station_id'] ?? null, shiftSupport: true);
            $defaultQuantity = count($entries) === 1 ? ($line?->qty_requested ?? $case->quantity) : 1;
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

            $reworkId = $payload['rework_id'] ?? $case->rework_id;
            if ($reworkId === null) {
                $open = Execution::openRework($card);
                $reworkId = $open && $open->target_step === $case->step_no ? $open->id : null;
            }
            if ($reworkId !== null) {
                $rework = DB::table('execution_reworks')->where('card_id', $card->id)->where('target_step', $case->step_no)->where('id', $reworkId)->firstOrFail();
                if (isset($payload['repair_notes']) && $rework->status === 'claimed') {
                    $this->quality->repair($unit, 'complete', (string) $payload['repair_notes'], $actor, $station);
                }
            }
            $line?->update(['replacement_binding_id' => $single?->id]);
            $case->update([
                'replacement_source_mode' => $mode,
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
                'case_id' => $case->id, 'replacement_source_mode' => $mode, 'replacement_binding_id' => $single?->id,
                'replacement_binding_ids' => $case->replacement_binding_ids,
            ]);

            return $case;
        });
    }

    private function verifyReplacementSources(BadPartCase $case, ?ExecutionMaterialVoucherLine $line, SerialUnit $unit, Collection $bindings): void
    {
        Execution::require($bindings->pluck('id')->unique()->count() === $bindings->count(), '复装绑定记录不能重复。');
        $stepId = $unit->batch->steps()->where('step_number', $case->step_no)->value('id');
        $removedSerial = $case->removedComponent?->component_serial_unit_id;
        $release = Execution::card($unit)->release_id;
        $lots = MaterialLot::where('tenant_id', $case->tenant_id)->whereKey($bindings->pluck('material_lot_id')->filter()->unique())
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $primaryLots = $bindings->whereNull('substitute_approval_id')->pluck('material_lot_id')->unique()->all();
        $balances = $this->lotBalances($unit->workOrder, $primaryLots);
        Execution::require($balances->count() === count($primaryLots) && $balances->every(fn ($lot) => $lot['available_quantity'] >= 0),
            '复装数量超过该工单扣除在装件和已登记坏件后的批次实收数量。');
        $transfers = $this->handoff->signedBindingTransfers($case->work_order_id)
            ->whereIn('t.material_lot_id', $lots->keys())->where('d.tenant_id', $case->tenant_id)
            ->when($line, fn ($q) => $q->where('t.voucher_line_id', $line->id))
            ->get(['t.*']);
        $installed = BigRational::zero();
        $bySource = [];
        foreach ($bindings as $binding) {
            Execution::require($binding->id > $case->replacement_binding_after_id && $stepId && $binding->batch_step_id === $stepId
                && $binding->bound_at->gte($case->reported_at) && (! $removedSerial || $removedSerial !== $binding->component_serial_unit_id),
                '请选择坏件登记后在受影响工序新安装的替换件。');
            $lot = $lots->get($binding->material_lot_id);
            Execution::require($lot && $binding->material_id === $lot->material_id && $binding->actual_revision === $this->handoff->revision($lot)
                && $this->usableLot($lot), '复装物料须来自有效且已放行的签收批次。');
            $approval = $binding->substitute_approval_id ? $this->substitutes->match($unit->workOrder, $release,
                $binding->substitute_approval_id, $lot->material_id, $binding->actual_revision, $case->step_no) : null;
            Execution::require(($approval->primary_material_id ?? $lot->material_id) === $case->material_id
                && ($approval ? $approval->primary_revision : $binding->actual_revision) === $case->material_revision,
                '复装件的物料和版本必须与坏件或已批准的替代关系一致。');
            $source = $binding->material_lot_id.':'.$binding->substitute_approval_id;
            $matching = $transfers->whereStrict('material_lot_id', $binding->material_lot_id)->whereStrict('substitute_approval_id', $binding->substitute_approval_id)
                ->filter(fn ($row) => (! $approval || $row->release_id === $release) && Carbon::parse($row->signed_at)->lte($binding->bound_at));
            $quantity = MaterialHandoffService::decimilliunits($binding->quantity);
            $bySource[$source] = ($bySource[$source] ?? 0) + $quantity;
            $received = $matching->sum(fn ($row) => $this->handoff->transferDecimilliunits($row)['net_received']);
            Execution::require($quantity > 0 && $received >= $bySource[$source], '每个复装批次及替代批准的净签收数量须覆盖本次复装数量。');
            $installed = $installed->plus($this->substitutes->projectDecimilliunits($approval, $quantity))->simplified();
            Execution::require(! BadPartCase::withTrashed()->where('tenant_id', $case->tenant_id)
                ->where(fn ($query) => $query->where('replacement_binding_id', $binding->id)->orWhereJsonContains('replacement_binding_ids', $binding->id))
                ->exists(), '该复装绑定记录已关联其他坏件单。');
        }
        Execution::require($installed->isEqualTo(BigDecimal::of($line?->qty_requested ?? $case->quantity)->withPointMovedRight(4)),
            '复装件合计数量须与需替换数量一致。');
    }

    private function usableLot(MaterialLot $lot): bool
    {
        return in_array($lot->status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)
            && ! $lot->isExpired() && ! MaterialLotStopService::isStopped($lot->id);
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
            [$case, , $unit] = $this->lockCase($case, $actor);
            Execution::require($unit !== null, '开箱坏件没有关联整机，无需单台复检。');
            if ($case->status === BadPartCase::CLOSED) {
                Execution::require($case->retest_id === $testId && $case->reinspection_id === $inspectionId
                    && $case->structured_reinspection_hold_id === $structuredHoldId && $case->verified_pass_id === $verifiedPassId,
                    '该坏件单已使用其他质量凭据关闭。');

                return $case;
            }
            $bindingIds = $case->installedReplacementIds();
            Execution::require($case->status === BadPartCase::REINSTALLED && $case->reinstalled_at && $bindingIds !== []
                && $unit->components()->where('tenant_id', $actor->tenant_id)->installed()->whereKey($bindingIds)->count() === count($bindingIds),
                '请确保所有替换件仍在装后再关闭坏件单。');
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

    /** @return array{BadPartCase, WorkOrder, ?SerialUnit} */
    private function lockCase(BadPartCase $case, User $actor, bool $lockPart = false): array
    {
        $order = Execution::order($case->work_order_id, $actor, shiftSupport: true);
        $unit = $case->serial_unit_id === null ? null : SerialUnit::where('tenant_id', $actor->tenant_id)
            ->where('work_order_id', $order->id)->lockForUpdate()->findOrFail($case->serial_unit_id)->setRelation('workOrder', $order);
        $part = null;
        if ($lockPart && $unit && $case->removed_component_id) {
            $partId = $unit->components()->where('tenant_id', $actor->tenant_id)->whereKey($case->removed_component_id)->value('component_serial_unit_id');
            $part = $partId ? SerialUnit::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($partId) : null;
        }
        $case = BadPartCase::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)
            ->where('serial_unit_id', $unit?->id)->lockForUpdate()->findOrFail($case->id);
        if ($case->removed_component_id) {
            $binding = $case->removedComponent()->where('tenant_id', $actor->tenant_id)->where('serial_unit_id', $unit?->id)->firstOrFail();
            if ($lockPart) {
                abort_unless($binding->component_serial_unit_id === $part?->id, 409, '拆件记录已变更，请刷新后重试。');
                $binding->setRelation('componentUnit', $part);
            }
            $case->setRelation('removedComponent', $binding);
        }

        return [$case, $order, $unit];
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
