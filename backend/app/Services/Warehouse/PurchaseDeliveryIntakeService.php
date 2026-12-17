<?php

namespace App\Services\Warehouse;

use App\Models\PurchaseDeliveryLine;
use App\Models\PurchaseIntakeStandard;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReceipt;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PurchaseDeliveryIntakeService
{
    public const SOURCE_FIELDS = ['organization_code', 'order_no', 'purchase_line_no', 'material_code', 'material_revision', 'expected_qty'];

    public function __construct(private PurchaseReceivingService $receiving) {}

    public function electronicLines(?int $tenantId, string $supplier, string $delivery)
    {
        return PurchaseDeliveryLine::where('tenant_key', $tenantId ?? 0)
            ->where('supplier_code', $supplier)->where('delivery_no', $delivery);
    }

    public function registerDelivery(array $header, array $rows, User $actor): void
    {
        DB::transaction(function () use ($header, $rows, $actor) {
            foreach (collect($rows)->sortBy('delivery_line_no', SORT_NATURAL) as $index => $row) {
                try {
                    $this->register([...$header, ...$row], $actor);
                } catch (ValidationException $error) {
                    throw ValidationException::withMessages(collect($error->errors())
                        ->mapWithKeys(fn ($messages, $key) => ["rows.$index.$key" => $messages])->all());
                }
            }
        }, 3);
    }

    public function register(array $data, User $actor): PurchaseReceipt
    {
        $key = ['tenant_id' => $actor->tenant_id, ...Arr::only($data, ['supplier_code', 'delivery_no', 'delivery_line_no'])];
        $source = array_replace(array_fill_keys(self::SOURCE_FIELDS, null), Arr::only($data, self::SOURCE_FIELDS));
        $source['expected_qty'] = self::decimal($data['expected_qty']);
        $batches = collect($data['supplier_lots'] ?? [])->map(fn ($lot) => [
            'reference' => $lot['reference'], 'quantity' => self::decimal($lot['quantity']),
        ])->sortBy('reference', SORT_STRING)->values()->all();
        if (count(array_unique(array_column($batches, 'reference'))) !== count($batches)) {
            throw ValidationException::withMessages(['supplier_lots' => '同一送货行的供应商批号不能重复。']);
        }
        if ($batches && self::decimal(array_sum(array_column($batches, 'quantity'))) !== self::decimal($data['received_qty'])) {
            throw ValidationException::withMessages(['supplier_lots' => '各供应商批号数量之和必须等于本行实到数量。']);
        }
        $receiptData = [
            'source_line' => $source, 'supplier_lots' => $batches, 'expected_qty' => $source['expected_qty'],
            'received_qty' => self::decimal($data['received_qty']), 'delivery_date' => $data['delivery_date'] ?? null,
        ];

        try {
            return DB::transaction(function () use ($key, $receiptData, $actor) {
                if ($previous = PurchaseReceipt::where($key)->first()) {
                    return $this->existing($previous, $receiptData);
                }

                $receipt = new PurchaseReceipt([...$key, ...$receiptData, 'intake_code' => 'RCV-'.Str::ulid(), 'received_by_id' => $actor->id]);
                $this->advance($receipt, $actor);

                return $receipt;
            }, 3);
        } catch (UniqueConstraintViolationException $error) {
            $previous = PurchaseReceipt::where($key)->first();
            if (! $previous) {
                throw $error;
            }

            return $this->existing($previous, $receiptData);
        }
    }

    public function review(PurchaseReceipt $receipt, User $actor, string $note, ?int $selectedLine): void
    {
        DB::transaction(function () use ($receipt, $actor, $note, $selectedLine) {
            // Match and lock the purchase line before re-reading the receipt.
            $receipt = PurchaseReceipt::where('tenant_id', $actor->tenant_id)->findOrFail($receipt->id);
            $this->advance($receipt, $actor, $selectedLine, $note);
        }, 3);
    }

    public function supplyCertificate(PurchaseReceipt $receipt, User $actor, string $reference): void
    {
        DB::transaction(function () use ($receipt, $actor, $reference) {
            $receipt = PurchaseReceipt::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($receipt->id);
            if ($receipt->intake_hold !== 'certificate_pending' || ! $receipt->intakeStandard?->certificate_name) {
                throw ValidationException::withMessages(['certificate_ref' => '当前收货行没有待补证件。']);
            }
            $receipt->fill([
                'certificate_ref' => $reference, 'certificate_recorded_by_id' => $actor->id, 'certificate_recorded_at' => now(),
            ]);
            $this->prepareInspection($receipt, $receipt->purchaseOrderLine, $actor);
            $receipt->save();
        }, 3);
    }

    public function refreshStandard(PurchaseReceipt $receipt, User $actor): void
    {
        DB::transaction(function () use ($receipt, $actor) {
            $receipt = PurchaseReceipt::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($receipt->id);
            if ($receipt->intake_hold !== 'standard_pending') {
                throw ValidationException::withMessages(['standard' => '当前收货行没有待核对的收货标准。']);
            }
            $receipt->intake_standard_id = null;
            $receipt->unsetRelation('intakeStandard');
            $this->prepareInspection($receipt, $receipt->purchaseOrderLine, $actor);
            $receipt->save();
        }, 3);
    }

    private function advance(PurchaseReceipt $receipt, User $actor, ?int $selectedLine = null, ?string $note = null): void
    {
        abort_unless($receipt->source_line, 404);
        if ($receipt->intake_hold === 'short') {
            $selectedLine = $receipt->purchase_order_line_id;
        }
        [$line, $hold] = $this->match($receipt, $actor->tenant_id, $selectedLine);
        if ($receipt->exists) {
            // Lock after the PO line, matching the existing receipt/return lock order.
            $locked = PurchaseReceipt::whereKey($receipt->id)->lockForUpdate()->firstOrFail();
            $receipt->setRawAttributes($locked->getAttributes(), true);
            if (! in_array($receipt->intake_hold, ['unmatched', 'electronic_mismatch', 'purchase_unavailable', 'short', 'over'], true)) {
                throw ValidationException::withMessages(['purchase_review_note' => '当前收货行没有待采购核对事项。']);
            }
        }

        $actual = (float) $receipt->received_qty;
        $expected = (float) $receipt->expected_qty;
        if ($line && (! $line->erp_receivable || $line->closed_at || ! $line->material->is_active
                || $actual > $line->remainingQuantity(excludingReceiptId: $receipt->id))) {
            $hold = 'purchase_unavailable';
        }
        if (! $hold && $actual > $expected && $note === null) {
            $hold = 'over';
        }
        if (! $hold && $actual < $expected && $note === null) {
            $hold = 'short';
            // A verified short row reserves only the units physically received.
            $receipt->purchase_order_line_id = $line->id;
            $receipt->material_revision = $line->revision;
        }
        if ($hold) {
            if ($note !== null) {
                throw ValidationException::withMessages(['purchase_review_note' => '仍有采购行、送货明细或数量差异，请核对来源凭据。']);
            }
            $receipt->intake_hold = $hold;
            $receipt->save();

            return;
        }

        $receipt->purchase_order_line_id = $line->id;
        $receipt->material_revision = $line->revision;
        if ($note !== null) {
            $receipt->fill(['purchase_reviewed_at' => now(), 'purchase_reviewed_by_id' => $actor->id, 'purchase_review_note' => $note]);
        }
        if ($actual === 0.0) {
            $receipt->intake_hold = 'no_arrival';
        } else {
            $this->prepareInspection($receipt, $line, $actor);
        }
        $receipt->save();
    }

    private function match(PurchaseReceipt $receipt, ?int $tenantId, ?int $selectedLine): array
    {
        $source = $receipt->source_line;
        $delivery = $this->electronicLines($tenantId, $receipt->supplier_code, $receipt->delivery_no);
        if ($electronic = (clone $delivery)->where('delivery_line_no', $receipt->delivery_line_no)->first()) {
            foreach ($source as $field => $value) {
                if ($value !== null && isset($electronic->source_line[$field]) && $value !== $electronic->source_line[$field]) {
                    return [null, 'electronic_mismatch'];
                }
            }
            $source = array_replace($electronic->source_line, array_filter($source, fn ($value) => $value !== null));
        } elseif ($delivery->exists()) {
            return [null, 'electronic_mismatch'];
        }

        $lines = PurchaseOrderLine::where('tenant_id', $tenantId)->where('supplier_code', $receipt->supplier_code)
            ->where('order_no', $source['order_no'])->whereHas('material', fn ($query) => $query->where('code', $source['material_code']))
            ->when(isset($source['organization_code']), fn ($query) => $query->where('organization_code', $source['organization_code']))
            ->when(isset($source['material_revision']), fn ($query) => $query->where('revision', $source['material_revision']))
            ->when(isset($source['purchase_line_no']), fn ($query) => $query->where('line_no', $source['purchase_line_no']))
            ->when($selectedLine !== null, fn ($query) => $query->whereKey($selectedLine))
            ->with('material')->orderBy('id')->limit(2)->lockForUpdate()->get();

        return $lines->count() === 1 ? [$lines->first(), null] : [null, 'unmatched'];
    }

    private function prepareInspection(PurchaseReceipt $receipt, PurchaseOrderLine $line, User $actor): void
    {
        $line->loadMissing('material');
        $standard = $receipt->intakeStandard ?? PurchaseIntakeStandard::where('material_id', $line->material_id)
            ->where('revision', $line->revision ?? '')->latest('id')->first();
        $effectiveMode = $standard?->mode ?? $line->material?->default_intake_mode;
        $receipt->setRelation('intakeStandard', $standard);
        $receipt->intake_standard_id = $standard?->id;
        $receipt->intake_mode = $effectiveMode;
        $receipt->intake_hold = null;
        if ($standard?->certificate_name && ! $receipt->certificate_recorded_at) {
            $receipt->intake_hold = 'certificate_pending';

            return;
        }
        if ($effectiveMode !== PurchaseIntakeStandard::MODE_ORDINARY) {
            try {
                $inspection = $this->receiving->startInspection($line, (float) $receipt->received_qty, $actor,
                    $receipt->intake_code, count($receipt->supplier_lots) === 1 ? $receipt->supplier_lots[0]['reference'] : null);
                $receipt->inspection_id = $inspection->id;
            } catch (ValidationException) {
                if ($standard !== null || $effectiveMode === PurchaseIntakeStandard::MODE_QUALITY) {
                    $receipt->intake_hold = 'standard_pending';
                }
            }
        }
    }

    private function existing(PurchaseReceipt $receipt, array $data): PurchaseReceipt
    {
        foreach ($data as $field => $value) {
            // JSON objects may come back with different key order from the database.
            $stored = $receipt->{$field};
            if (is_array($stored) && is_array($value)) {
                $stored = Arr::sortRecursive($stored);
                $value = Arr::sortRecursive($value);
            }
            if ($stored !== $value) {
                throw ValidationException::withMessages(['delivery_line_no' => __('This delivery row has already been received with different details.')]);
            }
        }

        return $receipt;
    }

    public static function decimal(string|float|int $quantity): string
    {
        return number_format((float) $quantity, 3, '.', '');
    }
}
