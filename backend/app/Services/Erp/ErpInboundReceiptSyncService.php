<?php

namespace App\Services\Erp;

use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\ReceivingLocation;
use App\Models\StockDocument;
use App\Models\Warehouse;
use App\Services\Execution\Execution;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Execution\MaterialHandoffService;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Warehouse\StockDocumentService;
use App\Support\TenantContext;
use App\Support\Units\UnitNormalizer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ErpInboundReceiptSyncService
{
    public function __construct(
        private TenantContext $tenant,
        private StockDocumentService $stock,
        private MaterialHandoffService $handoff,
        private LotSerialRegistry $registry,
    ) {}

    public function import(array $receipts): array
    {
        abort_unless($this->tenant->isEstablished(), 403);

        return ErpReadSyncService::importRows($receipts, 'erp_receipt_no', $this->receive(...));
    }

    private function receive(array $row): array
    {
        $data = Validator::make($row, [
            'erp_receipt_no' => 'required|string|max:100',
            'material_code' => 'required|string|max:100',
            'lot_number' => 'required|string|max:100',
            'quantity' => 'required|numeric|decimal:0,3|gt:0|max:99999999999.999',
            'warehouse_code' => 'nullable|string|max:100',
            'location_code' => 'nullable|string|max:128',
            'material_revision' => 'nullable|string|max:80',
            'supplier_code' => 'nullable|string|max:100',
            'supplier_lot_no' => 'nullable|string|max:100',
            'delivery_note_no' => 'nullable|string|max:100',
            'external_source' => 'nullable|string|max:100',
            'serials' => 'nullable|array|list|max:500',
            'serials.*' => 'required|string|max:100',
            'unit_of_measure' => 'nullable|string|max:32',
            'received_at' => 'nullable|date',
            'expiry_date' => 'nullable|date',
            'booked_at_source' => 'nullable|boolean',
            'notes' => 'nullable|string|max:1000',
        ], [
            'serials.*.*' => '每个零件序列号须为非空文本，最多 100 个字符。',
            'serials.*' => '请按列表提供零件序列号，每行最多 500 个。',
            'delivery_note_no.*' => '送货单号须为不超过 100 个字符的文本。',
            'external_source.*' => '外部来源须为不超过 100 个字符的文本。',
        ])->validate();

        $tenantId = $this->tenant->id();
        $material = Material::where('tenant_id', $tenantId)->where('code', $data['material_code'])->lockForUpdate()->first();
        Execution::require((bool) $material?->is_active, '入库物料不存在或未启用。');
        Execution::require(! isset($data['unit_of_measure']) || UnitNormalizer::forCurrentTenant()->same($data['unit_of_measure'], $material->unit_of_measure),
            '入库单位与物料基础单位不一致。');

        $code = trim($data['warehouse_code'] ?? '');
        $warehouse = $code === '' ? Warehouse::resolveDefault(Warehouse::KIND_RAW_MATERIAL)
            : Warehouse::where('tenant_id', $tenantId)->active()->forMaterials()
                ->where(fn ($q) => $q->where('code', $code)->orWhere('erp_code', $code))->first();
        Execution::require($warehouse !== null && $warehouse->tenant_id === $tenantId && $warehouse->acceptsMaterials(), '未找到可用的原料仓。');

        $reference = $data['erp_receipt_no'];
        $key = ['tenant_key' => $tenantId ?? 0, 'erp_receipt_no' => $reference];
        $qty = (float) $data['quantity'];
        $link = DB::table('execution_erp_inbound_links')->where($key)->lockForUpdate()->first();
        if ($link) {
            $lot = MaterialLot::where('tenant_id', $tenantId)->whereKey($link->material_lot_id)
                ->where('material_id', $material->id)->where('lot_number', $data['lot_number'])->first();
            if ($link->material_id !== $material->id || ! $lot || $link->warehouse_id !== $warehouse->id
                || abs((float) $link->quantity - $qty) >= 0.0001) {
                throw ValidationException::withMessages(['erp_receipt_no' => '同一 ERP 入库单号的物料、批次、仓库或数量与历史记录不一致。']);
            }
            $this->registry->assertErpReplayMatches($lot, 'receipt:'.$link->stock_document_id, $data['serials'] ?? []);

            return ['status' => 'skipped', 'idempotent_replay' => true,
                'stock_document_id' => $link->stock_document_id, 'material_lot_id' => $link->material_lot_id];
        }

        $receivedAt = ErpTimestamp::local($data['received_at'] ?? null);
        $booked = (bool) ($data['booked_at_source'] ?? false);
        $lot = $this->receiveLot($data, $material, $warehouse, $receivedAt);
        $document = $this->stock->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_RECEIPT, 'tenant_id' => $tenantId,
            'warehouse_id' => $warehouse->id, 'notes' => $data['notes'] ?? $reference,
            'lines' => [[
                'material_id' => $material->id, 'material_lot_id' => $lot->id, 'lot_number' => $lot->lot_number,
                'quantity' => $qty, 'unit_of_measure' => $material->unit_of_measure, 'booked_at_source' => $booked,
            ]],
        ], null);
        $posted = $this->stock->post($document, null);
        $posted->forceFill(['erp_reference' => $reference, 'erp_synced_at' => $receivedAt])->save();
        $this->registry->recordErpSerials($lot, $data, 'receipt:'.$posted->id);
        DB::table('execution_erp_inbound_links')->insert([
            ...$key, 'stock_document_id' => $posted->id, 'material_id' => $material->id,
            'material_lot_id' => $lot->id, 'warehouse_id' => $warehouse->id, 'quantity' => $qty,
            'booked_at_source' => $booked, 'received_at' => $receivedAt, 'created_at' => now(),
        ]);

        return ['status' => 'imported', 'idempotent_replay' => false, 'stock_document_id' => $posted->id, 'material_lot_id' => $lot->id];
    }

    private function receiveLot(array $data, Material $material, Warehouse $warehouse, Carbon $receivedAt): MaterialLot
    {
        $lot = MaterialLot::where('tenant_id', $material->tenant_id)->where('lot_number', $data['lot_number'])->lockForUpdate()->first();
        $revision = $data['material_revision'] ?? null;
        $quantity = (float) $data['quantity'];
        if (isset($data['expiry_date'])) {
            Execution::require(! (new MaterialLot(['expiry_date' => $data['expiry_date']]))->isExpired(), '入库批次已过有效期。');
        }
        $location = null;
        if (filled($data['location_code'] ?? null)) {
            $location = Execution::lockForNoKeyUpdate(ReceivingLocation::where('tenant_id', $material->tenant_id)
                ->where('warehouse_id', $warehouse->id)->where('is_active', true)->where('is_quarantine', false)
                ->where('code', trim($data['location_code'])))->first();
            Execution::require($location !== null, '入库库位不存在、未启用、属于隔离区或不属于指定仓库。');
        }
        if (! $lot) {
            return MaterialLot::create([
                'tenant_id' => $material->tenant_id, 'material_id' => $material->id, 'lot_number' => $data['lot_number'],
                'warehouse_id' => $warehouse->id, 'quantity_received' => $quantity, 'quantity_available' => 0,
                'unit_of_measure' => $material->unit_of_measure, 'received_at' => $receivedAt, 'expiry_date' => $data['expiry_date'] ?? null,
                'supplier_lot_no' => $data['supplier_lot_no'] ?? null, 'supplier_reference' => $data['erp_receipt_no'],
                'status' => MaterialLot::STATUS_RELEASED,
                'extra_data' => array_filter([
                    'source' => 'erp_inbound', 'revision' => $revision,
                    'receiving_location_id' => $location?->id, 'supplier_code' => $data['supplier_code'] ?? null,
                ], fn ($value) => $value !== null),
            ]);
        }

        Execution::require($lot->material_id === $material->id, '入库批次已属于其他物料。');
        Execution::require(($lot->warehouse_id === null || $lot->warehouse_id === $warehouse->id)
            && ! $lot->warehouseStocks()->where('warehouse_id', '!=', $warehouse->id)->where('quantity', '!=', 0)->exists(),
            '该批次已在其他仓库，请使用不同批号入库。');
        $lot->warehouse_id = $warehouse->id;
        Execution::require(MaterialHandoffService::issueLocations(collect([$lot]), $material->tenant_id, lock: true)->has($lot->id),
            '原批次所在库位已隔离、停用或与仓库不匹配。');
        Execution::require(! $lot->isExpired() && ! in_array($lot->status, [MaterialLot::STATUS_QUARANTINE, MaterialLot::STATUS_REJECTED, MaterialLot::STATUS_EXPIRED], true)
            && ! MaterialLotStopService::isStopped($lot->id), '批次已隔离、拒收、过期或停用，不能入库。');
        $existingRevision = $this->handoff->revision($lot);
        Execution::require($revision === null || $existingRevision === null || $existingRevision === $revision, '入库物料版本与批次不一致。');

        $extra = $lot->extra_data ?? [];
        if ($revision !== null && $existingRevision === null) {
            $extra['revision'] = $revision;
        }
        if ($location) {
            $extra['receiving_location_id'] = $location->id;
        }
        if ($extra !== []) {
            $lot->extra_data = $extra;
        }
        foreach (['supplier_lot_no', 'expiry_date'] as $field) {
            if (isset($data[$field]) && $lot->$field === null) {
                $lot->$field = $data[$field];
            }
        }
        // Every receipt adds serial capacity. StockDocumentService::post handles availability and both ledgers.
        $lot->quantity_received = round((float) $lot->quantity_received + $quantity, 4);
        $lot->save();

        return $lot;
    }
}
