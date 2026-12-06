<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Http\Controllers\Web\AfterSalesTraceController;
use App\Http\Controllers\Web\Packaging\PackingListController;
use App\Http\Requests\AfterSalesTraceRequest;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionRequest;
use App\Models\MaterialLot;
use App\Models\Pallet;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\PreassemblyInventory;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Traceability\SerialTraceService;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\UnitSerialisation;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;

class TraceController
{
    public function __construct(private ShippedUnitTrace $trace, private SerialTraceService $serials) {}

    public function search(ExecutionRequest $request)
    {
        $actor = $request->user();
        abort_unless(Execution::can($actor, 'view work orders') && ! $actor->hasRole(ShippedUnitTrace::ROLE), 403);
        $term = $request->validated('q');
        $type = match ($request->validated('type')) {
            'wo', 'order' => 'work_order', 'unit' => 'serial', default => $request->validated('type'),
        };
        $orders = WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor);
        $units = SerialUnit::where('tenant_id', $actor->tenant_id)->whereIn('work_order_id', (clone $orders)->select('id'));
        $normalized = app(UnitSerialisation::class)->normalize($term);
        $claims = DB::table('execution_identifiers')->where('tenant_key', $actor->tenant_id ?? 0)
            ->where('identifier', $normalized)->whereNull('reserved_step_no');
        $types = $type ? [$type] : ['serial', 'lot', 'work_order', 'pallet', 'preassembly'];
        foreach ($types as $candidate) {
            $found = match ($candidate) {
                'serial' => $normalized ? $this->serial((clone $units)->where(fn ($q) => $q->where('serial_no', $normalized)->orWhere('psn', $normalized)
                    ->orWhereIn('id', $claims->select('serial_unit_id')))
                    ->latest('id')->first()) : null,
                'lot' => $this->lot(MaterialLot::where('tenant_id', $actor->tenant_id)->where('lot_number', $term)->first(), clone $units),
                'work_order' => ($order = (clone $orders)->where('order_no', $term)->first()) ? [
                    'order' => $order->only('id', 'order_no', 'status', 'line_id'),
                    'units' => (clone $units)->where('work_order_id', $order->id)->orderBy('id')->get()->map(OrderTravelerController::unitData(...)),
                ] : null,
                'pallet' => ($pallet = Pallet::where('tenant_id', $actor->tenant_id)->where('pallet_no', $term)
                    ->whereIn('work_order_id', (clone $orders)->select('id'))->first()) ? [
                        'pallet' => $pallet->only('id', 'pallet_no', 'status'),
                        'units' => (clone $units)->where('pallet_id', $pallet->id)->orderBy('id')->get()->map(OrderTravelerController::unitData(...)),
                    ] : null,
                'preassembly' => $this->preassembly($term, clone $units),
            };
            if ($found !== null) {
                return ExecutionJson::success(['type' => $candidate, ...$found]);
            }
        }

