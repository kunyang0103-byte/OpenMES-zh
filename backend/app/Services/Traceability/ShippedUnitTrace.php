<?php

namespace App\Services\Traceability;

use App\Enums\ShipmentStatus;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\ShipmentItem;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Support\UnitSerialisation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ShippedUnitTrace
{
    public const PERMISSION = 'trace.after-sales';

    public const ROLE = 'After Sales';

    public function find(string $serial, User $actor): ?SerialUnit
    {
        Execution::authorize($actor, self::PERMISSION);

        return SerialUnit::where('tenant_id', $actor->tenant_id)
            ->where('serial_no', app(UnitSerialisation::class)->normalize($serial))
            ->whereNotNull('serial_no')->where('status', SerialUnit::STATUS_SHIPPED)
            ->whereNotNull('shipped_at')->first();
    }

    public function details(SerialUnit $unit): array
    {
        $unit->load([
            'workOrder' => fn ($q) => $q->withTrashed()->where('tenant_id', $unit->tenant_id),
            'workOrder.productType' => fn ($q) => $q->withTrashed()->where('tenant_id', $unit->tenant_id),
            'carton' => fn ($q) => $q->where('tenant_id', $unit->tenant_id),
            'pallet' => fn ($q) => $q->withTrashed()->where('tenant_id', $unit->tenant_id),
        ]);
        $card = DB::table('execution_cards')->where('serial_unit_id', $unit->id)->first();
        $manifest = $card ? DB::table('execution_dispatch_units as d')->join('shipments as s', 's.id', '=', 'd.shipment_id')
            ->where('d.card_id', $card->id)->where('s.tenant_id', $unit->tenant_id)->where('s.status', ShipmentStatus::Confirmed->value)
            ->first(['s.shipment_no', 's.erp_reference', 's.confirmed_at']) : null;
        if (! $manifest && ($unit->pallet_id || $unit->carton_id)) {
            $item = ShipmentItem::withTrashed()->where('tenant_id', $unit->tenant_id)->whereNotNull('loaded_at')
                ->where(fn ($q) => $q->where('pallet_id', $unit->pallet_id ?: 0)->orWhere('carton_id', $unit->carton_id ?: 0))
                ->whereHas('shipment', fn ($q) => $q->withTrashed()->where('tenant_id', $unit->tenant_id)->where('status', ShipmentStatus::Confirmed->value))
                ->with(['shipment' => fn ($q) => $q->withTrashed()])->latest('loaded_at')->first();
            $manifest = $item?->shipment?->only(['shipment_no', 'erp_reference', 'confirmed_at']);
        }

        $tests = [];
        if ($card) {
            $runs = DB::table('execution_tests')->where('card_id', $card->id)->orderBy('tested_at')
                ->get(['id', 'history_id', 'step_no', 'cycle', 'run_key', 'verdict', 'tested_at', 'source', 'evidence_sha256']);
            $reports = Schema::hasTable('execution_test_reports')
                ? DB::table('execution_test_reports')->where('tenant_key', $unit->tenant_id ?? 0)->where('status', 'recorded')
                    ->whereIn('history_id', $runs->pluck('history_id'))->get(['history_id', 'filename', 'sha256'])->keyBy('history_id')
                : collect();
            $tests = $runs->map(function ($run) use ($reports, $unit) {
                $report = $reports->get($run->history_id);

                return [...(array) $run, 'filename' => $report?->filename, 'evidence_sha256' => $report?->sha256 ?? $run->evidence_sha256,
                    'evidence' => ($report || $run->evidence_sha256)
                        ? route('after-sales.evidence', ['serial' => $unit->serial_no, 'test' => $run->id]) : null];
            });
        }
        if (! $card) {
            $tests = $unit->history()->get()->filter(fn ($record) => ($record->parameters['event'] ?? '') === 'test')
                ->map(fn ($record) => ['id' => $record->id, 'verdict' => $record->result, 'run_key' => $record->parameters['run_id'] ?? null,
                    'tested_at' => $record->processed_at?->toIso8601String()])->values();
        }

        return [
            'serial' => $unit->serial_no,
            'order' => $unit->workOrder?->order_no,
            'product' => $unit->workOrder?->productType?->name,
            'materials' => $this->materials($unit),
            'tests' => $tests,
            'reworks' => $card ? DB::table('execution_reworks')->where('card_id', $card->id)->orderBy('id')->get([
                'id', 'target_step', 'test_step', 'reason', 'repair_notes', 'status', 'created_at', 'repaired_at', 'closed_at',
            ]) : [],
            'shipment' => $manifest,
            'packing' => ['carton' => $unit->carton?->carton_no, 'pallet' => $unit->pallet?->pallet_no],
            'shipped_at' => $unit->shipped_at->toIso8601String(),
        ];
    }

    /** Breadth-first traversal of installed children; removed bindings remain visible as history. */
    public function materials(SerialUnit $unit): array
    {
        $seen = [$unit->id => true];
        $frontier = [$unit->id];
        $rows = [];
        $hasPreassembly = Schema::hasTable('execution_preassembly_bindings');
        $hasDetach = $hasPreassembly && Schema::hasColumn('execution_preassembly_bindings', 'detached_at');
        while ($frontier !== []) {
            $parents = $frontier;
            $bindings = SerialUnitComponent::where('tenant_id', $unit->tenant_id)->whereIntegerInRaw('serial_unit_id', $frontier)
                ->with([
                    'material' => fn ($q) => $q->withTrashed()->where('tenant_id', $unit->tenant_id),
                    'materialLot' => fn ($q) => $q->withTrashed()->where('tenant_id', $unit->tenant_id),
                    'componentUnit' => fn ($q) => $q->where('tenant_id', $unit->tenant_id),
                    'unit' => fn ($q) => $q->where('tenant_id', $unit->tenant_id),
                ])->orderBy('id')->get();
            $frontier = [];
            foreach ($bindings as $binding) {
                $child = $binding->componentUnit;
                $rows[] = [
                    'id' => $binding->id, 'parent' => $binding->unit?->display_id, 'identifier' => $binding->identifier,
                    'component_serial' => $child?->serial_no, 'material' => $binding->material?->code,
                    'name' => $binding->material?->name, 'lot_number' => $binding->materialLot?->lot_number,
                    'supplier_lot' => $binding->materialLot?->supplier_lot_no, 'quantity' => $binding->quantity,
                    'bound_at' => $binding->bound_at?->toIso8601String(), 'unbound_at' => $binding->unbound_at?->toIso8601String(),
                ];
                if (! $binding->unbound_at && $child && ! isset($seen[$child->id])) {
                    $seen[$child->id] = true;
                    $frontier[] = $child->id;
                }
            }
            if ($hasPreassembly) {
                $moduleBindings = DB::table('execution_preassembly_bindings as binding')
                    ->join('execution_preassembly_parts as part', 'part.id', '=', 'binding.preassembly_part_id')
                    ->join('execution_cards as source', 'source.id', '=', 'part.source_card_id')
                    ->join('execution_cards as destination', 'destination.id', '=', 'binding.card_id')
                    ->join('serial_units as child', 'child.id', '=', 'source.serial_unit_id')
                    ->join('serial_units as parent', 'parent.id', '=', 'destination.serial_unit_id')
                    ->where('parent.tenant_id', $unit->tenant_id)->where('child.tenant_id', $unit->tenant_id)
                    ->whereIntegerInRaw('parent.id', $parents)
                    ->select(['binding.id', 'binding.bound_at', 'part.code', 'child.id as child_id', 'child.serial_no',
                        'parent.serial_no as parent_sn', 'parent.psn as parent_psn'])
                    ->selectRaw($hasDetach ? 'binding.detached_at as unbound_at' : 'null as unbound_at')->orderBy('binding.id')->get();
                foreach ($moduleBindings as $module) {
                    $rows[] = ['id' => 'preassembly-'.$module->id, 'parent' => $module->parent_sn ?? $module->parent_psn,
                        'identifier' => $module->code, 'component_serial' => $module->serial_no, 'material' => null, 'name' => '预装模组',
                        'lot_number' => null, 'supplier_lot' => null, 'quantity' => 1,
                        'bound_at' => $module->bound_at, 'unbound_at' => $module->unbound_at];
                    if (! $module->unbound_at && ! isset($seen[$module->child_id])) {
                        $seen[$module->child_id] = true;
                        $frontier[] = $module->child_id;
                    }
                }
            }
        }

        return $rows;
    }
}
