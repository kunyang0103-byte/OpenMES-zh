<?php

namespace App\Services\Erp;

use App\Enums\ShipmentStatus;
use App\Models\Shipment;
use App\Models\StockDocument;
use App\Services\Execution\Execution;
use App\Support\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ErpFinishedOutboundSyncService
{
    public function __construct(private TenantContext $tenant) {}

    public function import(array $outbounds): array
    {
        abort_unless($this->tenant->isEstablished(), 403);

        return ErpReadSyncService::importRows($outbounds, 'erp_outbound_no', $this->acknowledge(...));
    }

    private function acknowledge(array $row): array
    {
        $data = Validator::make($row, [
            'erp_outbound_no' => 'required|string|max:120',
            'shipment_no' => 'nullable|string|max:64',
            'stock_document_no' => 'nullable|string|max:100',
            'sales_order_no' => 'nullable|string|max:100',
            'serials' => 'nullable|array|max:500',
            'serials.*' => 'required|string|max:128',
            'outbound_at' => 'nullable|date',
            'transport_mode' => ['nullable', Rule::in(Shipment::TRANSPORT_MODES)],
            'carrier' => 'nullable|string|max:100',
            'vehicle_no' => 'nullable|string|max:64',
            'driver_name' => 'nullable|string|max:64',
            'driver_phone' => 'nullable|string|max:32',
            'notes' => 'nullable|string|max:1000',
        ])->validate();
        $reference = $data['erp_outbound_no'];
        $salesOrder = filled($data['sales_order_no'] ?? null) ? $data['sales_order_no'] : null;
        $docNo = filled($data['stock_document_no'] ?? null) ? $data['stock_document_no'] : null;
        $shipmentNo = filled($data['shipment_no'] ?? null) ? $data['shipment_no'] : null;
        $serials = array_unique($data['serials'] ?? []);
        Execution::require($shipmentNo !== null || $docNo !== null || $salesOrder !== null || $serials !== [], '请提供发运单号、成品出库单号、销售单号或序列号。');

        $shipment = $this->shipment($shipmentNo, $serials, $salesOrder, $docNo);
        $documents = $this->issueDocuments($shipment, $docNo);
        Execution::require($shipment || $documents->isNotEmpty(), '未找到匹配的发运单或已过账成品出库单。');

        $outboundAt = Carbon::parse($data['outbound_at'] ?? now())->utc();
        $links = [];
        if ($shipment) {
            $message = '发运单已关联其他 ERP 出库单号，不能覆盖。';
            Execution::require(blank($shipment->erp_outbound_no) || $shipment->erp_outbound_no === $reference, $message);
            $links[] = $this->pendingLink('shipment', $shipment->id, $reference, $message);
        }
        foreach ($documents as $document) {
            $message = '成品出库单已回执其他 ERP 凭证号，不能覆盖。';
            Execution::require(! $document->erp_synced_at || blank($document->erp_reference) || $document->erp_reference === $reference, $message);
            $links[] = $this->pendingLink('stock_document', $document->id, $reference, $message);
        }

        $changed = false;
        if ($shipment) {
            if (blank($shipment->erp_outbound_no)) {
                $shipment->erp_outbound_no = $reference;
            }
            foreach (['transport_mode', 'carrier', 'vehicle_no', 'driver_name', 'driver_phone', 'notes'] as $field) {
                if (filled($data[$field] ?? null) && ($shipment->$field === null || $shipment->$field === '')) {
                    $shipment->$field = $data[$field];
                }
            }
            if ($shipment->isDirty()) {
                $shipment->save();
                $changed = true;
            }
        }
        foreach ($documents as $document) {
            if (! $document->erp_synced_at || $document->erp_reference !== $reference) {
                $document->forceFill(['erp_reference' => $reference, 'erp_synced_at' => $outboundAt])->save();
                $changed = true;
            }
        }
        foreach (array_filter($links) as $key) {
            DB::table('execution_erp_outbound_links')->insert([
                ...$key, 'erp_outbound_no' => $reference, 'sales_order_no' => $salesOrder ?? $shipment?->erp_reference,
                'outbound_at' => $outboundAt, 'created_at' => now(),
            ]);
        }

        return ['status' => $changed ? 'imported' : 'skipped', 'idempotent_replay' => ! $changed,
            'shipment_id' => $shipment?->id, 'stock_document_ids' => $documents->pluck('id')->all()];
    }

    private function shipment(?string $number, array $serials, ?string $order, ?string $docNo): ?Shipment
    {
        $tenant = $this->tenant->id();
        $query = Shipment::where('tenant_id', $tenant)->where('status', '!=', ShipmentStatus::Cancelled)->lockForUpdate();
        if ($number !== null) {
            $shipment = $query->where('shipment_no', $number)->first();
        } elseif ($serials !== []) {
            $ids = DB::table('serial_units')->where('tenant_id', $tenant)->whereIn('serial_no', $serials)->pluck('id');
            Execution::require($ids->count() === count($serials), '未找到全部成品序列号。');
            $matches = DB::table('execution_cards as c')
                ->join('execution_dispatch_units as d', 'd.card_id', '=', 'c.id')
                ->join('shipments as s', 's.id', '=', 'd.shipment_id')
                ->whereIn('c.serial_unit_id', $ids)->where('s.tenant_id', $tenant)
                ->whereNull('s.deleted_at')->where('s.status', '!=', ShipmentStatus::Cancelled->value)
                ->pluck('d.shipment_id', 'c.serial_unit_id');
            Execution::require($matches->count() === $ids->count(), '未找到关联装车单。');
            Execution::require($matches->unique()->count() === 1, '序列号跨越多张发运单。');
            $shipment = $query->find($matches->first());
        } elseif ($order !== null && $docNo === null) {
            $matches = $query->where('erp_reference', $order)->orderBy('id')->limit(2)->get();
            Execution::require($matches->count() <= 1, '销售单号匹配到多张发运单，请指定 shipment_no 或 serials。');
            $shipment = $matches->first();
        } else {
            return null;
        }
        Execution::require($shipment !== null, '未找到匹配的有效发运单。');
        Execution::require($order === null || blank($shipment->erp_reference) || $shipment->erp_reference === $order, '发运单与销售单号不一致。');

        return $shipment;
    }

    private function issueDocuments(?Shipment $shipment, ?string $number): Collection
    {
        $documents = StockDocument::where('tenant_id', $this->tenant->id())
            ->where('type', StockDocument::TYPE_PRODUCT_ISSUE)->where('status', StockDocument::STATUS_POSTED)
            ->where(function ($query) use ($shipment, $number) {
                if ($shipment) {
                    $query->whereIn('id', DB::table('execution_dispatch_units')->where('shipment_id', $shipment->id)
                        ->whereNotNull('issue_document_id')->select('issue_document_id'));
                }
                if ($number !== null) {
                    $query->orWhere('document_no', $number);
                }
            })->orderBy('id')->lockForUpdate()->get();
        Execution::require($number === null || $documents->containsStrict('document_no', $number), '未找到指定的已过账成品出库单。');
        if ($shipment !== null && $number !== null) {
            $namedDoc = $documents->firstWhere('document_no', '===', $number);
            $message = '指定的成品出库单不属于该发运单。';
            $usedElsewhere = DB::table('execution_dispatch_units')->where('issue_document_id', $namedDoc->id)
                ->where('shipment_id', '!=', $shipment->id)->exists();
            Execution::require(! $usedElsewhere, $message);

            $shipmentDocIds = DB::table('execution_dispatch_units')->where('shipment_id', $shipment->id)
                ->whereNotNull('issue_document_id')->pluck('issue_document_id');
            Execution::require($shipmentDocIds->isEmpty() || $shipmentDocIds->contains($namedDoc->id), $message);
        }

        return $documents;
    }

    private function pendingLink(string $type, int $id, string $reference, string $message): ?array
    {
        $key = ['tenant_key' => $this->tenant->id() ?? 0, 'target_type' => $type, 'target_id' => $id];
        $existing = DB::table('execution_erp_outbound_links')->where($key)->lockForUpdate()->first();
        Execution::require(! $existing || $existing->erp_outbound_no === $reference, $message);

        return $existing ? null : $key;
    }
}
