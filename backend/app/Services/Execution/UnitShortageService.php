<?php

namespace App\Services\Execution;

use App\Models\ExecutionUnitShortage;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Traceability\SerialTraceService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class UnitShortageService
{
    public static function canAuthorize(User $actor): bool
    {
        return ! $actor->isWorkstationAccount() && ! $actor->force_password_change
            && ($actor->hasRole('Admin') || Execution::can($actor, Execution::SUPERVISE) || Execution::can($actor, Execution::QUALITY));
    }

    public function authorize(SerialUnit $unit, int $stepNo, int $materialId, ?string $revision, float $qty, string $kind, string $reason, User $authorizer): ExecutionUnitShortage
    {
        abort_unless(self::canAuthorize($authorizer), 403);

        return DB::transaction(function () use ($unit, $stepNo, $materialId, $revision, $qty, $kind, $reason, $authorizer) {
            $unit = $this->lockUnit((int) $unit->work_order_id, $unit->id, $authorizer);
            $order = $unit->workOrder;
            Execution::require(! in_array($order->status, WorkOrder::TERMINAL_STATUSES, true), '工单已结束，不能授权欠料放行。');
            $this->assertUnpacked($unit);
            Execution::require(in_array($kind, [ExecutionUnitShortage::KIND_MISSING_MATERIAL, ExecutionUnitShortage::KIND_DEFERRED_SN], true),
                '请选择欠料或待补录 SN。');
            Execution::require(trim($reason) !== '', '请填写欠料放行原因。');
            $card = Execution::card($unit);
            $plan = Execution::plan($card->release_id);
            Execution::unitStep($plan, $stepNo);
            $materials = app(StepMaterials::class);
            $item = collect($materials->progress($plan, $stepNo, $unit->id, $materials->forOrder($order)))
                ->first(fn (array $row) => (int) $row['id'] === $materialId && $row['revision'] === $revision);
            Execution::require($item !== null, '该物料或版本不属于本台锁定工序的扫码安装物料。');
            // An authorization on an invalidated pass cannot release this pass,
            // but it must still count towards the cap until explicitly cancelled.
            $existing = $this->openForUnit($unit)->filter(fn ($row) => (int) $row->step_no === $stepNo
                && (int) $row->material_id === $materialId && $row->material_revision === $revision);
            $remaining = round($item['required'] - $item['installed'] - $existing->sum(self::remaining(...)), 4);
            $this->requireQuantity($qty, $remaining);
            if ($kind === ExecutionUnitShortage::KIND_DEFERRED_SN) {
                Execution::require($item['tracking_type'] === 'serial' && $qty >= 1 && floor($qty) === $qty && $qty <= $remaining,
                    '待补录 SN 仅适用于序列号追溯物料，数量须为剩余范围内的正整数。');
            }
            $shortage = ExecutionUnitShortage::create([
                'tenant_id' => $order->tenant_id, 'work_order_id' => $order->id, 'serial_unit_id' => $unit->id,
                'card_id' => $card->id, 'step_no' => $stepNo, 'cycle' => Execution::stepCycle($card, $stepNo),
                'material_id' => $materialId, 'material_code' => $item['code'], 'material_revision' => $revision,
                'kind' => $kind, 'qty_short' => $qty, 'reason' => trim($reason), 'status' => ExecutionUnitShortage::STATUS_OPEN,
                'authorized_by' => $authorizer->id, 'authorized_at' => now(),
            ]);
            Execution::event($unit, $authorizer, 'unit_shortage_authorized', [
                ...$this->eventData($shortage), 'reason' => $shortage->reason,
            ]);

            return $shortage;
        }, 3);
    }

    public function resolve(ExecutionUnitShortage $shortage, string $scannedIdentifier, float $quantity, ?int $stationId, User $actor, ?int $substituteApprovalId = null): ExecutionUnitShortage
    {
        abort_unless(Execution::can($actor, Execution::OPERATE) || self::canAuthorize($actor), 403);

        return DB::transaction(function () use ($shortage, $scannedIdentifier, $quantity, $stationId, $actor, $substituteApprovalId) {
            [$unit, $shortage, $card] = $this->lockOpen($shortage, $actor);
            $this->assertUnpacked($unit);
            $resolvedUnits = MaterialHandoffService::decimilliunits($shortage->qty_resolved);
            $remainingUnits = MaterialHandoffService::decimilliunits($shortage->qty_short) - $resolvedUnits;
            $this->requireQuantity($quantity, $substituteApprovalId === null ? $remainingUnits / 10000.0 : null);
            Execution::require(trim($scannedIdentifier) !== '', '请扫描补料批次或零件 SN。');
            $step = Execution::unitStep(Execution::plan($card->release_id), (int) $shortage->step_no);
            Execution::require((int) $shortage->cycle === Execution::stepCycle($card, $step['number']), '工序轮次已变更，请撤销原欠料放行并重新核对。');
            $stationId ??= app(StationAssignments::class)->actual($card, $step);

            // bindComponent posts the lineside ledger and trace in this transaction. A normal
            // scan replay must never become credit against a second shortage.
            $binding = app(SerialTraceService::class)->bindComponent($unit, $scannedIdentifier, $actor, [
                'step_number' => $shortage->step_no, 'workstation_id' => $stationId, 'quantity' => $quantity,
                'substitute_approval_id' => $substituteApprovalId, 'reject_duplicate' => true, 'shortage' => $shortage,
            ], shiftSupport: true);
            Execution::require($binding->wasRecentlyCreated, '该条码已绑定，不能重复补料。');
            if ($shortage->kind === ExecutionUnitShortage::KIND_DEFERRED_SN) {
                Execution::require($binding->component_serial_unit_id !== null && $quantity === 1.0, '请逐件扫描已登记的零件 SN 补录。');
            }
            $credit = $quantity;
            if ($substituteApprovalId !== null) {
                // The binding is in physical units. The shortage is in primary BOM units.
                $approval = DB::table('execution_substitute_approvals')->where('tenant_id', $actor->tenant_id)->find($substituteApprovalId);
                $credit = app(SubstituteApprovals::class)->equivalent($approval, $quantity);
            }
            $creditUnits = MaterialHandoffService::decimilliunits($credit);
            Execution::require($creditUnits > 0 && $creditUnits <= $remainingUnits, '折算后的补料数量须大于零且不能超过剩余欠料数量。');
            $remainingUnits -= $creditUnits;
            $shortage->qty_resolved = ($resolvedUnits + $creditUnits) / 10000.0;
            $shortage->resolution_binding_ids = [...($shortage->resolution_binding_ids ?? []), $binding->id];
            if ($remainingUnits === 0) {
                $shortage->status = ExecutionUnitShortage::STATUS_RESOLVED;
                $shortage->resolved_by = $actor->id;
                $shortage->resolved_at = now();
            }
            $shortage->save();
            if ($shortage->status === ExecutionUnitShortage::STATUS_RESOLVED && $card->completed_at) {
                app(UnitProductionService::class)->refreshProgress($unit->workOrder, $unit->batch);
            }
            Execution::event($unit, $actor, 'unit_shortage_resolved', [
                ...$this->eventData($shortage), 'binding_id' => $binding->id, 'quantity' => $quantity, 'primary_qty' => $credit,
            ], $stationId);

            return $shortage;
        }, 3);
    }

    public function cancel(ExecutionUnitShortage $shortage, string $reason, User $actor): ExecutionUnitShortage
    {
        abort_unless(self::canAuthorize($actor), 403);
        Execution::require(trim($reason) !== '', '请填写撤销欠料放行的原因。');

        return DB::transaction(function () use ($shortage, $reason, $actor) {
            [$unit, $shortage, $card] = $this->lockOpen($shortage, $actor);
            $this->assertUnpacked($unit);
            Execution::require(! DB::table('execution_passes')->where('card_id', $card->id)
                ->where('step_no', $shortage->step_no)->where('cycle', $shortage->cycle)
                ->whereNotNull('finished_at')->whereNull('invalidated_at')->exists(),
                '该轮工序已完工，不能撤销欠料放行，请扫码补齐欠料。');
            $shortage->update([
                'status' => ExecutionUnitShortage::STATUS_CANCELLED, 'cancel_reason' => trim($reason),
                'cancelled_by' => $actor->id, 'cancelled_at' => now(),
            ]);
            Execution::event($unit, $actor, 'unit_shortage_cancelled', [
                ...$this->eventData($shortage), 'reason' => $shortage->cancel_reason,
            ]);

            return $shortage;
        }, 3);
    }

    private function lockUnit(int $orderId, int $unitId, User $actor): SerialUnit
    {
        $order = Execution::order($orderId, $actor, lock: true, shiftSupport: true);
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)
            ->lockForUpdate()->findOrFail($unitId);
        Execution::require((bool) $order->execution_release_id, '请先下达逐台工单。');

        return $unit->setRelation('workOrder', $order);
    }

    private function lockOpen(ExecutionUnitShortage $shortage, User $actor): array
    {
        $unit = $this->lockUnit($shortage->work_order_id, $shortage->serial_unit_id, $actor);
        $card = Execution::card($unit);
        $locked = ExecutionUnitShortage::where('tenant_id', $actor->tenant_id)->where('work_order_id', $unit->work_order_id)
            ->where('serial_unit_id', $unit->id)->where('card_id', $card->id)
            ->lockForUpdate()->findOrFail($shortage->id);
        Execution::require($locked->status === ExecutionUnitShortage::STATUS_OPEN, '该欠料记录已补齐或已撤销，请刷新后核对。');

        return [$unit, $locked, $card];
    }

    private function assertUnpacked(SerialUnit $unit): void
    {
        Execution::require(! $unit->packed_at && ! in_array($unit->status, [SerialUnit::STATUS_COMPLETED, ...SerialUnit::TERMINAL_STATUSES], true),
            '已完工、已包装、已发运或已报废的设备不能办理欠料放行、撤销或补料。');
    }

    private function requireQuantity(float $quantity, ?float $remaining): void
    {
        Execution::require(is_finite($quantity) && $quantity > 0 && round($quantity, 4) === $quantity, '数量须大于零且最多保留四位小数。');
        if ($remaining !== null) {
            Execution::require($quantity <= $remaining, '数量不能超过剩余数量（'.max(0, $remaining).'）。');
        }
    }

    private function eventData(ExecutionUnitShortage $shortage): array
    {
        return [
            'shortage_id' => $shortage->id, 'step' => $shortage->step_no, 'cycle' => $shortage->cycle,
            'kind' => $shortage->kind, 'material_id' => $shortage->material_id, 'material_code' => $shortage->material_code,
            'material_revision' => $shortage->material_revision, 'qty_short' => (float) $shortage->qty_short,
            'qty_resolved' => (float) $shortage->qty_resolved, 'status' => $shortage->status,
        ];
    }

    public static function remaining(ExecutionUnitShortage $shortage): float
    {
        return (MaterialHandoffService::decimilliunits($shortage->qty_short)
            - MaterialHandoffService::decimilliunits($shortage->qty_resolved)) / 10000.0;
    }

    public static function present(ExecutionUnitShortage $shortage): array
    {
        return [
            ...$shortage->only(['id', 'work_order_id', 'serial_unit_id', 'card_id', 'step_no', 'cycle',
                'material_id', 'material_code', 'material_revision', 'kind', 'reason', 'status',
                'authorized_by', 'authorized_at', 'resolved_by', 'resolved_at', 'cancelled_by', 'cancelled_at', 'cancel_reason']),
            'qty_short' => (float) $shortage->qty_short, 'qty_resolved' => (float) $shortage->qty_resolved,
            'remaining_qty' => max(0, self::remaining($shortage)), 'resolution_binding_ids' => $shortage->resolution_binding_ids ?? [],
        ];
    }

    public function openForUnit(SerialUnit $unit): Collection
    {
        return ExecutionUnitShortage::where('tenant_id', $unit->tenant_id)->where('serial_unit_id', $unit->id)
            ->where('status', ExecutionUnitShortage::STATUS_OPEN)->orderBy('id')->get();
    }

    /** @return array<int, int> */
    public function openCountsForUnits(array $unitIds): array
    {
        if ($unitIds === []) {
            return [];
        }

        return ExecutionUnitShortage::whereIn('serial_unit_id', $unitIds)->where('status', ExecutionUnitShortage::STATUS_OPEN)
            ->groupBy('serial_unit_id')->selectRaw('serial_unit_id, count(*) as total')->pluck('total', 'serial_unit_id')
            ->map(fn ($total) => (int) $total)->all();
    }

    /** Only the authorizing cycle may claim credit. Final gates check every open cycle. */
    public function openQtyMapForCards(array $cardIds): array
    {
        if ($cardIds === []) {
            return [];
        }
        $rows = ExecutionUnitShortage::whereIn('card_id', $cardIds)->where('status', ExecutionUnitShortage::STATUS_OPEN)
            ->join('execution_cards as c', 'c.id', '=', 'execution_unit_shortages.card_id')
            ->orderBy('execution_unit_shortages.id')->get(['execution_unit_shortages.id', 'card_id', 'execution_unit_shortages.cycle',
                'step_no', 'material_id', 'material_revision', 'kind', 'qty_short', 'qty_resolved', 'reason',
                'c.cycle as card_cycle', 'c.operation_cycles']);
        $map = [];
        foreach ($rows as $row) {
            $cycle = Execution::stepCycle((object) ['cycle' => $row->card_cycle, 'operation_cycles' => $row->operation_cycles], $row->step_no);
            $key = Execution::json([$cycle, $row->step_no, $row->material_id, $row->material_revision]);
            $remaining = self::remaining($row);
            $previous = (int) $row->cycle !== $cycle;
            $credit = $previous ? 0 : $remaining;
            $map[$row->card_id][$key]['authorized_short_qty'] = round(($map[$row->card_id][$key]['authorized_short_qty'] ?? 0) + $credit, 4);
            $map[$row->card_id][$key]['open_shortages'][] = [
                'cycle' => $row->cycle, 'previous_cycle' => $previous,
                'id' => $row->id, 'kind' => $row->kind, 'remaining_qty' => $remaining, 'reason' => $row->reason,
            ];
        }

        return $map;
    }

    public static function assertNoOpenShortages(SerialUnit $unit): void
    {
        $open = app(self::class)->openForUnit($unit);
        if ($open->isNotEmpty()) {
            $details = $open->map(fn (ExecutionUnitShortage $row) => $row->material_code.'（'
                .($row->kind === ExecutionUnitShortage::KIND_DEFERRED_SN ? '待补录SN' : '欠料').'，剩余 '.self::remaining($row).'）');
            Execution::require(false, '本台尚有未关闭的欠料记录，请先补齐：'.$details->implode('、').'。');
        }
    }
}
