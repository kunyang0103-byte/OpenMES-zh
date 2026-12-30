<?php

namespace App\Services\Quality;

use App\Models\MaterialLot;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\StockDocument;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Warehouse\StockDocumentService;
use Illuminate\Support\Facades\DB;

class ComponentRecoveryService
{
    /** Each released recovery lot points back to the source lot on its original binding. */
    public static function lotFamily(MaterialLot $lot): array
    {
        $seen = [$lot->id => true];
        $frontier = [$lot->id];
        while ($frontier !== []) {
            $children = DB::table('execution_component_recoveries as r')
                ->join('serial_unit_components as b', 'b.id', '=', 'r.binding_id')
                ->join('material_lots as l', 'l.id', '=', 'r.recovered_lot_id')
                ->where('b.tenant_id', $lot->tenant_id)->where('l.tenant_id', $lot->tenant_id)
                ->whereIntegerInRaw('b.material_lot_id', $frontier)->where('r.decision', 'released')
                ->pluck('r.recovered_lot_id')->all();
            $frontier = array_values(array_diff($children, array_keys($seen)));
            $seen += array_fill_keys($frontier, true);
        }

        return array_keys($seen);
    }

    public static function unavailable(SerialUnit $part): bool
    {
        return DB::table('execution_component_recoveries as r')
            ->join('serial_unit_components as b', 'b.id', '=', 'r.binding_id')
            ->where('b.component_serial_unit_id', $part->id)->whereNotNull('r.removed_at')
            ->where(fn ($q) => $q->whereNull('r.decision')->orWhere('r.decision', 'rejected'))->exists();
    }

    public function approve(SerialUnitComponent $binding, string $reason, User $actor): void
    {
        Execution::authorize($actor, Execution::QUALITY);
        Execution::require($binding->unit->status === SerialUnit::STATUS_SCRAPPED && ! $binding->unbound_at
            && $binding->material_id && ($binding->component_serial_unit_id || $binding->material_lot_id),
            '须指定已报废整机上仍在装、且已登记序列号或来源批次的部件。');
        DB::table('execution_component_recoveries')->insertOrIgnore([
            'binding_id' => $binding->id, 'approved_by' => $actor->id,
            'approval_reason' => $reason, 'approved_at' => now(),
        ]);
    }

    public function recordRemoval(SerialUnitComponent $binding, User $actor): void
    {
        DB::table('execution_component_recoveries')->insertOrIgnore(['binding_id' => $binding->id]);
        DB::table('execution_component_recoveries')->where('binding_id', $binding->id)->whereNull('removed_at')
            ->update(['removed_at' => now(), 'removed_by' => $actor->id]);
    }

    /** Stock preassembly has a separate physical binding and must not silently return to its original reservation. */
    public function recordStockRemoval(int $binding, User $actor): void
    {
        DB::table('execution_component_recoveries')->insertOrIgnore([
            'preassembly_binding_id' => $binding, 'removed_at' => now(), 'removed_by' => $actor->id,
        ]);
    }

    public function rejectStockRemoval(int $binding, string $reason, User $actor): void
    {
        Execution::authorize($actor, Execution::QUALITY);
        $row = DB::table('execution_component_recoveries')->where('preassembly_binding_id', $binding)->lockForUpdate()->firstOrFail();
        Execution::require($row->removed_at && ! $row->decided_at && $row->removed_by !== $actor->id,
            '须由另一位质量人员判定已拆下的待判模组。');
        DB::table('execution_component_recoveries')->where('id', $row->id)->update([
            'decision' => 'rejected', 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_reason' => $reason,
        ]);
    }

