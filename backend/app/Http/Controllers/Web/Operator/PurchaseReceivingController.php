<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Models\Inspection;
use App\Models\Line;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReceipt;
use App\Models\User;
use App\Services\Production\OperatorWorkstationSelection;
use App\Services\Warehouse\PurchaseReceivingService;
use App\Support\InspectionPermissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;
use Picqer\Barcode\BarcodeGeneratorPNG;

class PurchaseReceivingController extends Controller
{
    public function __construct(private PurchaseReceivingService $service) {}

    public function index(Request $request): Response
    {
        $actor = $request->user();
        $this->checkView($actor);
        $filter = $request->validate([
            'order_no' => ['nullable', 'string', 'max:80', 'required_with:material_code'],
            'material_code' => ['nullable', 'string', 'max:100', 'required_with:order_no'],
            'lot_code' => ['nullable', 'string', 'max:100'],
        ]);

        $searched = isset($filter['order_no'], $filter['material_code']);
        $purchaseLines = $searched ? PurchaseOrderLine::where('tenant_id', $actor->tenant_id)
            ->where('order_no', $filter['order_no'])
            ->whereHas('material', fn ($query) => $query->where('code', $filter['material_code']))
            ->with('material:id,code,name,unit_of_measure,is_active')
            ->withSum('receipts as received_total', 'received_qty')
            ->orderBy('organization_code')->orderBy('line_no')->get()
            ->map(fn (PurchaseOrderLine $line) => [
                ...$line->only('id', 'organization_code', 'order_no', 'line_no', 'supplier_code', 'project_no', 'revision',
                    'ordered_qty', 'closed_at', 'close_reason', 'snapshot_at', 'material'),
                'remaining_qty' => $line->remainingQuantity($line->received_total ?? 0),
                'receivable' => $line->erp_receivable && ! $line->closed_at && $line->material->is_active,
            ]) : [];

        $receipts = PurchaseReceipt::where('tenant_id', $actor->tenant_id)
            ->with('inspection:id,lot_number,status,disposition,material_id', 'inspection.material:id,code,name,tracking_type', 'location:id,code')
            ->when(isset($filter['lot_code']), function ($rows) use ($filter) {
                $code = $filter['lot_code'];
                $rows->where(function ($match) use ($code) {
                    $match->whereHas('inspection', fn ($inspection) => $inspection->where('lot_number', $code));
                    if (preg_match('/^(RCV-[[:alnum:]]+)-(P|H)$/D', $code, $parts)) {
                        $match->orWhere(function ($split) use ($parts) {
                            $split->whereHas('inspection', fn ($inspection) => $inspection->where('lot_number', $parts[1]))
                                ->whereIn('id', \Illuminate\Support\Facades\DB::table('receiving_resolutions')
                                    ->when($parts[2] === 'H', fn ($resolution) => $resolution->where('held_qty', '>', 0))
                                    ->select('purchase_receipt_id'));
                        });
                    }
                });
            })
            ->latest('id')->limit(40)->get()->map(fn (PurchaseReceipt $receipt) => [
                ...$receipt->only('id', 'delivery_no', 'delivery_line_no', 'received_qty', 'put_away_at', 'inspection', 'location'),
                'can_put_away' => $receipt->canPutAway(), 'putaway_lot' => $receipt->putAwayLotNumber(),
                'erp_reference' => $receipt->stockDocument?->erp_reference, 'erp_synced' => (bool) $receipt->stockDocument?->erp_synced_at,
                'resolution' => $receipt->resolution(),
            ]);

        $lineId = app(OperatorWorkstationSelection::class)->resolveLine($request);

        return Inertia::render('operator/receiving/Index', [
            'line' => $lineId ? Line::find($lineId)?->only('id', 'name') : null,
            'filter' => $filter,
            'purchaseLines' => $purchaseLines,
            'receipts' => $receipts,
            'can' => [
                'receive' => $this->allowed($actor, InspectionPermissions::RECEIVE),
                'close' => $this->allowed($actor, InspectionPermissions::CLOSE_RECEIVING),
                'inspect' => $actor->can('viewAny', Inspection::class),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($this->allowed($request->user(), InspectionPermissions::RECEIVE), 403);
        $data = $request->validate([
            'purchase_line_id' => ['required', 'integer'],
            'order_no' => ['required', 'string', 'max:80'],
            'material_code' => ['required', 'string', 'max:100'],
            'supplier_code' => ['required', 'string', 'max:80'],
            'delivery_no' => ['required', 'string', 'max:80'],
            'delivery_line_no' => ['required', 'string', 'max:40'],
            'delivery_date' => ['nullable', 'date_format:Y-m-d'],
            'supplier_lot_ref' => ['nullable', 'string', 'max:100'],
            'material_revision' => ['nullable', 'string', 'max:80'],
            'received_qty' => ['required', 'numeric', 'decimal:0,3', 'min:0.001', 'max:999999999999.999'],
        ]);
        $receipt = $this->service->receive($data, $request->user());

        return redirect()->route('operator.receiving.index', [
            'order_no' => $data['order_no'],
            'material_code' => $data['material_code'],
        ])->with('success', __('Receipt recorded. Batch: :lot.', ['lot' => $receipt->inspection->lot_number]));
    }

    public function label(Request $request, PurchaseReceipt $receipt): View
    {
        abort_unless($this->allowed($request->user(), InspectionPermissions::RECEIVE), 403);
        abort_unless($receipt->tenant_id === $request->user()->tenant_id, 404);
        $inspection = $receipt->inspection;
        $number = $receipt->putAwayLotNumber();
        if ($request->query('part') === 'held') {
            abort_unless($receipt->resolution()?->held_lot_id, 404);
            $number = $inspection->lot_number.'-H';
        }
        $barcode = (new BarcodeGeneratorPNG)->getBarcode($number, BarcodeGeneratorPNG::TYPE_CODE_128, 2, 50);

        return view('receiving.label', [
            'barcode' => $barcode,
            'width' => getimagesizefromstring($barcode)[0],
            'number' => $number,
            'material' => $inspection->material->name,
            'delivery' => $receipt->delivery_no,
            'row' => $receipt->delivery_line_no,
        ]);
    }

    public function putAway(Request $request, PurchaseReceipt $receipt): RedirectResponse
    {
        abort_unless($this->allowed($request->user(), InspectionPermissions::RECEIVE), 403);
        $data = $request->validate([
            'lot_code' => ['required', 'string', 'max:100'],
            'location_code' => ['required', 'string', 'max:100'],
            'serials' => ['sometimes', 'array'], 'serials.*' => ['required', 'string', 'max:100', 'distinct:strict'],
        ]);
        $this->service->putAway($receipt, $data['lot_code'], $data['location_code'], $request->user(), $data['serials'] ?? []);

        return back()->with('success', __('Put-away confirmed in MES.'));
    }

    public function close(Request $request, PurchaseOrderLine $purchaseLine): RedirectResponse
    {
        abort_unless($this->allowed($request->user(), InspectionPermissions::CLOSE_RECEIVING), 403);
        $data = $request->validate(['close_reason' => ['required', 'string', 'max:500']]);
        $this->service->closeShort($purchaseLine, $data['close_reason'], $request->user());

        return back()->with('success', __('Remaining quantity closed in MES.'));
    }

    private function checkView(User $actor): void
    {
        abort_unless($this->allowed($actor, InspectionPermissions::RECEIVE) || $this->allowed($actor, InspectionPermissions::CLOSE_RECEIVING), 403);
    }

    private function allowed(User $actor, string $permission): bool
    {
        return ! $actor->isWorkstationAccount() && $actor->checkPermissionTo($permission);
    }
}
