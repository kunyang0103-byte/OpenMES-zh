<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Models\Line;
use App\Models\ProductRevision;
use App\Models\PurchaseReceipt;
use App\Models\Shipment;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Production\OperatorWorkstationSelection;
use App\Services\Production\OperatorWorkspace;
use App\Support\InspectionPermissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class ExecutionController extends Controller
{
    public function index(Request $request): Response|RedirectResponse
    {
        $actor = $request->user();
        $perms = collect([...Execution::GRANTS, InspectionPermissions::RECEIVE, InspectionPermissions::CLOSE_RECEIVING, InspectionPermissions::DISPOSITION, 'create work orders'])
            ->filter(fn ($p) => Execution::can($actor, $p))->values();
        abort_if($perms->isEmpty(), 403);
        $orders = WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor)->whereNotNull('execution_release_id');
        $order = null;
        $unit = null;
        $searched = trim((string) $request->query('serial', ''));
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
        }
        $workspace = app(OperatorWorkspace::class);
        $profile = $workspace->profile($request, $actor);
        $areas = [
            'production' => '生产工单', 'materials' => '领退料', 'quality' => '质量与返工',
            'shipping' => '上架与发运', 'trace' => '追溯查询', 'setup' => '计划与授权',
        ];
        $grants = [
            'production' => [Execution::OPERATE, Execution::DEVICE, Execution::FINAL],
            'materials' => [InspectionPermissions::RECEIVE, Execution::OPERATE, Execution::ENGINEER, Execution::QUALITY],
            'quality' => [InspectionPermissions::RECEIVE, InspectionPermissions::CLOSE_RECEIVING, InspectionPermissions::DISPOSITION, Execution::ENGINEER, Execution::QUALITY],
            'shipping' => [InspectionPermissions::RECEIVE, Execution::SHIP],
            'setup' => ['create work orders', Execution::SUPERVISE, Execution::ENGINEER, Execution::QUALITY],
        ];
        $availableAreas = array_filter($areas, fn ($key) => $key === 'trace' || $perms->intersect($grants[$key])->isNotEmpty(), ARRAY_FILTER_USE_KEY);
        $area = (string) $request->query('area', 'production');
        if (! isset($areas[$area])) {
            $area = 'production';
        }
        if ($order && ($area === 'production' || ($unit && ! in_array($area, ['materials', 'setup'], true)))) {
            $tab = match ($area) {
                'quality' => '质量与返工', 'shipping' => '物料与入库', 'trace' => '生产记录', default => '工艺流程',
            };
            $admin = $actor->hasRole('Admin') && \App\Support\ViewAs::current($request) !== \App\Support\ViewAs::OPERATOR;
            return redirect()->route($admin ? 'admin.work-orders.traveler' : 'operator.work-order.traveler',
                array_filter(['workOrder' => $order->id, 'unit' => $unit?->id, 'tab' => $tab]));
        }
        if ($area === 'production' && $profile && ! $request->filled('order') && $searched === '') {
            return redirect()->to($workspace->homeUrl($profile));
        }

        if (! isset($availableAreas[$area])) {
            return $profile ? redirect()->to($workspace->homeUrl($profile))
                : redirect()->route('operator.execution.index', ['area' => 'trace']);
        }
        $orderData = null;
        if ($order) {
            $orderData = [...$order->only('id', 'order_no', 'status', 'planned_qty', 'produced_qty', 'customer_order_no'),
                'plan' => $orderPlan=Execution::plan($order->execution_release_id),
                'available_materials'=>app(\App\Services\Execution\MaterialReadiness::class)->forPlan($orderPlan,$actor),
                'units' => DB::table('execution_cards as c')->join('serial_units as u', 'c.serial_unit_id', '=', 'u.id')->where('c.work_order_id', $order->id)
                    ->orderBy('c.ordinal')->get(['u.id', 'c.ordinal', 'u.psn', 'u.serial_no', 'u.status', 'c.fqc_at']),
                'transfers' => DB::table('execution_transfers as t')->join('material_lots as l', 'l.id', '=', 't.material_lot_id')
                    ->where('t.work_order_id', $order->id)->latest('t.id')->get(['t.id', 't.reference', 'l.lot_number', 't.quantity', 't.returned_qty', 't.signed_at']),
                'extra' => DB::table('execution_extra_requests')->where('work_order_id', $order->id)->orderByDesc('id')->get()];
        }
        $manage = $area === 'setup' && $perms->intersect([Execution::ENGINEER, Execution::QUALITY, Execution::SUPERVISE])->isNotEmpty();
        $revisionRows = $area !== 'setup' ? [] : ProductRevision::whereHas('productType', fn ($q) => $q->where('tenant_id', $actor->tenant_id))
            ->whereIn('id', DB::table('execution_boms')->select('product_revision_id'))
            ->with('productType:id,code,name', 'processTemplate.steps.workstation')->get()->map(function ($r) {
                $rule = DB::table('execution_recipes')->where('product_revision_id', $r->id)->first();

                return ['id' => $r->id, 'product_id' => $r->product_type_id, 'label' => $r->productType->code.' / '.$r->revision_code,
                    'steps' => $r->processTemplate?->steps->map(fn ($s) => ['number' => $s->step_number, 'name' => $s->name, 'station' => $s->workstation?->name])->values() ?? [],
                    'rules' => $rule ? json_decode($rule->rules, true) : [], 'fqc' => $rule ? json_decode($rule->fqc_checks, true) : [],
                    'approved' => (bool) $rule?->quality_by];
            });
        $stations = ! $manage ? [] : Workstation::whereHas('line', fn ($q) => $q->where('tenant_id', $actor->tenant_id))->orderBy('code')->get(['id', 'line_id', 'code', 'name']);
        $lineId = app(OperatorWorkstationSelection::class)->resolveLine($request);
        $salesFilter = substr(trim((string) $request->query('sales_order', '')), 0, 80);
        $exceptionFilter = mb_substr(trim((string) $request->query('delivery', '')), 0, 100);
        $sales = DB::table('execution_sales_lines')->where('tenant_key', $actor->tenant_id ?? 0)->where('active', true)->orderByDesc('id');
        $receipts = $area !== 'quality' ? collect() : PurchaseReceipt::where('tenant_id', $actor->tenant_id)->whereHas('inspection', fn ($q) => $q->whereIn('status', ['fail', 'conditional_pass']))
            ->with('inspection:id,lot_number,status,disposition')
            ->when($exceptionFilter !== '', fn ($q) => $q->where(fn ($w) => $w->where('delivery_no', $exceptionFilter)->orWhereHas('inspection', fn ($i) => $i->where('lot_number', $exceptionFilter))))
            ->latest('id')->when($exceptionFilter === '', fn ($q) => $q->limit(100))->get();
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
            'salesFilter' => $salesFilter, 'exceptionFilter' => $exceptionFilter,
            'traceTerm' => $term, 'traceUnits' => $traceUnits, 'traceLots' => $traceLots,
            'line' => $lineId ? Line::find($lineId)?->only('id', 'name') : null,
            'samplingPlans' => $area === 'setup' && $perms->contains(Execution::QUALITY) ? \App\Models\InspectionPlan::active()->published()->whereNotNull('material_id')
                ->whereHas('material', fn ($q) => $q->where('tenant_id', $actor->tenant_id))->with('material:id,code')->get(['id', 'material_id', 'name', 'version']) : [],
            'sampleStats' => $area === 'quality' && $perms->contains(Execution::QUALITY) ? DB::table('receiving_samples as s')->join('purchase_receipts as r', 'r.inspection_id', '=', 's.inspection_id')
                ->where('r.tenant_id', $actor->tenant_id)->whereNotNull('s.recorded_at')->groupBy('r.supplier_code')
                ->selectRaw('r.supplier_code, sum(s.sampled_qty) as inspected, sum(s.defective_qty) as defective')->get() : [],
            'defectStats' => $area === 'quality' && $perms->contains(Execution::QUALITY) ? DB::table('receiving_samples as s')->join('purchase_receipts as r', 'r.inspection_id', '=', 's.inspection_id')
                ->where('r.tenant_id', $actor->tenant_id)->whereNotNull('s.defect_category')->where('s.defective_qty', '>', 0)->groupBy('s.defect_category')->selectRaw('s.defect_category, sum(s.defective_qty) as defective')
                ->orderByDesc('defective')->limit(10)->get() : [],
            'permissions' => $perms, 'order' => $orderData, 'searched' => $searched, 'area' => $area,
            'availableAreas' => $availableAreas, 'requestedOrder' => $request->query('order'),
            'areaLabel' => collect($profile['tabs'] ?? [])->firstWhere('area', $area)['label'] ?? $areas[$area],
            'orders' => (clone $orders)->latest('id')->limit(120)->get(['id', 'order_no', 'status']),
            'revisions' => $revisionRows, 'stations' => $stations,
            'lines' => Line::where('tenant_id', $actor->tenant_id)->where('is_active', true)->get(['id', 'name']),
            'people' => $manage ? User::where('tenant_id', $actor->tenant_id)->where('account_type', '!=', 'workstation')->orderBy('name')->get(['id', 'username', 'name']) : [],
            'qualifications' => $manage ? DB::table('execution_qualifications as q')->join('users as u', 'u.id', '=', 'q.user_id')
                ->join('workstations as w', 'w.id', '=', 'q.workstation_id')->where('u.tenant_id', $actor->tenant_id)
                ->latest('q.id')->limit(300)->get(['q.id', 'u.username', 'w.name', 'q.valid_until', 'q.approved_by']) : [],
            'exceptions' => $area === 'quality' && $perms->intersect([Execution::ENGINEER, InspectionPermissions::DISPOSITION, InspectionPermissions::CLOSE_RECEIVING, InspectionPermissions::RECEIVE])->isNotEmpty()
                ? $receipts->map(fn ($r) => ['id' => $r->id, 'delivery' => $r->delivery_no.'/'.$r->delivery_line_no, 'lot' => $r->inspection->lot_number,
                    'qty' => $r->received_qty, 'resolution' => $r->resolution(), 'ready' => $r->canPutAway(), 'put_away' => (bool) $r->put_away_at,
                    'disposition' => $r->inspection->disposition, 'returned' => DB::table('receiving_supplier_returns')->where('purchase_receipt_id', $r->id)->sum('quantity')]) : [],
            'sales' => $area === 'shipping' && $perms->contains(Execution::SHIP) ? $sales->when($salesFilter !== '', fn ($q) => $q->where('order_no', $salesFilter), fn ($q) => $q->limit(200))->get() : [],
            'shipments' => $area === 'shipping' && $perms->contains(Execution::SHIP) ? Shipment::where('tenant_id', $actor->tenant_id)->whereIn('id', DB::table('execution_dispatch_units')->select('shipment_id'))->latest('id')->limit(50)->get(['id', 'shipment_no', 'status', 'erp_reference']) : [],
        ]);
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
