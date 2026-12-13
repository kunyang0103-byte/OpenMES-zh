<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Models\Line;
use App\Models\MaterialLot;
use App\Models\ProductRevision;
use App\Models\PurchaseReceipt;
use App\Models\SerialUnit;
use App\Models\Shipment;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\EngineeringChangeService;
use App\Services\Execution\ErpSnapshotStatus;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialHandoffService;
use App\Services\Execution\MaterialReadiness;
use App\Services\Execution\PreassemblyInventory;
use App\Services\Execution\ProductionDispatchQueue;
use App\Services\Execution\ReleaseService;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\SalesDispatchService;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\StationCrafts;
use App\Services\Execution\SubstituteApprovals;
use App\Services\Execution\WorkOrderPlanService;
use App\Services\Production\OperatorWorkspace;
use App\Services\Production\OperatorWorkstationSelection;
use App\Support\InspectionPermissions;
use App\Support\UnitSerialisation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ExecutionController extends Controller
{
    public function index(Request $request): Response|RedirectResponse
    {
        $actor = $request->user();
        $perms = collect([...Execution::GRANTS, InspectionPermissions::RECEIVE, InspectionPermissions::CLOSE_RECEIVING, InspectionPermissions::DISPOSITION,
            'create work orders', 'approve work order changes'])
            ->filter(fn ($p) => Execution::can($actor, $p))->values();
        abort_if($perms->isEmpty(), 403);
        $production = $request->query('area', 'production') === 'production' && $perms->contains(Execution::OPERATE);
        $orders = WorkOrder::where('tenant_id', $actor->tenant_id)->whereNotNull('execution_release_id');
        $orders = $production ? app(ShiftSupport::class)->constrainOrders($orders, $actor) : $orders->forUser($actor);
        $lineId = app(OperatorWorkstationSelection::class)->resolveLine($request, allowShiftSupport: $production);
        $borrowed = $lineId && (int) $request->session()->get('selected_shift_support_line_id') === $lineId;
        if ($borrowed) {
            $orders->where('line_id', $lineId);
        }
        $order = null;
        $unit = null;
        $searched = trim((string) $request->query('serial', ''));
        if (PreassemblyInventory::isStockCode($searched) && (PreassemblyInventory::canPlan($actor)
            || $perms->contains(Execution::OPERATE) || $perms->contains(Execution::QUALITY))) {
            return to_route('preassembly.index', ['code' => $searched]);
        }
        if ($searched !== '') {
            $unit = Execution::lookup($searched, $actor);
            if ($unit && $unit->tenant_id === $actor->tenant_id) {
                $order = (clone $orders)->find($unit->work_order_id);
            }
            if (! $order) {
                $unit = null;
            }
        } elseif ($orderNo = $request->query('order')) {
            $order = (clone $orders)->where('order_no', $orderNo)->first();
            if (! $order && $request->query('area') === 'setup') {
                $groups = DB::table('execution_order_groups')->where('tenant_key', $actor->tenant_id ?? 0)->where('reference', $orderNo);
                $order = (clone $orders)->whereIn('execution_order_group_id', $groups->select('id'))->orderBy('id')->first();
            }
        }
        $workspace = app(OperatorWorkspace::class);
        $profile = $workspace->profile($request, $actor);
        $areas = [
            'production' => '生产工单', 'materials' => '领退料', 'quality' => '质量与返工',
            'shipping' => '销售发运', 'inventory' => '成品库存', 'trace' => '追溯查询', 'setup' => '计划与授权',
        ];
        $grants = [
            'production' => [Execution::OPERATE, Execution::DEVICE, Execution::FINAL],
            'materials' => [InspectionPermissions::RECEIVE, Execution::OPERATE, Execution::MATERIAL_SIGN, Execution::ENGINEER, Execution::QUALITY],
            'quality' => [InspectionPermissions::RECEIVE, InspectionPermissions::CLOSE_RECEIVING, InspectionPermissions::DISPOSITION, Execution::ENGINEER, Execution::QUALITY, Execution::FINAL],
            'shipping' => [Execution::SHIP],
            'inventory' => [InspectionPermissions::RECEIVE],
            'setup' => ['create work orders', 'approve work order changes', Execution::SUPERVISE, Execution::ENGINEER, Execution::QUALITY],
        ];
        $availableAreas = array_filter($areas, fn ($key) => $key === 'trace' || $perms->intersect($grants[$key])->isNotEmpty(), ARRAY_FILTER_USE_KEY);
        $area = (string) $request->query('area', 'production');
        if (! isset($areas[$area])) {
            $area = 'production';
        }
        if ($area === 'shipping' && ! $perms->contains(Execution::SHIP) && $perms->contains(InspectionPermissions::RECEIVE)) {
            $area = 'inventory';
        }
        if ($order && ($area === 'production' || ($unit && ! in_array($area, ['materials', 'setup'], true)))) {
            $tab = match ($area) {
                'quality' => '质量与返工', 'shipping', 'inventory' => '物料与入库', 'trace' => '生产记录', default => '工艺流程',
            };
            $admin = $actor->hasRole('Admin') && \App\Support\ViewAs::current($request) !== \App\Support\ViewAs::OPERATOR;

            return redirect()->route($admin ? 'admin.work-orders.traveler' : 'operator.work-order.traveler',
                array_filter(['workOrder' => $order->id, 'unit' => $unit?->id, 'tab' => $tab,
                    'workstation' => $request->integer('workstation') ?: null]));
        }
        if ($area === 'production' && $profile && ! $borrowed && ! $request->filled('order') && $searched === '') {
            return redirect()->to($workspace->homeUrl($profile));
        }

        if (! isset($availableAreas[$area])) {
            return $profile ? redirect()->to($workspace->homeUrl($profile))
                : redirect()->route('operator.execution.index', ['area' => 'trace']);
        }
        $orderData = null;
        $planning = app(WorkOrderPlanService::class);
        $canPlan = $area === 'setup' && WorkOrderPlanService::canPlan($actor);
        if ($order) {
            $orderData = [...$order->only('id', 'order_no', 'status', 'planned_qty', 'produced_qty', 'customer_order_no'),
                'has_unlaunched' => $planning->launchCapacity($order) > 0,
                'revision_id' => $order->product_revision_id, 'product_type_id' => $order->product_type_id,
                'plan' => Execution::plan($order->execution_release_id),
                'available_materials' => $area === 'materials' ? app(MaterialReadiness::class)->forOrder($order, $actor) : null,
                'units' => DB::table('execution_cards as c')->join('serial_units as u', 'c.serial_unit_id', '=', 'u.id')->where('c.work_order_id', $order->id)
                    ->orderBy('c.ordinal')->get(['u.id', 'c.ordinal', 'u.psn', 'u.serial_no', 'u.status', 'c.fqc_at']),
                'transfers' => $area === 'materials' ? $this->transfers($order, $perms->contains(InspectionPermissions::RECEIVE)) : [],
                'substitutes' => $area === 'materials' ? app(SubstituteApprovals::class)->list($order, $order->execution_release_id,
                    $perms->intersect([Execution::ENGINEER, Execution::QUALITY])->isNotEmpty()) : [],
                'substitute_dispatch_options' => $area === 'materials' && $perms->contains(InspectionPermissions::RECEIVE)
                    ? app(SubstituteApprovals::class)->dispatchOptions($order) : [],
                'extra' => DB::table('execution_extra_requests')->where('work_order_id', $order->id)->orderByDesc('id')->get()];
        }
        $planningLines = $canPlan ? $planning->availableLines($actor)->orderBy('name')->get(['id', 'name']) : new \Illuminate\Database\Eloquent\Collection;
        $manage = $area === 'setup' && $perms->intersect([Execution::ENGINEER, Execution::QUALITY, Execution::SUPERVISE])->isNotEmpty();
        $revisionRows = $area !== 'setup' ? [] : ProductRevision::whereHas('productType', fn ($q) => $q->where('tenant_id', $actor->tenant_id))
            ->whereIn('id', ReleaseService::managedRevisionIds())
            ->with('productType:id,code,name', 'processTemplate.steps.workstation')->get()->map(function ($r) use ($actor) {
                $rule = DB::table('execution_recipes')->where('product_revision_id', $r->id)->first();
                $designed = RouteDesignService::latest($r->id);
                $label = $r->productType->code.' / '.$r->revision_code.($designed?->source === 'trial' ? ' · 试制' : '');

                return ['id' => $r->id, 'released' => $r->isReleased(), 'product_id' => $r->product_type_id, 'label' => $label, 'designed' => (bool) $designed,
                    'steps' => $r->processTemplate?->steps->map(fn ($s) => ['number' => $s->step_number, 'name' => $s->name, 'station' => $s->workstation?->name])->values() ?? [],
                    'rules' => $rule ? json_decode($rule->rules, true) : [], 'fqc' => $rule ? json_decode($rule->fqc_checks, true) : [],
                    'approved' => (bool) ($designed || $rule?->quality_by),
                    'approval' => ! $designed && $rule && ! $rule->quality_by && (int) $rule->configured_by !== $actor->id
                        ? ReleaseService::approvalFingerprint($rule) : null];
            });
        $stations = ! $manage ? [] : Workstation::active()->whereHas('line', fn ($q) => $q->where('tenant_id', $actor->tenant_id)->where('is_active', true))
            ->orderBy('code')->get(['id', 'line_id', 'code', 'name']);
        $qualifications = collect();
        if ($manage) {
            $qualifications = DB::table('execution_qualifications as q')->join('users as u', 'u.id', '=', 'q.user_id')
                ->join('workstations as w', 'w.id', '=', 'q.workstation_id')->join('lines as l', 'l.id', '=', 'w.line_id')
                ->where('u.tenant_id', $actor->tenant_id)->where('l.tenant_id', $actor->tenant_id)
                ->latest('q.id')->limit(300)->get(['q.id', 'u.username', 'w.name', 'q.valid_until', 'q.approved_by', 'q.assigned_by', 'q.user_id']);
            $craftGrants = StationCrafts::assigned($actor, $qualifications->pluck('id'));
            $qualifications->each(fn ($row) => $row->crafts = $craftGrants->get($row->id, collect())->map(fn ($craft) => [
                'id' => $craft->id, 'name' => $craft->name,
            ]));
        }
        $exceptionFilter = mb_substr(trim((string) $request->query('delivery', '')), 0, 100);
        $receipts = $area !== 'quality' ? collect() : PurchaseReceipt::where('tenant_id', $actor->tenant_id)->whereHas('inspection', fn ($q) => $q->whereIn('status', ['fail', 'conditional_pass']))
            ->with('inspection:id,lot_number,status,disposition')
            ->when($exceptionFilter !== '', fn ($q) => $q->where(fn ($w) => $w->where('delivery_no', $exceptionFilter)->orWhereHas('inspection', fn ($i) => $i->where('lot_number', $exceptionFilter))))
            ->latest('id')->when($exceptionFilter === '', fn ($q) => $q->limit(100))->get();
        $qualityQueue = $area === 'quality' && $perms->intersect([Execution::QUALITY, Execution::FINAL])->isNotEmpty()
            ? app(ProductionDispatchQueue::class)->forOrders((clone $orders)->whereNotIn('status', [WorkOrder::STATUS_CANCELLED, WorkOrder::STATUS_REJECTED])
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('execution_cards as c')
                    ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')->whereColumn('c.work_order_id', 'work_orders.id')
                    ->whereNotIn('u.status', SerialUnit::TERMINAL_STATUSES)
                    ->where(fn ($q) => $q->where('work_orders.status', '!=', WorkOrder::STATUS_DONE)
                        ->orWhereNull('c.fqc_at')->orWhere('u.status', SerialUnit::STATUS_BLOCKED)))->byPriority()->get(), $actor, qualityOnly: true) : null;
        $term = trim((string) $request->query('trace', ''));
        $traceUnits = [];
        $traceLots = [];
        if ($term !== '' && mb_strlen($term) <= 120) {
            $lots = \App\Models\MaterialLot::where('tenant_id', $actor->tenant_id)->where(fn ($q) => $q->where('lot_number', $term)
                ->orWhere('supplier_lot_no', $term)->orWhere('supplier_reference', $term)->orWhere('extra_data->parent_lot', $term));
            $traceLots = (clone $lots)->get(['id', 'lot_number', 'supplier_reference', 'status', 'quantity_received']);
            $traceUnits = DB::table('serial_unit_components as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
                ->join('work_orders as o', 'o.id', '=', 'u.work_order_id')->whereIn('o.id', (clone $orders)->select('id'))
                ->where(fn ($q) => $q->where('c.identifier', $term)->orWhereIn('c.material_lot_id', (clone $lots)->select('id')))
                ->orderBy('c.id')->get(['o.order_no', 'u.serial_no', 'u.psn', 'c.identifier', 'c.bound_at', 'c.unbound_at', 'c.unbind_reason']);
        }

        return Inertia::render('operator/execution/Workbench', [
            'erpWarning' => match ($area) {
                'setup' => app(ErpSnapshotStatus::class)->warning($actor->tenant_id, 'bom'),
                'shipping' => app(ErpSnapshotStatus::class)->warning($actor->tenant_id, 'sales'),
                default => null,
            },
            'exceptionFilter' => $exceptionFilter,
            'traceTerm' => $term, 'traceUnits' => $traceUnits, 'traceLots' => $traceLots,
            'line' => $lineId ? Line::find($lineId)?->only('id', 'name') : null,
            'handoffStation' => $lineId ? app(\App\Services\Execution\OperatorHandoff::class)->station($actor,
                $request->integer('workstation') ?: (int) $request->session()->get('selected_workstation_id'))?->only('id', 'name') : null,
            'samplingPlans' => $area === 'setup' && $perms->contains(Execution::QUALITY) ? \App\Models\InspectionPlan::active()->published()->whereNotNull('material_id')
                ->whereHas('material', fn ($q) => $q->where('tenant_id', $actor->tenant_id))->with('material:id,code')->get(['id', 'material_id', 'name', 'version']) : [],
            'sampleStats' => $area === 'quality' && $perms->contains(Execution::QUALITY) ? DB::table('receiving_samples as s')->join('purchase_receipts as r', 'r.inspection_id', '=', 's.inspection_id')
                ->where('r.tenant_id', $actor->tenant_id)->whereNotNull('s.recorded_at')->groupBy('r.supplier_code')
                ->selectRaw('r.supplier_code, sum(s.sampled_qty) as inspected, sum(s.defective_qty) as defective')->get() : [],
            'defectStats' => $area === 'quality' && $perms->contains(Execution::QUALITY) ? DB::table('receiving_samples as s')->join('purchase_receipts as r', 'r.inspection_id', '=', 's.inspection_id')
                ->where('r.tenant_id', $actor->tenant_id)->whereNotNull('s.defect_category')->where('s.defective_qty', '>', 0)->groupBy('s.defect_category')->selectRaw('s.defect_category, sum(s.defective_qty) as defective')
                ->orderByDesc('defective')->limit(10)->get() : [],
            'permissions' => $perms, 'today' => today()->toDateString(), 'order' => $orderData, 'searched' => $searched, 'area' => $area,
            'availableAreas' => $availableAreas, 'requestedOrder' => $request->query('order'),
            'areaLabel' => collect($profile['tabs'] ?? $workspace->staffTabs($actor))->firstWhere('area', $area)['label'] ?? $areas[$area],
            'qualityQueue' => $qualityQueue,
            'orders' => (clone $orders)->latest('id')->limit(120)->get(['id', 'order_no', 'status']),
            'canPlan' => $canPlan,
            'engineeringChange' => $order && $area === 'setup' && $perms->intersect([Execution::ENGINEER, Execution::QUALITY, 'approve work order changes'])->isNotEmpty()
                ? app(EngineeringChangeService::class)->workbench($order, $request->integer('engineering_change') ?: null) : null,
            'planning' => $order && $area === 'setup' ? $this->planning($order, $orders, $planning) : null,
            'revisions' => $revisionRows, 'stations' => $stations,
            'lines' => $planningLines,
            'planningOptions' => $canPlan ? $planning->options($actor, $planningLines) : [],
            'people' => $manage ? User::where('tenant_id', $actor->tenant_id)->where('account_type', '!=', 'workstation')->orderBy('name')->get(['id', 'username', 'name']) : [],
            'qualifications' => $qualifications,
            'crafts' => $manage && $perms->contains(Execution::SUPERVISE) ? StationCrafts::options($actor) : [],
            'exceptions' => $area === 'quality' && $perms->intersect([Execution::ENGINEER, InspectionPermissions::DISPOSITION, InspectionPermissions::CLOSE_RECEIVING, InspectionPermissions::RECEIVE])->isNotEmpty()
                ? $receipts->map(fn ($r) => ['id' => $r->id, 'delivery' => $r->delivery_no.'/'.$r->delivery_line_no, 'lot' => $r->inspection->lot_number,
                    'qty' => $r->received_qty, 'supplier_lots' => $r->supplier_lots ?? [], 'resolution' => $r->resolution(), 'ready' => $r->canPutAway(), 'put_away' => (bool) $r->put_away_at,
                    'disposition' => $r->inspection->disposition, 'returned' => DB::table('receiving_supplier_returns')->where('purchase_receipt_id', $r->id)->sum('quantity')]) : [],
            'shipmentNumber' => $area === 'shipping' && $perms->contains(Execution::SHIP) ? SalesDispatchService::newShipmentNumber() : null,
            'canDispatch' => $area === 'shipping' && $perms->contains(Execution::SHIP)
                && ($actor->hasAnyRole(['Admin', 'Supervisor']) || $actor->lines()->where('lines.is_active', true)->exists()),
            'operations' => $order && $area === 'materials' ? ['issue' => 'FL-'.Str::ulid(), 'return' => 'TL-'.Str::ulid(),
                'supplement' => 'BQ-'.Str::ulid(), 'write_off' => 'HX-'.Str::ulid()] : [],
            'stockedUnits' => $area === 'inventory' ? $this->stockedUnits($orders, $request) : null,
            'shipments' => $area === 'shipping' && $perms->contains(Execution::SHIP) ? Shipment::where('tenant_id', $actor->tenant_id)
                ->whereIn('id', DB::table('execution_dispatch_units as ds')->join('execution_cards as dc', 'dc.id', '=', 'ds.card_id')
                    ->whereIn('dc.work_order_id', (clone $orders)->select('id'))->select('ds.shipment_id'))
                ->latest('id')->limit(50)->get(['id', 'shipment_no', 'status', 'erp_reference']) : [],
        ]);
    }

    private function planning(WorkOrder $order, $orders, WorkOrderPlanService $planning): array
    {
        $group = $order->execution_order_group_id
            ? DB::table('execution_order_groups')->find($order->execution_order_group_id, ['reference', 'warning']) : null;
        $siblings = $group ? (clone $orders)->where('execution_order_group_id', $order->execution_order_group_id)
            ->with('line:id,name')->orderBy('id')->get(['id', 'order_no', 'line_id', 'status', 'planned_qty', 'produced_qty']) : collect([$order]);

        return [
            'reference' => $group?->reference,
            'warning' => $group?->warning,
            'orders' => $siblings->map(fn ($sibling) => [...$sibling->only('id', 'order_no', 'status', 'planned_qty', 'produced_qty'), 'line' => $sibling->line?->name]),
            'target' => $siblings->whereNotIn('status', [WorkOrder::STATUS_CANCELLED, WorkOrder::STATUS_REJECTED])->sum('planned_qty'),
            'produced' => $siblings->sum('produced_qty'),
            'launched' => $planning->launchedSlots($order),
            'requestKey' => (string) Str::ulid(),
            'revision' => $order->productRevision?->revision_code,
            'adjustments' => DB::table('execution_plan_adjustments')->where('work_order_id', $order->id)->latest('id')
                ->get(['prior_target', 'new_target', 'launched_slots', 'cancel_remaining', 'reason', 'created_at']),
            'decisions' => $planning->decisions($order)->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
                ->leftJoin('execution_cards as n', 'n.id', '=', 'd.replacement_card_id')->leftJoin('serial_units as v', 'v.id', '=', 'n.serial_unit_id')
                ->orderBy('d.id')->get(['d.id', 'd.approval_reference', 'd.approved_by_name', 'd.approved_on', 'd.replacement_requested_at',
                    'u.serial_no', 'u.psn', 'v.serial_no as replacement_sn', 'v.psn as replacement_psn']),
        ];
    }

    public function salesLines(Request $request, WorkOrderPlanService $planning): JsonResponse
    {
        $actor = $request->user();
        abort_unless(WorkOrderPlanService::canPlan($actor), 403);
        $data = $request->validate(['order_no' => 'required|string|max:80', 'revision_id' => 'nullable|integer|min:1']);
        $revisionId = $data['revision_id'] ?? null;
        if ($revisionId) {
            ProductRevision::whereHas('productType', fn ($query) => $query->where('tenant_id', $actor->tenant_id))->findOrFail($revisionId);
        }
        $revisions = $revisionId ? ProductRevision::whereKey($revisionId) : $planning->revisions($actor);
        $sales = DB::table('execution_sales_lines as s')
            ->joinSub($revisions->select('id', 'product_type_id', 'revision_code'), 'r', fn ($join) => $join
                ->on('r.product_type_id', '=', 's.product_type_id')->on('r.revision_code', '=', 's.revision'))
            ->where('s.tenant_key', $actor->tenant_id ?? 0)->where('s.order_no', $data['order_no'])->where('s.active', true)
            ->orderBy('s.line_no')->get(['s.*', 'r.id as revision_id']);

        return response()->json($sales->map(fn ($line) => ['id' => $line->id, 'order_no' => $line->order_no,
            'line_no' => $line->line_no, 'remaining' => $planning->salesRemaining($line),
            ...($revisionId ? [] : ['revision_id' => $line->revision_id])]));
    }

    private function transfers(WorkOrder $order, bool $warehouse)
    {
        $rows = DB::table('execution_transfers as t')->join('material_lots as l', 'l.id', '=', 't.material_lot_id')
            ->join('stock_documents as d', 'd.id', '=', 't.stock_document_id')
            ->where('t.work_order_id', $order->id)->latest('t.id')
            ->get(['t.id', 't.release_id', 't.substitute_approval_id', 't.actual_revision', 't.material_lot_id', 't.issued_by', 't.reference', 'l.lot_number', 'l.status as lot_state', 'd.status as document_state',
                't.voucher_line_id', 't.replacement_case_id',
                't.quantity', 't.received_qty', 't.supplemented_qty', 't.written_off_qty', 't.returned_qty', 't.signed_at']);
        $adjustments = DB::table('execution_transfer_adjustments as a')->join('users as u', 'u.id', '=', 'a.recorded_by')
            ->whereIn('transfer_id', $rows->pluck('id'))->orderBy('a.id')->get(['a.transfer_id', 'a.kind', 'a.quantity', 'a.reference', 'a.reason', 'a.created_at', 'u.name as person'])
            ->groupBy('transfer_id');
        $materials = app(MaterialHandoffService::class);
        $posted = $rows->where('document_state', StockDocument::STATUS_POSTED)->whereNotNull('signed_at');
        $lots = $warehouse ? MaterialLot::whereIn('id', $posted->pluck('material_lot_id')->unique())->get()->keyBy('id') : collect();
        $inventory = $lots->isNotEmpty() ? app(\App\Services\Execution\StepMaterials::class)->forOrder($order) : null;
        foreach ($rows as $row) {
            foreach ($materials->transferQuantities($row) as $key => $value) {
                $row->$key = $value;
            }
            $row->adjustments = $adjustments->get($row->id, collect());
            $lot = $lots->get($row->material_lot_id);
            $row->returnable = $row->document_state === StockDocument::STATUS_POSTED && $lot ? $materials->returnable($order, $lot, $row, $inventory) : 0;
        }

        return $rows;
    }

    private function stockedUnits($orders, Request $request)
    {
        $term = mb_substr(trim((string) $request->query('stock', '')), 0, 100);

        return DB::table('execution_stock_units as f')->join('execution_cards as c', 'c.id', '=', 'f.card_id')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')->join('work_orders as o', 'o.id', '=', 'c.work_order_id')
            ->join('stock_documents as d', 'd.id', '=', 'f.stock_document_id')->join('receiving_locations as l', 'l.id', '=', 'f.location_id')
            ->whereIn('o.id', (clone $orders)->select('id'))->where('d.status', StockDocument::STATUS_POSTED)
            ->whereNotIn('u.status', SerialUnit::TERMINAL_STATUSES)
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('u.serial_no', $term)->orWhere('l.code', $term)->orWhere('o.order_no', $term)))
            ->select(['u.id', 'u.serial_no', 'u.status', 'o.id as order_id', 'o.order_no', 'l.code as location', 'd.document_no'])
            ->orderByDesc('d.posted_at')->orderByDesc('u.id')->paginate(25)->withQueryString();
    }

    public function dispatchScan(Request $request, SalesDispatchService $service): JsonResponse
    {
        $input = $request->validate(['barcode' => 'required|string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH, 'sales_order' => 'nullable|string|max:80']);

        return response()->json($service->scanPackage($input['barcode'], $request->user(), $input['sales_order'] ?? null));
    }

    public function evidence(Request $request, int $test)
    {
        $actor = $request->user();
        abort_unless(Execution::can($actor, Execution::QUALITY) || Execution::can($actor, Execution::FINAL), 403);
        $r = DB::table('execution_tests as t')->join('execution_cards as c', 'c.id', '=', 't.card_id')->where('t.id', $test)
            ->whereNotNull('t.evidence_path')->firstOrFail(['t.evidence_path', 'c.work_order_id']);
        Execution::order($r->work_order_id, $actor, false);

        return Storage::disk('local')->download($r->evidence_path);
    }
}
