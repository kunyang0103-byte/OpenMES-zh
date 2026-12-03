<?php

namespace App\Services\Execution;

use App\Models\Inspection;
use App\Models\MaterialLot;
use App\Models\PurchaseReceipt;
use App\Models\User;
use App\Support\InspectionPermissions;
use Illuminate\Support\Facades\DB;

class ReceivingResolutionService
{
    public function propose(PurchaseReceipt $receipt, float $qty, bool $deviation, string $reason, User $actor): void
    {
        Execution::authorize($actor, InspectionPermissions::DISPOSITION);
        $receipt = PurchaseReceipt::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($receipt->id);
        $inspection = Inspection::lockForUpdate()->findOrFail($receipt->inspection_id);
        Execution::require(! $receipt->put_away_at && in_array($inspection->status, [Inspection::STATUS_FAIL, Inspection::STATUS_CONDITIONAL], true)
            && ! $inspection->isRejected() && ! DB::table('receiving_resolutions')->where('purchase_receipt_id', $receipt->id)->exists(), '该批次不允许新建分拣或让步处置。');
        $held = round((float) $receipt->received_qty - $qty, 3);
        Execution::require($held === 0.0 || count($receipt->supplier_lots ?? []) <= 1,
            '多个供应商批号的送货行需按实际批号核清隔离数量，不能按合计数量释放。');
        Execution::require($qty > 0 && $held >= 0 && ($held > 0 || $deviation), '整批检验异常要全量接收，须走让步会签。');
        $lot = null;
        if ($held > 0) {
            $lot = MaterialLot::create(['tenant_id' => $actor->tenant_id, 'inspection_id' => $inspection->id, 'material_id' => $inspection->material_id,
                'lot_number' => $inspection->lot_number.'-H', 'status' => MaterialLot::STATUS_QUARANTINE, 'quantity_received' => $held, 'quantity_available' => 0,
                'supplier_lot_no' => $inspection->supplier_lot_ref, 'supplier_reference' => $receipt->delivery_no, 'unit_of_measure' => $inspection->material->unit_of_measure,
                'received_at' => $receipt->created_at, 'created_by_id' => $actor->id, 'extra_data' => ['parent_lot' => $inspection->lot_number, 'resolution' => 'sorted_hold']]);
        }
        DB::table('receiving_resolutions')->insert(['purchase_receipt_id' => $receipt->id, 'accepted_qty' => $qty, 'held_qty' => $held,
            'deviation' => $deviation, 'reason' => $reason, 'quality_by' => $actor->id, 'held_lot_id' => $lot?->id, 'created_at' => now(), 'updated_at' => now()]);
        $inspection->update(['disposition' => Inspection::DISPOSITION_QUARANTINE, 'disposition_notes' => $reason, 'disposition_by_id' => $actor->id, 'disposition_at' => now()]);
    }

    public function allowReturn(PurchaseReceipt $receipt, User $actor): void
    {
        Execution::authorize($actor, InspectionPermissions::DISPOSITION);
        $receipt = PurchaseReceipt::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($receipt->id);
        $r = DB::table('receiving_resolutions')->where('purchase_receipt_id', $receipt->id)->lockForUpdate()->firstOrFail();
        Execution::require($r->held_qty > 0, '该拆批没有隔离余量。');
        if (! $r->return_approved_at) {
            DB::table('receiving_resolutions')->where('id', $r->id)->update(['return_approved_at' => now(), 'return_approved_by' => $actor->id]);
        }
    }

    public function returnToSupplier(PurchaseReceipt $receipt, string $reference, float $qty, string $reason, User $actor): void
    {
        Execution::authorize($actor, InspectionPermissions::RECEIVE);
        Execution::require((bool) $receipt->inspection_id && (bool) $receipt->purchase_order_line_id, '该收货行没有可办理退货的质量处置。');
        \App\Models\PurchaseOrderLine::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($receipt->purchase_order_line_id);
        $receipt = PurchaseReceipt::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($receipt->id);
        $r = $receipt->resolution();
        $approved = $r ? ($r->return_approved_at ? (float) $r->held_qty : 0)
            : (in_array($receipt->inspection->disposition, [Inspection::DISPOSITION_RETURN_TO_SUPPLIER, Inspection::DISPOSITION_REJECT], true) ? (float) $receipt->received_qty : 0);
        $returns = DB::table('receiving_supplier_returns')->where('purchase_receipt_id', $receipt->id);
        if ($old = (clone $returns)->where('reference', $reference)->first()) {
            Execution::require((float) $old->quantity === $qty, '同一退货凭据的数量不一致。');

            return;
        }
        Execution::require(round((float) $returns->sum('quantity') + $qty, 3) <= $approved, '超出质量批准的可退数量。');
        DB::table('receiving_supplier_returns')->insert(['purchase_receipt_id' => $receipt->id, 'reference' => $reference, 'quantity' => $qty,
            'returned_by' => $actor->id, 'reason' => $reason, 'created_at' => now()]);
        if ($r?->held_lot_id && round((float) $returns->sum('quantity'), 3) === $approved) {
            MaterialLot::whereKey($r->held_lot_id)->update(['status' => MaterialLot::STATUS_REJECTED]);
        }
    }

    public function approve(PurchaseReceipt $receipt, string $side, User $actor): void
    {
        $engineer = $side === 'engineering';
        Execution::authorize($actor, $engineer ? Execution::ENGINEER : InspectionPermissions::CLOSE_RECEIVING);
        $receipt = PurchaseReceipt::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($receipt->id);
        $r = DB::table('receiving_resolutions')->where('purchase_receipt_id', $receipt->id)->lockForUpdate()->firstOrFail();
        $column = $engineer ? 'engineering_by' : 'purchasing_by';
        $other = $engineer ? 'purchasing_by' : 'engineering_by';
        Execution::require($r->deviation && ! $receipt->put_away_at && $r->quality_by !== $actor->id && $actor->id !== $r->$other, '让步接收须经质量、工艺和采购分别会签。');
        if (! $r->$column) {
            DB::table('receiving_resolutions')->where('id',$r->id)->update([$column => $actor->id, 'updated_at' => now()]);
        }
    }
}
