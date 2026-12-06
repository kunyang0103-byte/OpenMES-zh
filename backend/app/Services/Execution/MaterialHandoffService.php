<?php

namespace App\Services\Execution;

use App\Models\ExecutionBadPartCase;
use App\Models\ExecutionMaterialVoucherLine;
use App\Models\MaterialLot;
use App\Models\PurchaseReceipt;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Warehouse\StockDocumentService;
use App\Services\Warehouse\WarehouseStockService;
use App\Support\InspectionPermissions;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MaterialHandoffService
{
    private const SIGNED_QUANTITY = 'coalesce(t.received_qty, t.quantity) + t.supplemented_qty - t.returned_qty';

    public function __construct(private StockDocumentService $stock, private SubstituteApprovals $substitutes) {}

    public function extra(WorkOrder $order, int $material, float $qty, string $reason, User $actor, ?string $revision = null): void
    {
        Execution::authorize($actor, Execution::OPERATE);
        $plans = DB::table('execution_releases')->where('work_order_id', $order->id)->pluck('plan');
        $versions = $plans->flatMap(fn ($p) => Execution::directBom(json_decode($p, true, 512, JSON_THROW_ON_ERROR)))
            ->where('id', $material)->pluck('revision')->unique()->values();
        if ($revision === null && $versions->count() === 1) {
            $revision = $versions->first();
        }
        Execution::require($versions->containsStrict($revision), '请填写该工单 BOM 中对应的超领物料版本。');
        DB::table('execution_extra_requests')->insert(['work_order_id' => $order->id, 'material_id' => $material, 'material_revision' => $revision,
            'quantity' => $qty, 'reason' => $reason, 'requested_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function approve(WorkOrder $order, int $id, string $side, User $actor): void
    {
        $engineering = $side === 'engineering';
        Execution::authorize($actor, $engineering ? Execution::ENGINEER : Execution::QUALITY);
        $r = DB::table('execution_extra_requests')->where('work_order_id', $order->id)->where('id', $id)->lockForUpdate()->firstOrFail();
        $column = $engineering ? 'engineering_by' : 'quality_by';
        $other = $engineering ? 'quality_by' : 'engineering_by';
        Execution::require($r->requested_by !== $actor->id && $actor->id !== $r->$other, '申请、工艺批准和质量批准须分别由不同人员操作。');
        if (! $r->$column) {
            DB::table('execution_extra_requests')->where('id', $id)->update([$column => $actor->id, 'updated_at' => now()]);
        }
    }

    public function item(array $plan, int $materialId, ?int $step = null): array
    {
        $item = collect(Execution::directBom($plan))->first(fn ($row) => $row['id'] === $materialId && ($step === null || $row['step'] === $step));
        Execution::require((bool) $item, '扫描的物料不在本工单锁定的 ERP BOM 中。');

        return $item;
    }

    public function revision(MaterialLot $lot): ?string
    {
        $receipt = $lot->inspection_id ? PurchaseReceipt::where('inspection_id', $lot->inspection_id)->first() : null;

        return $receipt?->material_revision ?? ($lot->extra_data['revision'] ?? null);
    }

    private function lot(WorkOrder $order, string $code): MaterialLot
    {
        $lot = MaterialLot::where('tenant_id', $order->tenant_id)->where('lot_number', $code)->lockForUpdate()->first();
        Execution::require((bool) $lot, '未找到扫描的物料批次。');

        return $lot;
    }

    public function dispatch(WorkOrder $order, string $code, float $qty, string $ref, User $actor, ?int $approvalId = null, ?int $approvalReleaseId = null, ?ExecutionMaterialVoucherLine $voucherLine = null): object
    {
        Execution::authorize($actor, InspectionPermissions::RECEIVE);
        $lot = $this->lot($order, $code);
        $old = DB::table('execution_transfers')->where('work_order_id', $order->id)->where('reference', $ref)->first();
        if ($old) {
            Execution::require($old->material_lot_id === $lot->id && (float) $old->quantity === $qty
                && $old->substitute_approval_id === $approvalId && ($approvalReleaseId === null || $old->release_id === $approvalReleaseId)
                && ($voucherLine === null || $old->voucher_line_id === $voucherLine->id),
                '同一发料凭据的批号、数量或替代批准不一致。');

            return $old;
        }
        Execution::require(in_array($order->status, ['ACCEPTED', 'IN_PROGRESS'], true), '工单当前不能发料。');
        $releaseId = $approvalReleaseId ?? (int) $order->execution_release_id;
        $caseId = $voucherLine?->voucher?->bad_part_case_id;
        if ($releaseId !== (int) $order->execution_release_id) {
            Execution::require(($approvalId !== null || $caseId !== null) && DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
                ->where('c.work_order_id', $order->id)->where('c.release_id', $releaseId)->whereNull('c.completed_at')
                ->whereNotIn('u.status', SerialUnit::TERMINAL_STATUSES)->exists(), '历史锁版当前无在制台可使用替代料。');
        }
        $plan = Execution::plan($releaseId);
        $revision = $this->revision($lot);
        Execution::require($lot->status === MaterialLot::STATUS_RELEASED && $lot->warehouse_id, '批次未放行、未上架或实物版本与 BOM 不符。');
        $approval = $approvalId === null ? null : $this->substitutes->match(
            $order, $releaseId, $approvalId, $lot->material_id, $revision
        );
        $replacementCase = $caseId === null ? null : $this->replacementCredit($order, $releaseId, $voucherLine, $lot, $revision, $qty, $approval);
        $this->verifyIssueCapacity($order, $releaseId, $plan, $lot->material_id, $revision, $qty, $approval, $replacementCase !== null);
        $available = app(WarehouseStockService::class)->available(['warehouse_id' => $lot->warehouse_id, 'material_id' => $lot->material_id, 'material_lot_id' => $lot->id]);
        Execution::require(min((float) $lot->quantity_available, $available) >= $qty, '所扫库位或批次库存不足。');
        $doc = $this->document($order, $lot, $qty, StockDocument::TYPE_MATERIAL_ISSUE, $actor, $ref);
        $id = DB::table('execution_transfers')->insertGetId(['work_order_id' => $order->id, 'release_id' => $releaseId, 'material_lot_id' => $lot->id,
            'stock_document_id' => $doc->id, 'quantity' => $qty, 'reference' => $ref, 'issued_by' => $actor->id, 'created_at' => now(),
            'substitute_approval_id' => $approvalId, 'actual_revision' => $revision, 'voucher_line_id' => $voucherLine?->id,
            'replacement_case_id' => $replacementCase]);
        $this->stock->post($doc, $actor);

        return DB::table('execution_transfers')->where('id', $id)->firstOrFail();
    }

    public function sign(WorkOrder $order, int $id, string $code, float $qty, User $actor): void
    {
        Execution::authorize($actor, Execution::OPERATE);
        $row = DB::table('execution_transfers')->where('work_order_id', $order->id)->where('id', $id)->lockForUpdate()->firstOrFail();
        $lot = $this->lot($order, $code);
        Execution::require($row->issued_by !== $actor->id && $row->material_lot_id === $lot->id, '请由产线人员另行扫码并核对实收批次。');
        if ($row->signed_at) {
            Execution::require((float) ($row->received_qty ?? $row->quantity) === $qty, '原签收实收数量已锁定，请通过差异处理登记补签。');

            return;
        }
        Execution::require($qty >= 0 && $qty <= (float) $row->quantity, '实收数量须介于零和仓库发料数量之间。');
        Execution::require($this->postedTransfers($order->id)->where('t.id', $id)->exists()
            && in_array($lot->status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)
            && ! \App\Services\Quality\MaterialLotStopService::isStopped($lot->id), '该批物料当前不可签收。');
        $this->verifyReceiptRevision($lot, $row);
        DB::table('execution_transfers')->where('id', $id)->update(['received_qty' => $qty, 'signed_by' => $actor->id, 'signed_at' => now()]);
        app(MaterialVoucherService::class)->syncTransfer($order, $row, $actor);
    }

    public function adjustDiscrepancy(WorkOrder $order, int $id, string $code, float $qty, string $ref, string $reason, User $actor, bool $writeOff): void
    {
        Execution::authorize($actor, $writeOff ? InspectionPermissions::RECEIVE : Execution::OPERATE);
        $row = DB::table('execution_transfers')->where('work_order_id', $order->id)->where('id', $id)->lockForUpdate()->firstOrFail();
        $lot = $this->lot($order, $code);
        Execution::require($row->material_lot_id === $lot->id && ($writeOff || $row->issued_by !== $actor->id), '请核对原发料批次并由对应岗位登记。');
        $kind = $writeOff ? 'write_off' : 'supplement';
        $prior = DB::table('execution_transfer_adjustments')->where('transfer_id', $id)->where('reference', $ref)->first();
        if ($prior) {
            Execution::require($prior->kind === $kind && (float) $prior->quantity === $qty && $prior->reason === $reason,
                '该差异凭据已登记，操作、数量及原因须与原记录一致。');

            return;
        }
        $pending = $this->transferQuantities($row)['pending_qty'];
        Execution::require($qty > 0 && $qty <= $pending && $this->postedTransfers($order->id)->where('t.id', $id)->exists(), '处理数量超过原发料待核差异。');
        if (! $writeOff) {
            Execution::require(in_array($lot->status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)
                && ! \App\Services\Quality\MaterialLotStopService::isStopped($lot->id), '该批物料当前不可补签。');
            $this->verifyReceiptRevision($lot, $row);
        }
        DB::table('execution_transfer_adjustments')->insert(['transfer_id' => $id, 'kind' => $kind, 'quantity' => $qty,
            'reference' => $ref, 'reason' => $reason, 'recorded_by' => $actor->id, 'created_at' => now()]);
        DB::table('execution_transfers')->where('id', $id)->increment($writeOff ? 'written_off_qty' : 'supplemented_qty', $qty);
        app(MaterialVoucherService::class)->syncTransfer($order, $row, $writeOff ? null : $actor);
    }

    public function transferQuantities(object $row): array
    {
        $received = $row->signed_at ? (float) ($row->received_qty ?? $row->quantity) : null;
        $total = round(($received ?? 0) + $row->supplemented_qty, 3);

        return ['initial_received_qty' => $received, 'total_received_qty' => $total,
            'pending_qty' => $received === null ? 0.0 : round($row->quantity - $total - $row->written_off_qty, 3),
            'net_qty' => round($total - $row->returned_qty, 3)];
    }

    private function postedTransfers(int $orderId): Builder
    {
        return DB::table('execution_transfers as t')->join('stock_documents as d', 'd.id', '=', 't.stock_document_id')
            ->where('t.work_order_id', $orderId)->where('d.status', StockDocument::STATUS_POSTED);
    }

    public function signedLots(int $orderId): Collection
    {
        return $this->postedTransfers($orderId)->whereNotNull('t.signed_at')->whereNull('t.substitute_approval_id')->groupBy('t.material_lot_id')
            ->selectRaw('t.material_lot_id, sum('.self::SIGNED_QUANTITY.') as qty')->pluck('qty', 'material_lot_id');
    }

    public function signedSubstitutes(int $orderId): Collection
    {
        return $this->postedTransfers($orderId)->whereNotNull('t.signed_at')->whereNotNull('t.substitute_approval_id')
            ->groupBy('t.release_id', 't.material_lot_id', 't.substitute_approval_id')
            ->selectRaw('t.release_id, t.material_lot_id, t.substitute_approval_id, sum('.self::SIGNED_QUANTITY.') as qty')->get();
    }

    private function verifyReceiptRevision(MaterialLot $lot, object $row): void
    {
        Execution::require($row->substitute_approval_id === null || $row->actual_revision === $this->revision($lot), '实收物料版本与替代发料记录不符。');
    }

    private function replacementCredit(WorkOrder $order, int $releaseId, ExecutionMaterialVoucherLine $line, MaterialLot $lot, ?string $revision, float $quantity, ?object $approval): ?int
    {
        $case = ExecutionBadPartCase::where('tenant_id', $order->tenant_id)->where('work_order_id', $order->id)
            ->where('emergency_voucher_id', $line->voucher_id)->where('status', ExecutionBadPartCase::REISSUE_REQUESTED)
            ->lockForUpdate()->findOrFail($line->voucher->bad_part_case_id);
        $card = DB::table('execution_cards')->where([
            'id' => $case->card_id, 'work_order_id' => $order->id, 'release_id' => $releaseId, 'serial_unit_id' => $case->serial_unit_id,
        ])->whereNull('completed_at')->exists();
        $unit = $case->serialUnit()->where('tenant_id', $order->tenant_id)->whereNotIn('status', SerialUnit::TERMINAL_STATUSES)->exists();
        Execution::require($case->quarantine_scanned_at && $card && $unit, 'The bad part must be quarantined and its execution card open.');
        Execution::require((int) ($approval->primary_material_id ?? $lot->material_id) === $case->material_id
            && ($approval ? $approval->primary_revision : $revision) === $case->material_revision
            && $line->step_no === $case->step_no, 'The emergency issue must match the bad-part material, revision and operation.');
        if (! $case->removed_component_id) {
            return null;
        }

        $component = $case->removedComponent()->where('tenant_id', $order->tenant_id)->where('serial_unit_id', $case->serial_unit_id)
            ->whereNotNull('unbound_at')->firstOrFail();
        $removedApproval = $component->substitute_approval_id
            ? DB::table('execution_substitute_approvals')->find($component->substitute_approval_id)
            : null;
        $removedQty = $removedApproval ? $this->substitutes->equivalent($removedApproval, (float) $component->quantity) : (float) $component->quantity;
        $issued = DB::table('execution_transfers as t')->leftJoin('execution_substitute_approvals as a', 'a.id', '=', 't.substitute_approval_id')
            ->where('t.replacement_case_id', $case->id)->get(['t.quantity', 't.substitute_approval_id', 'a.primary_quantity', 'a.actual_quantity'])
            ->sum(fn ($row) => $row->substitute_approval_id ? $this->substitutes->project($row, (float) $row->quantity) : (float) $row->quantity);
        $quantity = $approval ? $this->substitutes->equivalent($approval, $quantity) : $quantity;
        Execution::require(round($issued + $quantity, 3) <= min((float) $case->quantity, $removedQty),
            'Replacement issues cannot exceed the quantity removed and quarantined for this case.');

        return $case->id;
    }

    private function verifyIssueCapacity(WorkOrder $order, int $releaseId, array $plan, int $actualId, ?string $actualRevision, float $quantity, ?object $approval, bool $replacement = false): void
    {
        $primary = (int) ($approval->primary_material_id ?? $actualId);
        $revision = $approval ? $approval->primary_revision : $actualRevision;
        $matches = fn (array $plan) => collect(Execution::directBom($plan))->where('id', $primary)
            ->filter(fn ($line) => $line['revision'] === $revision);
        $counts = DB::table('execution_cards')->where('work_order_id', $order->id)->groupBy('release_id')
            ->selectRaw('release_id, count(*) as qty')->pluck('qty', 'release_id');
        $currentReleaseId = (int) $order->execution_release_id;
        $counts[$currentReleaseId] = ($counts[$currentReleaseId] ?? 0) + app(WorkOrderPlanService::class)->launchCapacity($order);
        $capacity = $counts->map(fn ($count, $id) => $count * $matches($id === $releaseId ? $plan : Execution::plan($id))->sum('qty'))->sum();
        Execution::require($capacity > 0, '料号或版本未列入锁定 BOM。请注明差异并交工艺按原渠道取得替代批准。');
        // Trace-backed replacements have their own per-removal cap and never
        // consume capacity reserved for the original BOM quantities.
        $budgeted = $this->postedTransfers($order->id)->whereNull('t.replacement_case_id');
        $normal = (clone $budgeted)->join('material_lots as l', 't.material_lot_id', '=', 'l.id')
            ->where('t.work_order_id', $order->id)->where('l.material_id', $primary)->whereNull('t.substitute_approval_id')
            ->groupBy('l.id')->selectRaw('l.id, sum(t.quantity - t.returned_qty - t.written_off_qty) as net')->get();
        $issued = $normal->sum(fn ($row) => $this->revision(MaterialLot::withTrashed()->findOrFail($row->id)) === $revision ? $row->net : 0);
        $alternates = $budgeted->join('execution_substitute_approvals as a', 'a.id', '=', 't.substitute_approval_id')
            ->where('t.work_order_id', $order->id)->where('a.primary_material_id', $primary)->where('a.primary_revision', $revision)
            ->get(['a.step_no', 'a.primary_quantity', 'a.actual_quantity', 't.release_id', 't.quantity', 't.returned_qty', 't.written_off_qty']);
        $net = fn ($row) => $this->substitutes->project($row, (float) $row->quantity - (float) $row->returned_qty - (float) $row->written_off_qty);
        $extra = 0;
        $quantity = $replacement ? 0 : ($approval ? $this->substitutes->equivalent($approval, $quantity) : $quantity);
        if ($approval) {
            $stepLimit = $counts[$releaseId] * $matches($plan)->where('step', $approval->step_no)->sum('qty');
            $stepIssued = $alternates->where('release_id', $releaseId)->where('step_no', $approval->step_no)->sum($net);
            Execution::require(round($stepIssued + $quantity, 3) <= round($stepLimit, 3), '替代用量超过该锁版工序的主料应领量。');
        } else {
            $extra = DB::table('execution_extra_requests')->where('work_order_id', $order->id)->where('material_id', $primary)
                ->where('material_revision', $revision)->whereNotNull('quality_by')->whereNotNull('engineering_by')->sum('quantity');
        }
        Execution::require(round($issued + $alternates->sum($net) + $quantity, 3) <= round($capacity + $extra, 3),
            '原料和替代料合计超过该 BOM 应领量。请核对已发料或先退回未用料。');
    }

    public function netSigned(int $orderId, int $lotId, ?int $approvalId = null, ?int $releaseId = null): float
    {
        return (float) $this->postedTransfers($orderId)->where('t.material_lot_id', $lotId)
            ->where('t.substitute_approval_id', $approvalId)
            ->when($approvalId !== null, fn ($q) => $q->where('t.release_id', $releaseId))
            ->whereNotNull('t.signed_at')->sum(DB::raw(self::SIGNED_QUANTITY));
    }

    public function used(int $orderId, int $lotId, ?int $approvalId = null, ?int $releaseId = null): float
    {
        return (float) SerialUnitComponent::where('material_lot_id', $lotId)
            ->where('substitute_approval_id', $approvalId)
            ->whereIn('serial_unit_id', $approvalId === null
                ? SerialUnit::where('work_order_id', $orderId)->select('id')
                : DB::table('execution_cards')->where('work_order_id', $orderId)->where('release_id', $releaseId)->select('serial_unit_id'))
            ->sum('quantity');
    }

    public function returnMaterial(WorkOrder $order, int $id, string $code, float $qty, string $ref, string $reason, User $actor): void
    {
        Execution::authorize($actor, InspectionPermissions::RECEIVE);
        $row = DB::table('execution_transfers')->where('work_order_id', $order->id)->where('id', $id)->lockForUpdate()->firstOrFail();
        $lot = $this->lot($order, $code);
        Execution::require($lot->id === $row->material_lot_id, '退料批次与原发料不符。');
        $old = DB::table('execution_returns')->where('transfer_id', $id)->where('reference', $ref)->first();
        if ($old) {
            Execution::require((float) $old->quantity === $qty, '同一退料凭据的数量不一致。');

            return;
        }
        Execution::require($this->postedTransfers($order->id)->where('t.id', $id)->exists()
            && $this->returnable($order, $lot, $row) >= $qty, '退料数量超过已签收且未投用、未占用的数量。');
        $doc = $this->document($order, $lot, $qty, StockDocument::TYPE_MATERIAL_RECEIPT, $actor, $ref);
        DB::table('execution_returns')->insert(['transfer_id' => $id, 'stock_document_id' => $doc->id, 'quantity' => $qty, 'reference' => $ref,
            'reason' => $reason, 'returned_by' => $actor->id, 'created_at' => now()]);
        $this->stock->post($doc, $actor);
        DB::table('execution_transfers')->where('id', $id)->increment('returned_qty', $qty);
        app(MaterialVoucherService::class)->syncTransfer($order, $row);
    }

    public function returnable(WorkOrder $order, MaterialLot $lot, object $row, ?array $inventory = null): float
    {
        $lotBalance = round($this->netSigned($order->id, $lot->id, $row->substitute_approval_id, $row->release_id)
            - $this->used($order->id, $lot->id, $row->substitute_approval_id, $row->release_id), 3);
        $free = $lotBalance;
        if (in_array($lot->status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)) {
            $stepMaterials = app(StepMaterials::class);
            $free = $row->substitute_approval_id
                ? $stepMaterials->unreservedSubstitute($order, $row, $lotBalance, $inventory)
                : $stepMaterials->unreserved($order, $lot, $inventory);
        }

        return max(0.0, min($lotBalance, $free, $this->transferQuantities($row)['net_qty']));
    }

    private function document(WorkOrder $order, MaterialLot $lot, float $qty, string $type, User $actor, string $ref): StockDocument
    {
        $doc = $this->stock->createDraft(['type' => $type, 'tenant_id' => $order->tenant_id, 'warehouse_id' => $lot->warehouse_id, 'work_order_id' => $order->id, 'notes' => $ref,
            'lines' => [['material_id' => $lot->material_id, 'material_lot_id' => $lot->id, 'lot_number' => $lot->lot_number,
                'quantity' => $qty, 'unit_of_measure' => $lot->unit_of_measure]]], $actor);

        return $doc;
    }
}
