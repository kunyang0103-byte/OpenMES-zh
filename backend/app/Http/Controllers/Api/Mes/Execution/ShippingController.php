<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Enums\ShipmentStatus;
use App\Http\Controllers\Concerns\RespondsWithShipmentScans;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionRequest;
use App\Models\Shipment;
use App\Models\StockDocument;
use App\Models\WorkOrder;
use App\Services\Execution\SalesDispatchService;
use App\Services\Execution\ShippingCommandAccess;
use App\Services\Logistics\ShipmentLoadingService;
use App\Support\Integration\ShipmentPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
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
        $actor = $request->user();
        $search = $data['q'] ?? null;
        $orders = WorkOrder::forUser($actor)->where('tenant_id', $actor->tenant_id)->select('id');
        $page = Shipment::where('tenant_id', $actor->tenant_id)->with([...ShipmentPresenter::RELATIONS,
            'items' => fn ($items) => $items->where('tenant_id', $actor->tenant_id)->with('pallet', 'carton', 'loadedBy:id,name')->orderBy('id'),
        ])
            ->whereNotExists(DB::table('execution_dispatch_units as d')->join('execution_cards as c', 'c.id', '=', 'd.card_id')
                ->whereColumn('d.shipment_id', 'shipments.id')->whereNotIn('c.work_order_id', $orders)->select('d.id'))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($data['transport_mode'] ?? null, fn ($q, $mode) => $q->where('transport_mode', $mode))
            ->when($data['sales_order'] ?? null, fn ($q, $order) => $q->where('erp_reference', $order))
            ->when($search !== null, fn ($q) => $q->where(fn ($q) => $q->whereLike('shipment_no', "%$search%")
                ->orWhereLike('erp_reference', "%$search%")->orWhereLike('carrier', "%$search%")->orWhereLike('vehicle_no', "%$search%")
                ->orWhereLike('driver_name', "%$search%")->orWhereLike('erp_outbound_no', "%$search%")))
            ->latest('id')->paginate($request->perPage());
        $counts = $this->loading->unitCounts($page->getCollection()->flatMap(fn (Shipment $s) => $s->items));
        $page->through(fn (Shipment $s) => $this->shipment($s, $counts));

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
            $data['sales_order'], $data['rows'], $request->user(), Arr::only($data, Shipment::LOGISTICS_FIELDS)), 3);

        return ExecutionJson::success($this->shipment($shipment), 201);
    }

    public function updateLogistics(ExecutionRequest $request, int $shipment)
    {
        $row = ShippingCommandAccess::shipmentForCommand($request, $shipment);
        $updated = $this->dispatch->updateLogistics($row, $request->validated(), $request->user());
        $payload = $this->shipment($updated);
        if (Gate::allows('viewIssueDocuments', $updated)) {
            $payload['issue_documents'] = $this->issueDocuments($updated);
        }

        return ExecutionJson::success($payload);
    }

    public function show(Request $request, int $shipment)
    {
        $row = $this->find($request, $shipment);
        Gate::authorize('view', $row);
        $this->dispatch->authorizeShipmentOrders($row, $request->user());

        $data = $this->shipment($row) + ['recent_scans' => $row->scans()->with('user:id,name')->reorder()->latest('id')->limit(200)->get()];
        if (Gate::allows('viewIssueDocuments', $row)) {
            $data['issue_documents'] = $this->issueDocuments($row);
        }

        return ExecutionJson::success($data);
    }

    public function change(ExecutionRequest $request, int $shipment, ?int $item = null)
    {
        $actor = $request->user();
        $row = ShippingCommandAccess::shipmentForCommand($request, $shipment);
        $data = $request->validated();
        if ($request->command() === 'shipment-cancel') {
            return ExecutionJson::success($this->shipment($this->loading->cancel($row)));
        }
        if ($request->command() === 'shipment-confirm') {
            $row = $this->loading->confirm($row, $actor, $data['short_reason'] ?? null);
            $units = DB::table('execution_dispatch_units as d')->join('execution_cards as c', 'c.id', '=', 'd.card_id')
                ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
                ->join('execution_sales_lines as l', 'l.id', '=', 'd.sales_line_id')
                ->leftJoin('unit_cartons as b', 'b.id', '=', 'u.carton_id')->leftJoin('pallets as p', 'p.id', '=', DB::raw('COALESCE(u.pallet_id, b.pallet_id)'))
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
        $station = ShippingCommandAccess::station($actor, $data['workstation_id'] ?? null, $request->session()->get('selected_workstation_id'));
        $scan = $item !== null
            ? $this->loading->unload(ShippingCommandAccess::item($row, $item), $actor, $station)
            : $this->loading->scan($row, $data['code'], $actor, $station);

        return ExecutionJson::success($this->scanResponse($scan, $row, $this->loading)->getData(true)['data']);
    }

    private function find(Request $request, int $id): Shipment
    {
        return Shipment::where('tenant_id', $request->user()->tenant_id)->findOrFail($id);
    }

    private function shipment(Shipment $shipment, ?array $counts = null): array
    {
        $items = $counts === null
            ? $shipment->items()->where('tenant_id', $shipment->tenant_id)->with('pallet', 'carton', 'loadedBy:id,name')->orderBy('id')->get()
            : $shipment->items;
        $counts ??= $this->loading->unitCounts($items);
        $loaded = $items->whereNotNull('loaded_at')->count();

        return ShipmentPresenter::header($shipment) + [
            'sales_order' => $shipment->erp_reference,
            'can_cancel' => $shipment->isActive() && Gate::allows('cancel', $shipment),
            'items' => $items->map(fn ($item) => [...$item->only('id', 'unit_type', 'identifier', 'loaded_at'),
                'unit_count' => $counts[$item->id] ?? 0, 'loaded_by' => $item->loadedBy?->only('id', 'name')]),
            'totals' => ['expected' => $items->count(), 'loaded' => $loaded, 'missing' => $items->count() - $loaded],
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
