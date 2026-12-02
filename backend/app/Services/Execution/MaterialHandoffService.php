<?php

namespace App\Services\Execution;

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
use Illuminate\Support\Facades\DB;

class MaterialHandoffService
{
    public function __construct(private StockDocumentService $stock) {}

    public function extra(WorkOrder $order, int $material, float $qty, string $reason, User $actor, ?string $revision = null): void
    {
        Execution::authorize($actor, Execution::OPERATE);
        $plans = DB::table('execution_releases')->where('work_order_id', $order->id)->pluck('plan');
        $versions = $plans->flatMap(fn ($p) => json_decode($p, true)['bom'])->where('id', $material)->pluck('revision')->unique()->values();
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
        $item = collect($plan['bom'])->first(fn ($row) => $row['id'] === $materialId && ($step === null || $row['step'] === $step));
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

    public function dispatch(WorkOrder $order, string $code, float $qty, string $ref, User $actor): void
    {
        Execution::authorize($actor, InspectionPermissions::RECEIVE);
        $lot = $this->lot($order, $code);
        $old = DB::table('execution_transfers')->where('work_order_id', $order->id)->where('reference', $ref)->first();
        if ($old) {
            Execution::require($old->material_lot_id === $lot->id && (float) $old->quantity === $qty, '同一发料凭据的批号或数量不一致。');

            return;
        }
        Execution::require(in_array($order->status, ['ACCEPTED', 'IN_PROGRESS'], true), '工单当前不能发料。');
        $plan = Execution::plan($order->execution_release_id);
        $revision = $this->revision($lot);
        $perUnit = collect($plan['bom'])->where('id', $lot->material_id)->filter(fn ($m) => $m['revision'] === $revision)->sum('qty');
        Execution::require($lot->status === MaterialLot::STATUS_RELEASED && $lot->warehouse_id, '批次未放行、未上架或实物版本与 BOM 不符。');
        $approved = DB::table('execution_extra_requests')->where('work_order_id', $order->id)->where('material_id', $lot->material_id)
            ->where('material_revision', $revision)->whereNotNull('quality_by')->whereNotNull('engineering_by')->sum('quantity');
        $capacity = $perUnit * ($order->planned_qty - DB::table('execution_cards')->where('work_order_id', $order->id)->count());
        $started = DB::table('execution_cards')->where('work_order_id', $order->id)->selectRaw('release_id, count(*) as n')->groupBy('release_id')->get();
        foreach ($started as $group) {
            $entry = collect(Execution::plan($group->release_id)['bom'])->where('id', $lot->material_id)->filter(fn ($m) => $m['revision'] === $revision)->sum('qty');
            $capacity += $entry * $group->n;
        }
        Execution::require($capacity > 0, '物料或版本不在该工单已锁定的 BOM 中。');
        $issued = 0;
        $byLot = DB::table('execution_transfers as t')->join('material_lots as l', 't.material_lot_id', '=', 'l.id')
            ->where('t.work_order_id', $order->id)->where('l.material_id', $lot->material_id)->groupBy('l.id')
            ->selectRaw('l.id, sum(t.quantity - t.returned_qty) as net')->get();
        foreach ($byLot as $row) {
            if ($this->revision(MaterialLot::findOrFail($row->id)) === $revision) {
                $issued += (float) $row->net;
            }
        }
        Execution::require(round($issued + $qty, 3) <= round($capacity + $approved, 3), '超过 BOM 领用量，须先取得工艺和质量的超领批准。');
        $available = app(WarehouseStockService::class)->available(['warehouse_id' => $lot->warehouse_id, 'material_id' => $lot->material_id, 'material_lot_id' => $lot->id]);
        Execution::require(min((float) $lot->quantity_available, $available) >= $qty, '所扫库位或批次库存不足。');
        $doc = $this->document($order, $lot, $qty, StockDocument::TYPE_MATERIAL_ISSUE, $actor, $ref);
        DB::table('execution_transfers')->insert(['work_order_id' => $order->id, 'release_id' => $order->execution_release_id, 'material_lot_id' => $lot->id,
            'stock_document_id' => $doc->id, 'quantity' => $qty, 'reference' => $ref, 'issued_by' => $actor->id, 'created_at' => now()]);
        $this->stock->post($doc, $actor);
    }

    public function sign(WorkOrder $order, int $id, string $code, float $qty, User $actor): void
    {
        Execution::authorize($actor, Execution::OPERATE);
        $row = DB::table('execution_transfers')->where('work_order_id', $order->id)->where('id', $id)->lockForUpdate()->firstOrFail();
        $lot = $this->lot($order, $code);
        Execution::require($row->issued_by !== $actor->id && $row->material_lot_id === $lot->id && (float) $row->quantity === $qty, '请由产线人员另行扫码并核对实收数量。');
        Execution::require(in_array($lot->status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true), '该批物料当前不可签收。');
        if (! $row->signed_by) {
            DB::table('execution_transfers')->where('id', $id)->update(['signed_by' => $actor->id, 'signed_at' => now()]);
        }
    }

    public function netSigned(int $orderId, int $lotId): float
    {
        return (float) DB::table('execution_transfers')->where('work_order_id', $orderId)->where('material_lot_id', $lotId)
            ->whereNotNull('signed_at')->sum(DB::raw('quantity - returned_qty'));
    }

    public function used(int $orderId, int $lotId): float
    {
        return (float) SerialUnitComponent::where('material_lot_id', $lotId)
            ->whereIn('serial_unit_id', SerialUnit::where('work_order_id', $orderId)->select('id'))->sum('quantity');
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
        Execution::require($row->signed_at && round($qty + $row->returned_qty, 3) <= (float) $row->quantity
            && round($this->netSigned($order->id, $lot->id) - $this->used($order->id, $lot->id), 3) >= $qty, '退料数量超过已签收且未投用的数量。');
        $doc = $this->document($order, $lot, $qty, StockDocument::TYPE_MATERIAL_RECEIPT, $actor, $ref);
        DB::table('execution_returns')->insert(['transfer_id' => $id, 'stock_document_id' => $doc->id, 'quantity' => $qty, 'reference' => $ref,
            'reason' => $reason, 'returned_by' => $actor->id, 'created_at' => now()]);
        $this->stock->post($doc, $actor);
        DB::table('execution_transfers')->where('id', $id)->increment('returned_qty', $qty);
    }

    private function document(WorkOrder $order, MaterialLot $lot, float $qty, string $type, User $actor, string $ref): StockDocument
    {
        $doc = $this->stock->createDraft(['type' => $type, 'warehouse_id' => $lot->warehouse_id, 'work_order_id' => $order->id, 'notes' => $ref,
            'lines' => [['material_id' => $lot->material_id, 'material_lot_id' => $lot->id, 'lot_number' => $lot->lot_number,
                'quantity' => $qty, 'unit_of_measure' => $lot->unit_of_measure]]],$actor);

        return $doc;
    }
}
