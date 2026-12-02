<?php

namespace App\Services\Warehouse;

use App\Models\Inspection;
use App\Models\MaterialLot;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReceipt;
use App\Models\ReceivingLocation;
use App\Models\StockDocument;
use App\Models\User;
use App\Services\Quality\InboundInspectionService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PurchaseReceivingService
{
    public function __construct(
        private InboundInspectionService $inspections,
        private StockDocumentService $stock,
    ) {}

    public function receive(array $data, User $actor): PurchaseReceipt
    {
        $matchesDelivery = [
            'tenant_id' => $actor->tenant_id,
            'supplier_code' => $data['supplier_code'],
            'delivery_no' => $data['delivery_no'],
            'delivery_line_no' => $data['delivery_line_no'],
        ];

        try {
            return DB::transaction(function () use ($data, $actor, $matchesDelivery) {
                $line = PurchaseOrderLine::where('tenant_id', $actor->tenant_id)
                    ->lockForUpdate()->findOrFail($data['purchase_line_id']);
                $line->load('material');

                if ($line->order_no !== $data['order_no'] || $line->supplier_code !== $data['supplier_code']
                    || $line->material?->code !== $data['material_code']
                    || $line->revision !== ($data['material_revision'] ?? null)) {
                    throw ValidationException::withMessages(['purchase_line_id' => __('Scanned order, supplier, material or revision does not match this purchase line.')]);
                }

                $existing = PurchaseReceipt::where($matchesDelivery)->first();
                if ($existing) {
                    return $this->existingReceipt($existing, $data);
                }

                if (! $line->erp_receivable || $line->closed_at || ! $line->material?->is_active) {
                    throw ValidationException::withMessages(['purchase_line_id' => __('This purchase line is closed for receiving.')]);
                }

                if ((float) $data['received_qty'] > $line->remainingQuantity()) {
                    throw ValidationException::withMessages(['received_qty' => __('Received quantity exceeds the remaining :qty.', ['qty' => $line->remainingQuantity()])]);
                }

                $sampling = app(\App\Services\Quality\ReceivingSamplingService::class);
                $spec = $sampling->rule($line->material_id, $line->revision ?? '', (float) $data['received_qty']);
                $plan = $spec ? \App\Models\InspectionPlan::whereKey($spec['rule']->inspection_plan_id)->active()->published()->first()
                    : $this->inspections->applicablePlan($line->material);
                if (! $plan || ! collect($plan->criteria)->contains(fn ($criterion) => $criterion['required'] ?? true)) {
                    throw ValidationException::withMessages(['purchase_line_id' => __('A published inspection plan with a required criterion is needed for this material.')]);
                }

                $inspection = $this->inspections->start(
                    $line->material,
                    'RCV-'.Str::ulid(),
                    (float) $data['received_qty'],
                    $plan,
                    $actor,
                    $data['supplier_lot_ref'] ?? null,
                );

                if ($spec) {
                    $sampling->attach($inspection, $spec);
                }

                return PurchaseReceipt::create([
                    ...$matchesDelivery,
                    'purchase_order_line_id' => $line->id,
                    'inspection_id' => $inspection->id,
                    'delivery_date' => $data['delivery_date'] ?? null,
                    'material_revision' => $data['material_revision'] ?? null,
                    'received_qty' => $data['received_qty'],
                    'received_by_id' => $actor->id,
                ]);
            });
        } catch (UniqueConstraintViolationException $error) {
            // The same delivery line may have been submitted simultaneously
            // against two different PO lines. Let the database pick one.
            $existing = PurchaseReceipt::where($matchesDelivery)->first();
            if (! $existing) {
                throw $error;
            }

            return $this->existingReceipt($existing, $data);
        }
    }

    public function putAway(PurchaseReceipt $receipt, string $lotCode, string $locationCode, User $actor, array $serials = []): PurchaseReceipt
    {
        return DB::transaction(function () use ($receipt, $lotCode, $locationCode, $actor, $serials) {
            $receipt = PurchaseReceipt::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($receipt->id);
            $inspection = Inspection::whereKey($receipt->inspection_id)->lockForUpdate()->firstOrFail();
            $receipt->setRelation('inspection', $inspection);

            if ($lotCode !== $receipt->putAwayLotNumber()) {
                throw ValidationException::withMessages(['lot_code' => __('The scanned lot does not match this receipt.')]);
            }

            $location = ReceivingLocation::where('tenant_id', $actor->tenant_id)
                ->where('code', $locationCode)->where('is_active', true)->with('warehouse')->first();
            if (! $location?->warehouse?->is_active || ! $location->warehouse->acceptsMaterials()) {
                throw ValidationException::withMessages(['location_code' => __('Scan an active receiving location for raw materials.')]);
            }

            $material = $inspection->material;
            $serials = array_map(fn ($v) => app(\App\Support\UnitSerialisation::class)->normalize($v), $serials);
            if ($material->tracking_type === 'serial') {
                \App\Services\Execution\Execution::require(count($serials) === count(array_filter(array_unique($serials), 'strlen'))
                    && (float) count($serials) === $receipt->clearedQuantity(), '序列号物料必须逐件扫码，数量须与放行数量相等。');
            } else {
                \App\Services\Execution\Execution::require($serials === [], '批次物料不需要逐件录序列号。');
            }

            if ($receipt->put_away_at && $receipt->receiving_location_id === $location->id) {
                if ($serials) {
                    $saved = \App\Models\SerialUnit::where('extra_data->purchase_receipt_id', $receipt->id)->pluck('serial_no')->sort()->values()->all();
                    sort($serials);
                    \App\Services\Execution\Execution::require($serials === $saved, '重复上架的零件序列号与首笔不一致。');
                }

                return $receipt;
            }

            if (! $receipt->canPutAway()) {
                throw ValidationException::withMessages(['lot_code' => __('This receipt is not cleared for put-away.')]);
            }

            $lot = MaterialLot::create([
                'tenant_id' => $receipt->tenant_id,
                'material_id' => $material->id,
                'warehouse_id' => $location->warehouse_id,
                'inspection_id' => $inspection->id,
                'lot_number' => $receipt->putAwayLotNumber(),
                'extra_data' => ['parent_lot' => $inspection->lot_number, 'revision' => $receipt->material_revision],
                'supplier_lot_no' => $inspection->supplier_lot_ref,
                'supplier_reference' => $receipt->delivery_no,
                'unit_of_measure' => $material->unit_of_measure,
                'quantity_received' => $receipt->clearedQuantity(),
                'quantity_available' => 0,
                'received_at' => $receipt->created_at,
                'status' => MaterialLot::STATUS_RELEASED,
                'created_by_id' => $actor->id,
            ]);

            foreach ($serials as $sn) {
                \App\Services\Execution\Execution::require(! \App\Models\SerialUnit::findByIdentifier($sn), '零件序列号已登记。');
                $component = \App\Models\SerialUnit::create(['serial_no' => $sn, 'tenant_id' => $receipt->tenant_id, 'material_id' => $material->id, 'status' => \App\Models\SerialUnit::STATUS_COMPLETED,
                    'extra_data' => ['revision' => $receipt->material_revision, 'received_lot_id' => $lot->id, 'purchase_receipt_id' => $receipt->id]]);
                \App\Services\Execution\Execution::claim($component, $sn);
            }

            $document = $this->stock->createDraft([
                'tenant_id' => $receipt->tenant_id,
                'type' => StockDocument::TYPE_MATERIAL_RECEIPT,
                'warehouse_id' => $location->warehouse_id,
                'notes' => __('Delivery :delivery, row :row.', ['delivery' => $receipt->delivery_no, 'row' => $receipt->delivery_line_no]),
                'lines' => [[
                    'material_id' => $material->id,
                    'material_lot_id' => $lot->id,
                    'lot_number' => $lot->lot_number,
                    'quantity' => $receipt->clearedQuantity(),
                    'unit_of_measure' => $material->unit_of_measure,
                ]],
            ], $actor);
            $this->stock->post($document, $actor);

            $receipt->update([
                'receiving_location_id' => $location->id,
                'stock_document_id' => $document->id,
                'put_away_by_id' => $actor->id,
                'put_away_at' => now(),
            ]);

            return $receipt;
        });
    }

    public function closeShort(PurchaseOrderLine $purchaseLine, string $reason, User $actor): void
    {
        DB::transaction(function () use ($purchaseLine, $reason, $actor) {
            $line = PurchaseOrderLine::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($purchaseLine->id);
            if ($line->closed_at) {
                return;
            }
            if (! $line->erp_receivable || $line->remainingQuantity() === 0.0) {
                throw ValidationException::withMessages(['close_reason' => __('This purchase line has no open quantity to close.')]);
            }
            $line->update(['closed_at' => now(), 'closed_by_id' => $actor->id, 'close_reason' => $reason]);
        });
    }

    private function existingReceipt(PurchaseReceipt $existing, array $data): PurchaseReceipt
    {
        if ((int) $existing->purchase_order_line_id !== (int) $data['purchase_line_id']
            || (float) $existing->received_qty !== (float) $data['received_qty']
            || $existing->delivery_date !== ($data['delivery_date'] ?? null)
            || $existing->material_revision !== ($data['material_revision'] ?? null)
            || $existing->inspection->supplier_lot_ref !== ($data['supplier_lot_ref'] ?? null)) {
            throw ValidationException::withMessages(['delivery_line_no' => __('This delivery row has already been received with different details.')]);
        }

        return $existing;
    }
}