    /** Preserve the original issue and binding. Approved stock gets its own traced lot. */
    public function decide(SerialUnitComponent $binding, bool $passed, ?string $locationCode, string $reason, User $actor): void
    {
        Execution::authorize($actor, Execution::QUALITY);
        $recovery = DB::table('execution_component_recoveries')->where('binding_id', $binding->id)->lockForUpdate()->firstOrFail();
        Execution::require($recovery->removed_at && ! $recovery->decided_at, '零件尚未拆回或已完成质量判定。');
        $updates = ['decided_by' => $actor->id, 'decided_at' => now(),
            'decision' => $passed ? 'released' : 'rejected', 'decision_reason' => $reason];

        if ($passed) {
            // Exact source link only; an identifier of unknown provenance needs disposition outside stock.
            $source = $binding->material_lot_id ? MaterialLot::where('tenant_id', $actor->tenant_id)
                ->lockForUpdate()->findOrFail($binding->material_lot_id) : null;
            Execution::require(! $source || ! MaterialLotStopService::isStopped($source->id), '原批次仍在质量停用，不能恢复可用库存。');
            $part = $binding->componentUnit;
            if ($part) {
                $part = SerialUnit::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($part->id);
                Execution::require($part->status === SerialUnit::STATUS_COMPLETED && ! MaterialLotStopService::holds($part)
                    && ! $part->installedIn()->installed()->exists(),
                    '拆回件状态异常，或仍关联在装记录。');
            }
            $material = $binding->material;
            Execution::require($material && ($source || $part) && (! $source || $source->material_id === $material->id)
                && (! $part || ($part->material_id === $material->id && (float) $binding->quantity === 1.0))
                && (($binding->captured_tracking_type ?? $material->tracking_type) !== 'serial' || $part?->serial_no),
                '缺少零件或批次实物标识，不能回可用库存。');
            $location = ReceivingLocation::where('tenant_id', $actor->tenant_id)->where('code', $locationCode)
                ->where('is_active', true)->where('is_quarantine', false)->with('warehouse')->first();
            Execution::require($location?->warehouse?->is_active && $location->warehouse->tenant_id === $actor->tenant_id
                && $location->warehouse->acceptsMaterials(), '请扫描已启用的物料回库库位。');

            $lot = MaterialLot::create([
                'tenant_id' => $actor->tenant_id, 'material_id' => $material->id,
                'warehouse_id' => $location->warehouse_id, 'lot_number' => 'REC-'.$recovery->id,
                'supplier_lot_no' => $source?->supplier_lot_no, 'manufacturing_date' => $source?->manufacturing_date,
                'expiry_date' => $source?->expiry_date, 'unit_of_measure' => $material->unit_of_measure,
                'status' => MaterialLot::STATUS_RELEASED, 'quantity_received' => $binding->quantity,
                'quantity_available' => 0, 'received_at' => now(), 'created_by_id' => $actor->id,
                'extra_data' => ['receiving_location_id' => $location->id, 'recovery_id' => $recovery->id, 'original_lot_id' => $source?->id,
                    'revision' => $source?->extra_data['revision'] ?? $part?->extra_data['revision'] ?? null],
            ]);
            Execution::require(! $lot->isExpired(), '原件已过保质期，不能放回可用库存。');
            $stock = app(StockDocumentService::class);
            $doc = $stock->createDraft([
                'type' => StockDocument::TYPE_MATERIAL_RECEIPT, 'tenant_id' => $actor->tenant_id,
                'warehouse_id' => $location->warehouse_id, 'notes' => '拆件质量放行 '.$lot->lot_number,
                'lines' => [['material_id' => $material->id, 'material_lot_id' => $lot->id, 'lot_number' => $lot->lot_number,
                    'quantity' => $binding->quantity, 'unit_of_measure' => $material->unit_of_measure]],
            ], $actor);
            $stock->post($doc, $actor);
            if ($part) {
                $part->update(['extra_data' => [...($part->extra_data ?? []), 'received_lot_id' => $lot->id]]);
            }
            $updates += ['location_id' => $location->id, 'recovered_lot_id' => $lot->id, 'stock_document_id' => $doc->id];
        }

        DB::table('execution_component_recoveries')->where('id', $recovery->id)->update($updates);
        Execution::event($binding->unit, $actor, 'recovery_disposition', ['binding' => $binding->id, ...$updates]);
    }
}
