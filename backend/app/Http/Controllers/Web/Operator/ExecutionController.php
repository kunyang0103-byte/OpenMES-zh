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
use App\Support\InspectionPermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class ExecutionController extends Controller
{
    public function index(Request $request): Response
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
        $state = null;
        $card = $unit ? DB::table('execution_cards')->where('serial_unit_id', $unit->id)->first() : null;
        if ($card && $order) {
            $plan = Execution::plan($card->release_id);
            $state = ['id' => $card->id, 'serial_id' => $unit->id, 'serial' => $unit->display_id, 'psn' => $unit->psn, 'sn' => $unit->serial_no, 'status' => $unit->status,
                'order' => $order->order_no, 'version' => $plan['version'], 'cycle' => $card->cycle, 'next' => Execution::nextStep($card, $plan),
                'plan' => $plan, 'steps' => DB::table('execution_passes')->where('card_id', $card->id)->orderBy('id')->get(),
                'holds' => Execution::holds($card)->orderBy('id')->get(), 'rework' => Execution::openRework($card),
                'reworks' => DB::table('execution_reworks')->where('card_id', $card->id)->orderBy('id')->get(),
                'inspections' => DB::table('execution_ipqc')->where('card_id', $card->id)->orderBy('id')->get(),
                'tests' => DB::table('execution_tests')->where('card_id', $card->id)->orderByDesc('id')
                    ->get(['id', 'step_no', 'cycle', 'run_key', 'verdict', 'source', 'reason', 'tested_at', 'evidence_sha256']),
                'components' => $unit->components()->with('material:id,code,name')->get(['id', 'material_id', 'identifier', 'quantity', 'bound_at', 'unbound_at', 'unbind_reason']),
                'history' => $unit->history()->with('operator:id,name', 'workstation:id,name')->get(['id', 'serial_unit_id', 'processed_at', 'operator_id', 'workstation_id', 'parameters', 'result', 'notes']),
                'stock_location' => DB::table('execution_stock_units as s')->join('receiving_locations as l', 'l.id', '=', 's.location_id')->where('s.card_id', $card->id)->value('l.code'),
                'shipment' => DB::table('execution_dispatch_units as d')->join('shipments as s', 's.id', '=', 'd.shipment_id')->where('d.card_id', $card->id)->first(['s.shipment_no', 's.erp_reference', 's.status']),
                'completed_at' => $card->completed_at, 'fqc_at' => $card->fqc_at, 'fqc_by' => $card->fqc_by, 'fqc_results' => $card->fqc_results,
                'stored' => DB::table('execution_stock_units')->where('card_id', $card->id)->exists()];
        }
        $orderData = null;
        if ($order) {
            $orderData = [...$order->only('id', 'order_no', 'status', 'planned_qty', 'produced_qty', 'customer_order_no'),
                'plan' => $orderPlan=Execution::plan($order->execution_release_id),
                'available_materials'=>app(\App\Services\Execution\MaterialReadiness::class)->forPlan($orderPlan,$actor),
                'units' => DB::table('execution_cards as c')->join('serial_units as u', 'c.serial_unit_id', '=', 'u.id')->where('c.work_order_id', $order->id)
                    ->orderBy('c.ordinal')->get(['c.ordinal', 'u.psn', 'u.serial_no', 'u.status', 'c.fqc_at']),
                'transfers' => DB::table('execution_transfers as t')->join('material_lots as l', 'l.id', '=', 't.material_lot_id')
                    ->where('t.work_order_id', $order->id)->latest('t.id')->get(['t.id', 't.reference', 'l.lot_number', 't.quantity', 't.returned_qty', 't.signed_at']),
                'extra' => DB::table('execution_extra_requests')->where('work_order_id', $order->id)->orderByDesc('id')->get()];
        }
        $manage = $perms->intersect([Execution::ENGINEER, Execution::QUALITY, Execution::SUPERVISE])->isNotEmpty();
        $revisionRows = ProductRevision::whereHas('productType', fn ($q) => $q->where('tenant_id', $actor->tenant_id))
            ->whereIn('id', DB::table('execution_boms')->select('product_revision_id'))
            ->with('productType:id,code,name', 'processTemplate.steps.workstation')->get()->map(function ($r) {
                $rule = DB::table('execution_recipes')->where('product_revision_id', $r->id)->first();

                return ['id' => $r->id, 'product_id' => $r->product_type_id, 'label' => $r->productType->code.' / '.$r->revision_code,
                    'steps' => $r->processTemplate?->steps->map(fn ($s) => ['number' => $s->step_number, 'name' => $s->name, 'station' => $s->workstation?->name])->values() ?? [],
                    'rules' => $rule ? json_decode($rule->rules, true) : [], 'fqc' => $rule ? json_decode($rule->fqc_checks, true) : [],
                    'approved' => (bool) $rule?->quality_by];
            });
        $stations = Workstation::whereHas('line', fn ($q) => $q->where('tenant_id', $actor->tenant_id))->orderBy('code')->get(['id', 'line_id', 'code', 'name']);
        $lineId = app(OperatorWorkstationSelection::class)->resolveLine($request);
        $salesFilter = substr(trim((string) $request->query('sales_order', '')), 0, 80);
        $exceptionFilter = mb_substr(trim((string) $request->query('delivery', '')), 0, 100);
        $sales = DB::table('execution_sales_lines')->where('tenant_key', $actor->tenant_id ?? 0)->where('active', true)->orderByDesc('id');
        $receipts = PurchaseReceipt::where('tenant_id', $actor->tenant_id)->whereHas('inspection', fn ($q) => $q->whereIn('status', ['fail', 'conditional_pass']))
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
            'samplingPlans' => $perms->contains(Execution::QUALITY) ? \App\Models\InspectionPlan::active()->published()->whereNotNull('material_id')
                ->whereHas('material', fn ($q) => $q->where('tenant_id', $actor->tenant_id))->with('material:id,code')->get(['id', 'material_id', 'name', 'version']) : [],
            'sampleStats' => $perms->contains(Execution::QUALITY) ? DB::table('receiving_samples as s')->join('purchase_receipts as r', 'r.inspection_id', '=', 's.inspection_id')
                ->where('r.tenant_id', $actor->tenant_id)->whereNotNull('s.recorded_at')->groupBy('r.supplier_code')
                ->selectRaw('r.supplier_code, sum(s.sampled_qty) as inspected, sum(s.defective_qty) as defective')->get() : [],
            'defectStats' => $perms->contains(Execution::QUALITY) ? DB::table('receiving_samples as s')->join('purchase_receipts as r', 'r.inspection_id', '=', 's.inspection_id')
                ->where('r.tenant_id', $actor->tenant_id)->whereNotNull('s.defect_category')->where('s.defective_qty', '>', 0)->groupBy('s.defect_category')->selectRaw('s.defect_category, sum(s.defective_qty) as defective')
                ->orderByDesc('defective')->limit(10)->get() : [],
            'permissions' => $perms, 'order' => $orderData, 'unit' => $state, 'searched' => $searched, 'area' => $request->query('area', 'production'),
            'orders' => (clone $orders)->latest('id')->limit(120)->get(['id', 'order_no', 'status']),
            'revisions' => $revisionRows, 'stations' => $stations,
            'lines' => Line::where('tenant_id', $actor->tenant_id)->where('is_active', true)->get(['id', 'name']),
            'people' => $manage ? User::where('tenant_id', $actor->tenant_id)->where('account_type', '!=', 'workstation')->orderBy('name')->get(['id', 'username', 'name']) : [],
            'qualifications' => $manage ? DB::table('execution_qualifications as q')->join('users as u', 'u.id', '=', 'q.user_id')
                ->join('workstations as w', 'w.id', '=', 'q.workstation_id')->where('u.tenant_id', $actor->tenant_id)
                ->latest('q.id')->limit(300)->get(['q.id', 'u.username', 'w.name', 'q.valid_until', 'q.approved_by']) : [],
            'exceptions' => $perms->intersect([Execution::ENGINEER, InspectionPermissions::DISPOSITION, InspectionPermissions::CLOSE_RECEIVING, InspectionPermissions::RECEIVE])->isNotEmpty()
                ? $receipts->map(fn ($r) => ['id' => $r->id, 'delivery' => $r->delivery_no.'/'.$r->delivery_line_no, 'lot' => $r->inspection->lot_number,
                    'qty' => $r->received_qty, 'resolution' => $r->resolution(), 'ready' => $r->canPutAway(), 'put_away' => (bool) $r->put_away_at,
                    'disposition' => $r->inspection->disposition, 'returned' => DB::table('receiving_supplier_returns')->where('purchase_receipt_id', $r->id)->sum('quantity')]) : [],
            'sales' => $perms->contains(Execution::SHIP) ? $sales->when($salesFilter !== '', fn ($q) => $q->where('order_no', $salesFilter), fn ($q) => $q->limit(200))->get() : [],
            'shipments' => $perms->contains(Execution::SHIP) ? Shipment::where('tenant_id', $actor->tenant_id)->whereIn('id', DB::table('execution_dispatch_units')->select('shipment_id'))->latest('id')->limit(50)->get(['id', 'shipment_no', 'status', 'erp_reference']) : [],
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
