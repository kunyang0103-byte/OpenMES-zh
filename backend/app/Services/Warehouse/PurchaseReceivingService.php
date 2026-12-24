<?php

namespace App\Services\Warehouse;

use App\Models\Inspection;
use App\Models\Material;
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

                if (\App\Models\PurchaseIntakeStandard::where('material_id', $line->material_id)->where('revision', $line->revision ?? '')->exists()
                    || $line->material?->default_intake_mode !== null
                    || \App\Models\PurchaseDeliveryLine::where('tenant_key', $actor->tenant_id ?? 0)->where('supplier_code', $data['supplier_code'])
                        ->where('delivery_no', $data['delivery_no'])->exists()) {
                    throw ValidationException::withMessages(['purchase_line_id' => '请使用逐行交付收货入口，核对送货信息和收货标准。']);
                }

                $inspection = $this->startInspection($line, (float) $data['received_qty'], $actor,
                    'RCV-'.Str::ulid(), $data['supplier_lot_ref'] ?? null);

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

    public function startInspection(PurchaseOrderLine $line, float $quantity, User $actor, string $lotCode, ?string $supplierLot): Inspection
    {
        $sampling = app(\App\Services\Quality\ReceivingSamplingService::class);
        $spec = $sampling->rule($line->material_id, $line->revision ?? '', $quantity);
        $plan = $spec ? \App\Models\InspectionPlan::whereKey($spec['rule']->inspection_plan_id)->active()->published()->first()
            : $this->inspections->applicablePlan($line->material);
        if (! $plan || ! collect(\App\Models\InspectionPlan::normalizeCriteria($plan->criteria))->contains(fn ($criterion) => $criterion['required'] ?? true)) {
            throw ValidationException::withMessages(['purchase_line_id' => __('A published inspection plan with a required criterion is needed for this material.')]);
        }

        return DB::transaction(function () use ($line, $quantity, $lotCode, $plan, $actor, $supplierLot, $sampling, $spec) {
            $inspection = $this->inspections->start($line->material, $lotCode, $quantity, $plan, $actor, $supplierLot);
            if ($spec) {
                $sampling->attach($inspection, $spec);
            }

            return $inspection;
        });
    }

    public function putAway(PurchaseReceipt $receipt, string $lotCode, string $locationCode, User $actor, array $serials = [], array $serialsByLot = []): PurchaseReceipt
    {
        return DB::transaction(function () use ($receipt, $lotCode, $locationCode, $actor, $serials, $serialsByLot) {
            $receipt = PurchaseReceipt::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($receipt->id);
            $inspection = $receipt->inspection_id ? Inspection::whereKey($receipt->inspection_id)->lockForUpdate()->firstOrFail() : null;
            $receipt->setRelation('inspection', $inspection);

            if ($lotCode !== $receipt->putAwayLotNumber()) {
                throw ValidationException::withMessages(['lot_code' => __('The scanned lot does not match this receipt.')]);
            }

            // Follow global warehouse lock order: materials -> material_lots -> receiving_locations.
            $materialId = $inspection?->material_id ?? $receipt->purchaseOrderLine?->material_id;
            $material = $materialId ? \App\Services\Execution\Execution::lockForNoKeyUpdate(Material::whereKey($materialId))->first() : null;
            $material ??= $inspection?->material ?? $receipt->purchaseOrderLine->material;

            $location = \App\Services\Execution\Execution::lockForNoKeyUpdate(ReceivingLocation::where('tenant_id', $actor->tenant_id)
                ->where('code', $locationCode)->where('is_active', true)->where('is_quarantine', false)
                ->with(['warehouse' => fn ($q) => $q->sharedLock()]))->first();
            if (! $location?->warehouse?->is_active || ! $location->warehouse->acceptsMaterials()) {
                throw ValidationException::withMessages(['location_code' => __('Scan an active receiving location for raw materials.')]);
            }

            if (! $receipt->canPutAway() && ! ($receipt->put_away_at && $receipt->receiving_location_id === $location->id)) {
                throw ValidationException::withMessages(['lot_code' => __('This receipt is not cleared for put-away.')]);
            }

            $batches = $receipt->putAwayBatches();
            $groups = $this->serialGroups($receipt, $batches, $material->tracking_type, $serials, $serialsByLot);
            if ($receipt->put_away_at) {
                return $receipt;
            }

            $documentLines = [];
            foreach ($batches as $index => $batch) {
                $number = $receipt->putAwayLotNumber().(count($receipt->supplier_lots ?? []) > 1 ? '-B'.($index + 1) : '');
                $lot = MaterialLot::create([
                    'tenant_id' => $receipt->tenant_id,
                    'material_id' => $material->id,
                    'warehouse_id' => $location->warehouse_id,
                    'inspection_id' => $inspection?->id,
                    'lot_number' => $number,
                    'extra_data' => ['parent_lot' => $inspection?->lot_number ?? $receipt->intake_code, 'revision' => $receipt->material_revision],
                    'supplier_lot_no' => $batch['reference'],
                    'supplier_reference' => $receipt->delivery_no,
                    'unit_of_measure' => $material->unit_of_measure,
                    'quantity_received' => $batch['quantity'],
                    'quantity_available' => 0,
                    'received_at' => $receipt->created_at,
                    'status' => MaterialLot::STATUS_RELEASED,
                    'created_by_id' => $actor->id,
                ]);

                foreach ($groups[$index] ?? [] as $sn) {
                    \App\Services\Execution\Execution::require(! \App\Models\SerialUnit::findByIdentifier($sn), '零件序列号已登记。');
                    $component = \App\Models\SerialUnit::create(['serial_no' => $sn, 'tenant_id' => $receipt->tenant_id, 'material_id' => $material->id, 'status' => \App\Models\SerialUnit::STATUS_COMPLETED,
                        'extra_data' => ['revision' => $receipt->material_revision, 'received_lot_id' => $lot->id, 'purchase_receipt_id' => $receipt->id]]);
                    \App\Services\Execution\Execution::claim($component, $sn);
                }

                $documentLines[] = [
                    'material_id' => $material->id,
                    'material_lot_id' => $lot->id,
                    'lot_number' => $lot->lot_number,
                    'quantity' => $batch['quantity'],
                    'unit_of_measure' => $material->unit_of_measure,
                ];
            }

            $document = $this->stock->createDraft([
                'tenant_id' => $receipt->tenant_id,
                'type' => StockDocument::TYPE_MATERIAL_RECEIPT,
                'warehouse_id' => $location->warehouse_id,
                'notes' => __('Delivery :delivery, row :row.', ['delivery' => $receipt->delivery_no, 'row' => $receipt->delivery_line_no]),
                'lines' => $documentLines,
            ], $actor);
            $this->stock->post($document, $actor);

            $receipt->update([
                'receiving_location_id' => $location->id,
                'stock_document_id' => $document->id,
                'put_away_by_id' => $actor->id,
                'put_away_at' => now(),
            ]);

            return $receipt;
        }, 3);
    }

    private function serialGroups(PurchaseReceipt $receipt, array $batches, ?string $tracking, array $serials, array $serialsByLot): array
    {
        if ($tracking !== 'serial') {
            \App\Services\Execution\Execution::require($serials === [] && $serialsByLot === [], '批次物料不需要逐件录序列号。');

            return [];
        }

        $multiple = count($receipt->supplier_lots ?? []) > 1;
        \App\Services\Execution\Execution::require(! $multiple || count($batches) === count($serialsByLot), '请按放行的供应商批号录入序列号。');
        $groups = $multiple
            ? array_combine(array_keys($batches), $serialsByLot) : [$serials];
        \App\Services\Execution\Execution::require($multiple ? ! $serials : ! $serialsByLot, '请按各供应商批号录入序列号。');
        $normalizer = app(\App\Support\UnitSerialisation::class);
        foreach ($batches as $index => $batch) {
            $group = array_map($normalizer->normalize(...), $groups[$index]);
            sort($group, SORT_STRING);
            \App\Services\Execution\Execution::require((float) count($group) === (float) $batch['quantity'], '各批号序列号数量须与放行数量相等。');
            $groups[$index] = $group;
        }
        $all = array_merge(...array_values($groups));
        \App\Services\Execution\Execution::require(count($all) === count(array_filter(array_unique($all), 'strlen')), '零件序列号不能为空或重复。');

        if ($receipt->put_away_at) {
            $lotIds = $receipt->stockDocument->lines()->orderBy('sort_order')->pluck('material_lot_id');
            $saved = \App\Models\SerialUnit::where('extra_data->purchase_receipt_id', $receipt->id)->get()->groupBy('extra_data.received_lot_id');
            foreach ($lotIds as $index => $id) {
                \App\Services\Execution\Execution::require(array_values($groups)[$index] === $saved->get($id, collect())->pluck('serial_no')->sort(SORT_STRING)->values()->all(),
                    '重复上架的零件序列号与首笔不一致。');
            }
        }

        return $groups;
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
        if ($existing->source_line || (int) $existing->purchase_order_line_id !== (int) $data['purchase_line_id']
            || (float) $existing->received_qty !== (float) $data['received_qty']
            || $existing->delivery_date !== ($data['delivery_date'] ?? null)
            || $existing->material_revision !== ($data['material_revision'] ?? null)
            || $existing->inspection->supplier_lot_ref !== ($data['supplier_lot_ref'] ?? null)) {
            throw ValidationException::withMessages(['delivery_line_no' => __('This delivery row has already been received with different details.')]);
        }

        return $existing;
    }
}