        abort(404);
    }

    private function serial(?SerialUnit $unit): ?array
    {
        if (! $unit) {
            return null;
        }
        $history = $this->serials->getHistory($unit);
        $material = $this->trace->materials($unit);
        $aliases = DB::table('execution_identifiers')->where(['tenant_key' => $unit->tenant_id ?? 0, 'serial_unit_id' => $unit->id])
            ->whereNull('reserved_step_no')->orderBy('identifier')->pluck('identifier');

        return ['unit' => OrderTravelerController::unitData($unit), 'aliases' => $aliases->concat([$unit->psn, $unit->serial_no])->filter()->unique()->values(),
            'materials' => $material, 'history' => $history->history, 'packing' => [
                'carton_id' => $unit->carton_id, 'pallet_id' => $unit->pallet_id, 'packed_at' => $unit->packed_at,
            ]];
    }

    private function lot(?MaterialLot $lot, $units): ?array
    {
        if (! $lot) {
            return null;
        }
        $bindings = SerialUnitComponent::where('tenant_id', $lot->tenant_id)->where('material_lot_id', $lot->id)
            ->whereIn('serial_unit_id', $units->select('id'))->with('unit')->orderBy('id')->limit(1000)->get();

        return ['lot' => $lot->only('id', 'lot_number', 'material_id', 'status', 'supplier_lot_no'),
            'where_used' => $bindings->map(fn ($row) => ['unit' => OrderTravelerController::unitData($row->unit),
                'binding_id' => $row->id, 'quantity' => $row->quantity, 'bound_at' => $row->bound_at, 'unbound_at' => $row->unbound_at]),
            'active_stop' => MaterialLotStopService::open($lot->id)->first()];
    }

    private function preassembly(string $code, $units): ?array
    {
        $row = DB::table(PreassemblyInventory::PARTS.' as p')->join('execution_cards as c', 'c.id', '=', 'p.source_card_id')
            ->where('p.code', strtoupper($code))->whereIn('c.serial_unit_id', (clone $units)->select('id'))
            ->first(['p.id', 'p.code', 'p.preassembly_batch_id', 'p.recorded_at', 'c.serial_unit_id']);
        if (! $row) {
            return null;
        }
        $edges = DB::table(PreassemblyInventory::BINDINGS.' as b')->join('execution_cards as c', 'c.id', '=', 'b.card_id')
            ->where('b.preassembly_part_id', $row->id)->whereIn('c.serial_unit_id', (clone $units)->select('id'))
            ->orderBy('b.id')->get(['b.id', 'b.step_no', 'b.bound_at', 'b.detached_at', 'c.serial_unit_id']);

        return ['part' => $row, 'bindings' => $edges];
    }

    public function unit(ExecutionRequest $request)
    {
        $unit = $this->trace->find($request->validated('serial'), $request->user());
        abort_unless($unit, 404);
        $data = $this->trace->details($unit);
        $data['tests'] = collect($data['tests'])->map(function (array $row) use ($unit) {
            if (! empty($row['evidence'])) {
                $row['evidence'] = route('after-sales.mes.trace-test', ['test' => $row['id'], 'serial' => $unit->serial_no], false);
            }

            return $row;
        });
        $data['process_inspections']['inspection_evidences'] = array_map(function (array $row) use ($unit) {
            $row['download_url'] = route('after-sales.mes.trace-photo', ['evidence' => $row['id'], 'serial' => $unit->serial_no], false);

            return $row;
        }, $data['process_inspections']['inspection_evidences']);
        $data['packing_list_available'] = $unit->pallet !== null || $unit->carton !== null;
        $data['packing_list_url'] = $data['packing_list_available'] ? route('after-sales.mes.packing-list', ['serial' => $unit->serial_no], false) : null;
        if ($data['shipment'] !== null) {
            $data['shipment']['packing_list_available'] = $data['packing_list_available'];
            $data['shipment']['packing_list_url'] = $data['packing_list_url'];
        }

        return ExecutionJson::success($data);
    }

    public function test(AfterSalesTraceRequest $request, int $test)
    {
        return app(AfterSalesTraceController::class)->evidence($request, $this->trace, $test);
    }

    public function photo(AfterSalesTraceRequest $request, int $evidence)
    {
        return app(AfterSalesTraceController::class)->inspectionEvidence($request, $this->trace, $evidence);
    }

    public function packingList(AfterSalesTraceRequest $request)
    {
        $unit = $this->trace->find($request->validated('serial'), $request->user());
        abort_unless($unit, 404);
        if ($unit->pallet()->withTrashed()->where('tenant_id', $unit->tenant_id)->exists()) {
            return app(PackingListController::class)->afterSales($request, $this->trace);
        }
        $carton = $unit->carton()->where('tenant_id', $unit->tenant_id)->firstOrFail();

        return Pdf::loadHTML('<h1>Packing list</h1><p>'.e($carton->carton_no).'</p><p>'.e($unit->serial_no).'</p>')
            ->setPaper('a4')->stream('packing-list.pdf');
    }
}
