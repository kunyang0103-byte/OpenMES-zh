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
    public function propose(PurchaseReceipt $receipt, ?float $qty, bool $deviation, string $reason, User $actor, ?array $batches = null): void
    {
        Execution::authorize($actor, InspectionPermissions::DISPOSITION);

        DB::transaction(function () use ($receipt, $qty, $deviation, $reason, $actor, $batches) {
            $receipt = PurchaseReceipt::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($receipt->id);
            $inspection = Inspection::lockForUpdate()->findOrFail($receipt->inspection_id);
            Execution::require(! $receipt->put_away_at && in_array($inspection->status, [Inspection::STATUS_FAIL, Inspection::STATUS_CONDITIONAL], true)
                && ! $inspection->isRejected() && ! $receipt->resolution(), '该批次不允许新建分拣或让步处置。');

            $supplied = $receipt->supplier_lots ?? [];
            $multiple = count($supplied) > 1;
            Execution::require($multiple ? $batches !== null && $qty === null : $batches === null && $qty !== null,
                $multiple ? '请逐个供应商批号填写放行数量。' : '请填写该批次的放行数量。');
            $allocation = $multiple ? $this->allocateBatches($supplied, $batches) : [];
            $accepted = $multiple ? round(array_sum(array_column($allocation, 'accepted_qty')), 3) : $qty;
            $held = round((float) $receipt->received_qty - $accepted, 3);
            Execution::require($accepted > 0 && $held >= 0 && ($held > 0 || $deviation), '整批检验异常要全量接收，须走让步会签；需要全部隔离时请选择隔离处置。');

            foreach ($allocation as $index => &$batch) {
                $batch['held_lot_id'] = $batch['held_qty'] > 0
                    ? $this->heldLot($receipt, $inspection, (float) $batch['held_qty'], $batch['reference'], '-H-B'.($index + 1), $actor)->id
                    : null;
            }
            unset($batch);
            $heldLot = ! $multiple && $held > 0
                ? $this->heldLot($receipt, $inspection, $held, $inspection->supplier_lot_ref, '-H', $actor)
                : null;
            DB::table('receiving_resolutions')->insert([
                'purchase_receipt_id' => $receipt->id, 'accepted_qty' => $accepted, 'held_qty' => $held, 'deviation' => $deviation,
                'reason' => $reason, 'quality_by' => $actor->id, 'held_lot_id' => $heldLot?->id,
                'batch_allocations' => $multiple ? Execution::json($allocation) : null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $inspection->update(['disposition' => Inspection::DISPOSITION_QUARANTINE, 'disposition_notes' => $reason, 'disposition_by_id' => $actor->id, 'disposition_at' => now()]);
        }, 3);
    }

    private function allocateBatches(array $supplied, array $entries): array
    {
        Execution::require(count($supplied) === count($entries), '请逐个供应商批号填写放行数量，待核批注明为零。');
        $entered = collect($entries)->keyBy('reference');

        return array_map(function ($batch) use ($entered) {
            $entry = $entered->get($batch['reference']);
            Execution::require($entry && $entry['reference'] === $batch['reference']
                && (float) $entry['accepted_qty'] >= 0 && (float) $entry['accepted_qty'] <= (float) $batch['quantity'],
                '放行数量须对应纸单实际供应商批号，并在该批实到量以内。');
            $accepted = (float) $entry['accepted_qty'];

            return [
                'reference' => $batch['reference'], 'accepted_qty' => $accepted,
                'held_qty' => round((float) $batch['quantity'] - $accepted, 3),
            ];
        }, $supplied);
    }

    private function heldLot(PurchaseReceipt $receipt, Inspection $inspection, float $quantity, ?string $reference, string $suffix, User $actor): MaterialLot
    {
        return MaterialLot::create(['tenant_id' => $actor->tenant_id, 'inspection_id' => $inspection->id, 'material_id' => $inspection->material_id,
            'lot_number' => $inspection->lot_number.$suffix, 'status' => MaterialLot::STATUS_QUARANTINE, 'quantity_received' => $quantity, 'quantity_available' => 0,
            'supplier_lot_no' => $reference, 'supplier_reference' => $receipt->delivery_no, 'unit_of_measure' => $inspection->material->unit_of_measure,
            'received_at' => $receipt->created_at, 'created_by_id' => $actor->id, 'extra_data' => ['parent_lot' => $inspection->lot_number, 'resolution' => 'sorted_hold']]);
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

    public function returnToSupplier(PurchaseReceipt $receipt, string $reference, float $qty, string $reason, User $actor, ?string $supplierBatch = null): void
    {
        Execution::authorize($actor, InspectionPermissions::RECEIVE);
        Execution::require((bool) $receipt->inspection_id && (bool) $receipt->purchase_order_line_id, '该收货行没有可办理退货的质量处置。');
        \App\Models\PurchaseOrderLine::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($receipt->purchase_order_line_id);
        $receipt = PurchaseReceipt::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($receipt->id);
        $r = $receipt->resolution();
        $batches = $receipt->supplier_lots ?? [];
        $heldLotId = $r?->held_lot_id;
        if (count($batches) > 1) {
            $entries = $r?->batch_allocations ?? array_map(fn ($batch) => [
                'reference' => $batch['reference'], 'held_qty' => $r ? 0 : $batch['quantity'],
            ], $batches);
            $batch = collect($entries)->first(fn ($batch) => $batch['reference'] === $supplierBatch);
            Execution::require((bool) $batch, '请填写实际交接退货的供应商批号。');
            $heldLotId = $batch['held_lot_id'] ?? null;
        } else {
            Execution::require($supplierBatch === null, '此退货单无需指定供应商批号。');
        }
        $approved = $r ? ($r->return_approved_at ? (float) ($batch['held_qty'] ?? $r->held_qty) : 0)
            : (in_array($receipt->inspection->disposition, [Inspection::DISPOSITION_RETURN_TO_SUPPLIER, Inspection::DISPOSITION_REJECT], true)
                ? (float) ($batch['held_qty'] ?? $receipt->received_qty) : 0);
        $returns = DB::table('receiving_supplier_returns')->where('purchase_receipt_id', $receipt->id);
        if ($old = (clone $returns)->where('reference', $reference)->first()) {
            Execution::require((float) $old->quantity === $qty && $old->supplier_batch === $supplierBatch, '同一退货凭据的批号或数量不一致。');

            return;
        }

        // Existing unsplit returns have no batch identity; they consume the row
        // allowance before any specific batch can be returned.
        $total = (float) $returns->sum('quantity');
        $byBatch = (clone $returns)->where('supplier_batch', $supplierBatch);
        $aggregateLimit = $r ? (float) $r->held_qty : (float) $receipt->received_qty;
        Execution::require(round($total + $qty, 3) <= $aggregateLimit
            && round((float) $byBatch->sum('quantity') + $qty, 3) <= $approved, '超出质量批准的可退数量。');
        DB::table('receiving_supplier_returns')->insert(['purchase_receipt_id' => $receipt->id, 'reference' => $reference, 'quantity' => $qty,
            'supplier_batch' => $supplierBatch, 'returned_by' => $actor->id, 'reason' => $reason, 'created_at' => now()]);
        if ($heldLotId && round((float) $byBatch->sum('quantity'), 3) === $approved) {
            MaterialLot::whereKey($heldLotId)->update(['status' => MaterialLot::STATUS_REJECTED]);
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
