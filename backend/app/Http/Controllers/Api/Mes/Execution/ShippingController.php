<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Enums\ShipmentStatus;
use App\Http\Controllers\Concerns\RespondsWithShipmentScans;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionRequest;
use App\Models\Shipment;
use App\Models\StockDocument;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\SalesDispatchService;
use App\Services\Logistics\ShipmentLoadingService;
use App\Support\Integration\ShipmentPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ShippingController
{
    use RespondsWithShipmentScans;

    public function __construct(private SalesDispatchService $dispatch, private ShipmentLoadingService $loading) {}

    public function index(ExecutionRequest $request)
    {
        Gate::authorize('viewAny', Shipment::class);
        $data = $request->validated();
        $page = Shipment::where('tenant_id', $request->user()->tenant_id)->with(ShipmentPresenter::RELATIONS)
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($data['sales_order'] ?? null, fn ($q, $order) => $q->where('erp_reference', $order))
            ->when($data['q'] ?? null, fn ($q, $search) => $q->where(fn ($q) => $q->whereLike('shipment_no', "%$search%")
                ->orWhereLike('erp_reference', "%$search%")))
            ->latest('id')->paginate($request->perPage())->through(fn (Shipment $s) => $this->shipment($s));

        return ExecutionJson::page($page);
    }

    public function dispatch(ExecutionRequest $request)
    {
        return ExecutionJson::success($this->dispatch->scanPackage($request->validated('barcode'), $request->user(), $request->validated('sales_order')));
    }

    public function create(ExecutionRequest $request)
    {
        $data = $request->validated();
        $shipment = DB::transaction(fn () => $this->dispatch->create($data['shipment_no'] ?? SalesDispatchService::newShipmentNumber(),
            $data['sales_order'], $data['rows'], $request->user()), 3);

        return ExecutionJson::success($this->shipment($shipment), 201);
    }

    public function show(Request $request, int $shipment)
    {
        $row = $this->find($request, $shipment);
        Gate::authorize('view', $row);

        $data = $this->shipment($row) + ['recent_scans' => $row->scans()->reorder()->latest('id')->limit(200)->get()];
        if (Gate::allows('viewIssueDocuments', $row)) {
            $data['issue_documents'] = $this->issueDocuments($row);
        }

        return ExecutionJson::success($data);
    }

    public function change(ExecutionRequest $request, int $shipment, ?int $item = null)
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::SHIP);
        $data = $request->validated();
        $row = $this->find($request, $shipment);
        $permission = match ($request->command()) {
            'shipment-confirm' => 'confirm', 'shipment-cancel' => 'cancel', default => 'load',
        };
        Gate::authorize($permission, $row);
        $this->dispatch->authorizeShipmentOrders($row, $actor);
        if ($permission === 'cancel') {
            return ExecutionJson::success($this->shipment($this->loading->cancel($row)));
        }
        if ($permission === 'confirm') {
            $row = $this->loading->confirm($row, $actor, $data['short_reason'] ?? null);
            $units = DB::table('execution_dispatch_units as d')->join('execution_cards as c', 'c.id', '=', 'd.card_id')
                ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
                ->join('execution_sales_lines as l', 'l.id', '=', 'd.sales_line_id')
                ->leftJoin('unit_cartons as b', 'b.id', '=', 'u.carton_id')->leftJoin('pallets as p', 'p.id', '=', 'u.pallet_id')
                ->where('d.shipment_id', $row->id)->where('u.tenant_id', $actor->tenant_id)
                ->orderBy('u.id')->get(['u.serial_no as serial', 'b.carton_no as carton', 'p.pallet_no as pallet', 'l.line_no as sales_line']);

            $result = [
                'shipment' => $this->shipment($row),
                'packing_list' => ['shipment_no' => $row->shipment_no, 'items' => $units],
            ];
            if (Gate::allows('viewIssueDocuments', $row)) {
                $result['issue_documents'] = $this->issueDocuments($row);
            }

            return ExecutionJson::success($result);
        }
        $station = $data['workstation_id'] ?? $request->session()->get('selected_workstation_id') ?? $actor->workstation_id;
        if ($station) {
            Workstation::where('is_active', true)->whereHas('line', fn ($q) => $q->where('tenant_id', $actor->tenant_id))->findOrFail($station);
        }
        $scan = $item !== null
            ? $this->loading->unload($row->items()->where('tenant_id', $actor->tenant_id)->findOrFail($item), $actor, $station)
            : $this->loading->scan($row, $data['code'], $actor, $station);

        return ExecutionJson::success($this->scanResponse($scan, $row, $this->loading)->getData(true)['data']);
    }

    private function find(Request $request, int $id): Shipment
    {
        return Shipment::where('tenant_id', $request->user()->tenant_id)->findOrFail($id);
    }

    private function shipment(Shipment $shipment): array
    {
        $items = $shipment->items()->where('tenant_id', $shipment->tenant_id)->with('pallet', 'carton', 'loadedBy:id,name')->orderBy('id')->get();
        $counts = $this->loading->unitCounts($items);

        return ShipmentPresenter::header($shipment) + [
            'sales_order' => $shipment->erp_reference,
            'items' => $items->map(fn ($item) => [...$item->only('id', 'unit_type', 'identifier', 'loaded_at'),
                'unit_count' => $counts[$item->id] ?? 0, 'loaded_by' => $item->loadedBy?->only('id', 'name')]),
            'totals' => $this->loading->totals($shipment),
        ];
    }

    private function issueDocuments(Shipment $shipment): array
    {
        if ($shipment->status !== ShipmentStatus::Confirmed) {
            return [];
        }
        $dispatch = DB::table('execution_dispatch_units')->where('shipment_id', $shipment->id);
        $pallets = $shipment->items()->where('tenant_id', $shipment->tenant_id)->whereNotNull('loaded_at')->select('pallet_id');

        return StockDocument::where('tenant_id', $shipment->tenant_id)->where('type', StockDocument::TYPE_PRODUCT_ISSUE)
            ->where('status', StockDocument::STATUS_POSTED)->whereNotNull('posted_at')
            ->where(fn ($q) => $q->whereIn('id', $dispatch->select('issue_document_id'))->orWhereIn('pallet_id', $pallets))
            ->orderBy('id')->get(['document_no', 'posted_at'])
            ->map(fn (StockDocument $document) => [
                'document_no' => $document->document_no, 'posted_at' => $document->posted_at->toIso8601String(),
            ])->all();
    }
}
