<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\FinishedGoodsService;
use App\Services\Execution\MaterialHandoffService;
use App\Services\Execution\OperatorHandoff;
use App\Services\Execution\PreassemblyInventory;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\ProductionTimeService;
use App\Services\Execution\QualityDispositionService;
use App\Services\Execution\RouteRequirements;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\StationActionSequence;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\StationCrafts;
use App\Services\Execution\StationQualifications;
use App\Services\Execution\StepMaterials;
use App\Services\Execution\SubstituteApprovals;
use App\Services\Execution\Testing\TestReportService;
use App\Services\Execution\TravelerDownloads;
use App\Services\Execution\UnitLabelService;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\UnitWorklist;
use App\Services\Execution\WorkOrderPreparation;
use App\Services\Production\OperatorWorkstationSelection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class WorkOrderTravelerController extends Controller
{
    public function show(Request $request, WorkOrder $workOrder): Response
    {
        $actor = $request->user();
        $support = app(ShiftSupport::class);
        $isOperatorPage = $request->routeIs('operator.*');
        $order = Execution::order($workOrder->id, $actor, false, shiftSupport: $isOperatorPage);
        $borrowed = $isOperatorPage && ! $support->permanent($actor, (int) $order->line_id);
        if ($borrowed) {
            abort_unless($actor->checkPermissionTo('view work orders'), 403);
        } else {
            $this->authorize('view', $order);
        }
        abort_unless($order->execution_release_id, 404);
        $stations = Workstation::where('line_id', $order->line_id)->whereHas('line', fn ($q) => $q->where('tenant_id', $actor->tenant_id))
            ->get(['id', 'name', 'code', 'is_active', 'workstation_type_id', 'tenant_id', 'line_id'])->keyBy('id');
        $requestedStation = $request->has('workstation') ? $request->integer('workstation')
            : app(OperatorWorkstationSelection::class)->storedWorkstationId($request);
        $selectedStation = $isOperatorPage && $stations->get($requestedStation)?->is_active ? $requestedStation : null;
        $desk = app(UnitWorklist::class)->forOrder($order, $actor, $selectedStation, shiftSupport: $isOperatorPage);
        if ($desk['requires_unit_label'] && $selectedStation !== null) {
            $desk['first_stations'] = array_values(array_intersect($desk['first_stations'], [$selectedStation]));
            $desk['preparation_stations'] = array_values(array_intersect($desk['preparation_stations'], [$selectedStation]));
            $desk['can_launch'] = $desk['can_launch'] && $desk['first_stations'] !== [];
        }
        if ($borrowed && $desk['requires_unit_label']) {
            $desk['can_launch'] = false;
        }
        $cards = DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->where('c.work_order_id', $order->id)->orderBy('c.ordinal')
            ->get(['c.*', 'u.psn', 'u.serial_no', 'u.packed_at', 'u.pallet_id', 'u.status as serial_status']);
        $preferredUnit = $request->filled('unit') ? $request->integer('unit') : ($desk['tasks'][0]['unit'] ?? null);
        $card = $preferredUnit !== null ? $cards->firstWhere('serial_unit_id', $preferredUnit) : $cards->first();
        abort_if($request->filled('unit') && ! $card, 404);
        $plan = Execution::plan($card?->release_id ?? $order->execution_release_id);
        $graph = Execution::hasGraph($plan);
        $routePreparations = $card && $card->release_id !== $order->execution_release_id
            ? app(WorkOrderPreparation::class)->forTraveler($card->release_id, $plan)
            : $desk['preparations'];
        $passes = $tasks = $tests = $quality = $reworks = $holds = $history = $components = collect();
        $stock = null;
        $retestOperations = [];
        $readySteps = $card ? Execution::readySteps($card, $plan) : [];
        $current = $readySteps[0] ?? null;
        $progress = ['materials' => [], 'material_shortages' => [], 'blockers' => []];
        $package = null;
        $unitLabel = null;
        $assignments = app(StationAssignments::class);
        $qualified = StationQualifications::forStations($actor, $stations->where('is_active', true), shiftSupport: $isOperatorPage);
        $permits = $stations->filter(fn ($station) => $qualified($station->id))
            ->map(fn ($station) => ['workstation_id' => $station->id, 'approved_by' => $qualified($station->id, true)]);
        $crafts = StationCrafts::forUser($actor, $stations);
        $stationAssignments = collect($plan['steps'])->mapWithKeys(function ($step) use ($card, $assignments, $stations, $qualified, $graph, $selectedStation, $crafts) {
            $ids = StationAssignments::stationIds($step);
            $capability = $step['capability_id'] ?? null;
            $choices = array_values(array_filter($ids, fn ($id) => $stations->get($id)?->is_active
                && (! $graph || $selectedStation === null || $selectedStation === $id)
                && $qualified($id, $step['critical'], $capability)
                && StationCrafts::allows($crafts, $step, $id)));
            $actual = $card ? $assignments->actual($card, $step) : null;

            return [$step['number'] => ['actual' => $actual, 'choices' => $choices, 'operable' => $actual !== null
                && $qualified($actual, $step['critical'], $capability) && StationCrafts::allows($crafts, $step, $actual),
                'qualified' => $actual !== null && $qualified($actual, false, $capability),
                'critical_qualified' => $actual !== null && $qualified($actual, true, $capability)]];
        })->all();
        $firstTask = collect($desk['tasks'])->firstWhere('unit', $card?->serial_unit_id);
        if ($graph && $card) {
            $target = $request->query('node', $firstTask['node'] ?? '');
            $selectedStep = is_string($target) && preg_match('/^m-(\d+)$/D', $target, $match) ? (int) $match[1] : null;
            $current = $this->currentOperation($readySteps, $stationAssignments, $selectedStation, $selectedStep);
        }
        $stationReturn = null;
        if ($card) {
            $passes = DB::table('execution_passes as p')->leftJoin('users as a', 'a.id', '=', 'p.started_by')
                ->leftJoin('users as f', 'f.id', '=', 'p.finished_by')->where('p.card_id', $card->id)->orderBy('p.id')
                ->get(['p.*', 'a.name as starter', 'f.name as finisher'])->map(function ($p) {
                    $p->checks = json_decode($p->checks ?? '[]', true);
                    $p->production_record = json_decode($p->production_record ?? '{}', true);

                    return $this->dates($p, ['started_at', 'finished_at', 'invalidated_at']);
                });
            $tasks = DB::table('execution_route_tasks as t')->join('users as u', 'u.id', '=', 't.performed_by')
                ->join('workstations as w', 'w.id', '=', 't.workstation_id')->where('t.card_id', $card->id)->orderBy('t.id')
                ->get(['t.*', 'u.name as person', 'w.name as station_name'])->map(fn ($t) => $this->dates($t, ['performed_at']));
            $tests = DB::table('execution_tests as t')->join('unit_step_history as h', 'h.id', '=', 't.history_id')
                ->leftJoin('execution_test_reports as report', 'report.history_id', '=', 'h.id')
                ->leftJoin('users as confirmed', 'confirmed.id', '=', 'report.attached_by')
                ->join('users as u', 'u.id', '=', 'h.operator_id')->leftJoin('workstations as w', 'w.id', '=', 'h.workstation_id')
                ->where('t.card_id', $card->id)->orderBy('t.id')->get(['t.id', 't.step_no', 't.cycle', 't.run_key', 't.source', 't.verdict',
                    't.evidence_sha256', 't.reason', 'h.parameters', 'h.processed_at', 'h.result as original_verdict',
                    'u.name as person', 'w.name as station_name', 'report.id as report_id', 'report.intake', 'report.attached_at', 'confirmed.name as attached_by'])
                ->map(function ($t) {
                    $p = json_decode($t->parameters ?? '{}', true);
                    $t->measurements = $p['steps'] ?? [];
                    $t->ended_at = $p['ended_at'] ?? null;
                    $t->original_verdict_declared = $p['verdict_declared'] ?? true;
                    unset($t->parameters);

                    return $this->dates($t, ['processed_at', 'attached_at']);
                });
            $quality = DB::table('execution_ipqc as q')->join('users as u', 'u.id', '=', 'q.inspector_id')->where('q.card_id', $card->id)->orderBy('q.id')
                ->get(['q.*', 'u.name as person'])->map(fn ($row) => $this->dates($row, ['created_at']));
            $reworks = DB::table('execution_reworks')->where('card_id', $card->id)->orderBy('id')->get()
                ->map(fn ($row) => $this->dates($row, ['created_at', 'claimed_at', 'repaired_at', 'closed_at']));
            $holds = DB::table('execution_holds')->where('batch_id', $card->batch_id)->where(fn ($q) => $q->whereNull('card_id')->orWhere('card_id', $card->id))
                ->orderBy('id')->get()->map(fn ($row) => $this->dates($row, ['created_at', 'cleared_at']));
            $unit = SerialUnit::findOrFail($card->serial_unit_id);
            $package = app(FinishedGoodsService::class)->packageStatus($unit);
            $unitLabel = app(UnitLabelService::class)->forTraveler(
                $unit, $card, $plan, $current, $actor, $selectedStation, shiftSupport: $isOperatorPage,
            );
            if ($current) {
                $production = app(UnitProductionService::class);
                $stepMaterials = app(StepMaterials::class);
                $inventory = $stepMaterials->forOrder($order);
                $progress = ['materials' => $production->materialProgress($unit, $plan, $current['number'], $inventory),
                    'material_shortages' => $stepMaterials->shortages($plan, $current['number'], $inventory, $card->id),
                    'blockers' => $production->completionBlockers($unit, $card, $plan, $current, $inventory)];
                $sequence = app(StationActionSequence::class);
                $record = $sequence->record($card, $current);
                $progress['actions'] = $sequence->progress($unit, $card, $current, $progress['materials'], $record);
                $progress['manual_actions'] = $sequence->manualGroup($progress['actions']);
                $progress['preassembly_installed'] = ! empty($record['stock_feeders']);
                if (ProcessInspectionService::sheets(StationActionSequence::actions($current)) !== []) {
                    $progress['inspection'] = app(ProcessInspectionService::class)->getSheetState($card, $current['number'],
                        Execution::stepCycle($card, $current['number']));
                }
                if (isset($record['pending_final_sn'])) {
                    $progress['pending_final_sn'] = $record['pending_final_sn'];
                }
                if (($claim = $assignments->record($card, $current)) && ! $claim->released_at && ! Execution::openRework($card)
                    && ((int) $claim->claimed_by === $actor->id || Execution::can($actor, Execution::SUPERVISE))) {
                    $stationReturn = ['blocker' => $assignments->returnBlocker($unit, $card, $current, $claim)];
                }
            }
            if ($graph && ($repair = $reworks->firstWhere('closed_at', null))) {
                $progress['rework_materials'] = app(UnitProductionService::class)->materialProgress($unit, $plan, $repair->target_step);
                if ($repair->status === 'awaiting_retest' && empty($unit->extra_data['hold'])
                    && ! $holds->contains(fn ($hold) => ! $hold->cleared_at && $hold->kind !== 'test'
                        && (int) $hold->id !== (int) $repair->inspection_hold_id
                        && ! ($repair->inspection_hold_id && (int) $hold->card_id === (int) $card->id
                            && $hold->kind === ProcessInspectionService::HOLD_KIND && $hold->step_no === $repair->test_step))) {
                    $retestOperations = array_column(array_filter(Execution::unitSteps($plan),
                        fn ($step) => Execution::allowsRetestStep($plan, $repair, $step['number'])), 'number');
                }
            }
            $history = $unit->history()->with('operator:id,name', 'workstation:id,name')->get(['id', 'operator_id', 'workstation_id', 'parameters', 'processed_at', 'result', 'notes']);
            $components = $unit->components()->with('material:id,code,name', 'boundBy:id,name')
                ->leftJoin('batch_steps as bs', 'bs.id', '=', 'serial_unit_components.batch_step_id')
                ->get(['serial_unit_components.*', 'bs.step_number as bound_step']);
            $stored = DB::table('execution_stock_units as s')->join('receiving_locations as l', 'l.id', '=', 's.location_id')
                ->join('stock_documents as d', 'd.id', '=', 's.stock_document_id')->leftJoin('users as u', 'u.id', '=', 'd.posted_by_id')
                ->where('s.card_id', $card->id)->first(['l.code as location', 'd.document_no', 'd.status', 'd.posted_at', 'u.name as person']);
            $stock = $stored ? $this->dates($stored, ['posted_at']) : null;
            $card->fqc_person = $card->fqc_by ? User::whereKey($card->fqc_by)->value('name') : null;
            $card->fqc_checks = json_decode($card->fqc_results ?? '[]', true);
            $card->pallet = $package['pallet'];
            $this->dates($card, ['completed_at', 'fqc_at', 'packed_at']);
        }
        $handoff = app(MaterialHandoffService::class);
        $materials = DB::table('execution_transfers as t')->join('material_lots as l', 'l.id', '=', 't.material_lot_id')
            ->join('stock_documents as d', 'd.id', '=', 't.stock_document_id')
            ->join('materials as m', 'm.id', '=', 'l.material_id')->leftJoin('users as w', 'w.id', '=', 't.issued_by')->leftJoin('users as p', 'p.id', '=', 't.signed_by')
            ->leftJoin('purchase_receipts as r', 'r.inspection_id', '=', 'l.inspection_id')->leftJoin('purchase_order_lines as po', 'po.id', '=', 'r.purchase_order_line_id')
            ->leftJoin('inspections as i', 'i.id', '=', 'r.inspection_id')->where('t.work_order_id', $order->id)->orderBy('t.id')
            ->get(['t.reference', 't.quantity', 't.received_qty', 't.supplemented_qty', 't.written_off_qty', 't.returned_qty', 't.created_at', 't.signed_at',
                'd.status as document_state', 'l.lot_number', 'm.code', 'm.name', 'w.name as warehouse', 't.issued_source',
                'p.name as receiver', 'po.order_no', 'r.delivery_no', 'i.id as inspection_id', 'i.status as inspection_status'])
            ->map(function ($row) use ($handoff) {
                if ($row->warehouse === null && ($row->issued_source ?? 'mes') === 'erp') {
                    $row->warehouse = 'ERP 自动发料';
                }

                return [...(array) $this->dates($row, ['created_at', 'signed_at']), ...$handoff->transferQuantities($row)];
            });
        $release = DB::table('execution_releases')->where('id', $card?->release_id ?? $order->execution_release_id)->first();
        $shell = $request->routeIs('admin.*') ? 'admin' : 'operator';
        $base = $shell === 'admin' ? '/admin/work-orders/'.$order->id.'/traveler' : '/operator/work-order/'.$order->id.'/traveler';
        $isPreassemblyBranch = PreassemblyInventory::isBranchOrder($order->id);
        $hasPreassembly = $isPreassemblyBranch || collect($plan['steps'])->contains(fn ($step) => ! empty($step['traveler']['stock_feeders']));
        $handoff = app(OperatorHandoff::class);
        $pending = $handoff->context($request);
        $actualStation = $card && $current ? app(StationAssignments::class)->actual($card, $current) : null;
        $handoffStation = $isOperatorPage ? $handoff->station($actor, $request->integer('workstation') ?: $selectedStation ?: $actualStation ?: 0) : null;

        $destinations = $card && $package['state'] === 'sealed' && ! $stock
            ? ReceivingLocation::where('tenant_id', $actor->tenant_id)->where('is_active', true)->with('warehouse')->get()
                ->filter(fn ($location) => $location->warehouse?->is_active && $location->warehouse->acceptsProducts()) : collect();

        return Inertia::render('production/WorkOrderTraveler', [
            'handoffStation' => $handoffStation?->only('id', 'name'),
            'handoffTakeover' => $pending && $card && $pending['unit_id'] === (int) $card->serial_unit_id
                && $current && $pending['step'] === $current['number'] && $pending['station_id'] === $actualStation,
            'shiftSupportOnly' => $borrowed,
            'destination' => $destinations->count() === 1 ? $destinations->first()->code : null,
            'desk' => $desk, 'firstTask' => $firstTask,
            'canQuality' => ! $borrowed && Execution::can($actor, Execution::QUALITY),
            'qualityDispositionOffers' => ! $borrowed && $card ? QualityDispositionService::offers($card, $plan, $actor) : [],
            'canReceive' => ! $borrowed && Execution::can($actor, \App\Support\InspectionPermissions::RECEIVE),
            'shipment' => $card ? DB::table('execution_dispatch_units as d')->join('shipments as s', 's.id', '=', 'd.shipment_id')
                ->where('d.card_id', $card->id)->first(['s.shipment_no', 's.erp_reference', 's.status']) : null,
            'availableMaterials' => app(\App\Services\Execution\MaterialReadiness::class)->forPlan($plan, $actor),
            'shell' => $shell, 'base' => $base, 'line' => $order->line?->only('id', 'name', 'code'),
            'preassemblyUrl' => $hasPreassembly ? route('preassembly.index', ['work_order' => $order->id], false) : null,
            'preassemblyBranch' => $isPreassemblyBranch,
            'preassemblyBindings' => $card ? app(PreassemblyInventory::class)->unitBindings($card->id) : [],
            'order' => [...$order->only('id', 'order_no', 'planned_qty', 'produced_qty', 'status', 'customer_order_no'), 'product' => $order->productType?->name,
                'rehearsal' => (bool) ($order->extra_data['rehearsal'] ?? false), 'title' => $plan['route_title'] ?? ($order->process_snapshot['template_name'] ?? '工艺流转卡'),
                'released_by' => $release->released_by ? User::whereKey($release->released_by)->value('name') : null,
                'released_at' => Carbon::parse($release->created_at)->toIso8601String(),
                'drawings' => $order->frozenEngineeringDocuments(), 'reference_available' => Storage::disk('local')->exists(TravelerDownloads::referencePath($order->id))],
            'plan' => $plan, 'units' => $cards->map(fn ($c) => ['id' => $c->serial_unit_id, 'label' => $c->serial_no ?? $c->psn, 'psn' => $c->psn]),
            'unit' => $card, 'unitLabel' => $unitLabel, 'current' => $current, 'progress' => $progress, 'package' => $package,
            'readyOperations' => array_column($readySteps, 'number'),
            'retestOperations' => $retestOperations,
            'operationCycles' => $card && $graph ? Execution::operationCycles($card) : [],
            'selectedOperationStation' => $graph ? $selectedStation : null,
            'inspectionOperation' => $graph ? (RouteRequirements::inspectionStep($plan)['number'] ?? null) : null,
            'routePreparations' => $routePreparations,
            'testReports' => ! $borrowed && $card && $current && (! $graph || $selectedStation === null || $selectedStation === $actualStation)
                ? app(TestReportService::class)->traveler($card, $current, $actor) : null,
            'substitutes' => $card && $current && Execution::can($actor, Execution::OPERATE)
                ? app(SubstituteApprovals::class)->list($order, $card->release_id)->where('step_no', $current['number'])->values() : [],
            'orderBlocker' => Execution::orderBlocker($order), 'passes' => $passes, 'tasks' => $tasks, 'tests' => $tests, 'quality' => $quality,
            'stationAssignments' => $stationAssignments, 'stationOptions' => $stations, 'stationReturn' => $stationReturn,
            'productionTime' => $card && $current
                ? app(ProductionTimeService::class)->status($card, $current['number'], $actor) : null,
            'holds' => $holds, 'reworks' => $reworks, 'history' => $history, 'components' => $components, 'stock' => $stock, 'materials' => $materials,
            'canSimulateTest' => ! $borrowed && $card && Execution::can($actor, Execution::DEVICE) && \App\Services\Execution\LocalTrainingTester::enabledFor($unit),
            'canInspect' => $actor->can('viewAny', \App\Models\Inspection::class),
            'canOperate' => Execution::can($actor, Execution::OPERATE), 'canSignFinal' => ! $borrowed && Execution::can($actor, Execution::FINAL),
            'canTestEvidence' => Execution::can($actor, Execution::QUALITY) || Execution::can($actor, Execution::FINAL),
            'stationPermits' => $permits->values(),
        ]);
    }

    private function currentOperation(array $ready, array $assignments, ?int $station, ?int $selected): ?array
    {
        $steps = collect($ready);
        if ($selected !== null && ($step = $steps->firstWhere('number', $selected))) {
            return $step;
        }

        return $steps->first(function ($step) use ($assignments, $station) {
            $assignment = $assignments[$step['number']];

            return $station === null || ($assignment['actual'] !== null
                ? $assignment['actual'] === $station
                : in_array($station, $assignment['choices'], true));
        });
    }

    public function reference(Request $request, WorkOrder $workOrder)
    {
        return app(TravelerDownloads::class)->reference($request->user(), $workOrder->id);
    }

    private function dates(object $row, array $keys): object
    {
        foreach ($keys as $key) {
            if ($row->$key !== null) {
                $row->$key = Carbon::parse($row->$key)->toIso8601String();
            }
        }

        return $row;
    }
}
