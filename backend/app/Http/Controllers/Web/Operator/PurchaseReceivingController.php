<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Models\Inspection;
use App\Models\Line;
use App\Models\PurchaseIntakeStandard;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReceipt;
use App\Models\User;
use App\Services\Execution\ErpSnapshotStatus;
use App\Services\Execution\Execution;
use App\Services\Execution\StationOperation;
use App\Services\Packaging\LabelGenerator;
use App\Services\Production\OperatorWorkstationSelection;
use App\Services\Warehouse\PurchaseDeliveryIntakeService;
use App\Services\Warehouse\PurchaseReceivingService;
use App\Support\InspectionPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseReceivingController extends Controller
{
    public function __construct(
        private PurchaseReceivingService $service,
        private PurchaseDeliveryIntakeService $intake,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $request->user();
        $this->checkView($actor);
        $filter = $request->validate([
            'order_no' => ['nullable', 'string', 'max:80', 'required_with:material_code'],
            'material_code' => ['nullable', 'string', 'max:100', 'required_with:order_no'],
            'lot_code' => ['nullable', 'string', 'max:100'],
            'supplier_code' => ['nullable', 'string', 'max:80', 'required_with:delivery_no'],
            'delivery_no' => ['nullable', 'string', 'max:80', 'required_with:supplier_code'],
        ]);

        $searched = isset($filter['order_no'], $filter['material_code']);
        $purchaseLines = $searched ? $this->purchaseLines($actor, $filter) : [];

        $deliveryView = isset($filter['supplier_code'], $filter['delivery_no']);
        $receipts = PurchaseReceipt::where('tenant_id', $actor->tenant_id)
            ->with('inspection:id,lot_number,status,disposition,material_id', 'inspection.material:id,code,name,tracking_type,default_intake_mode',
                'purchaseOrderLine.material:id,code,name,tracking_type,default_intake_mode', 'intakeStandard', 'stockDocument', 'location:id,code')
            ->when($deliveryView, fn ($query) => $query->where('supplier_code', $filter['supplier_code'])->where('delivery_no', $filter['delivery_no']))
            ->when(isset($filter['lot_code']), function ($rows) use ($filter) {
                $code = $filter['lot_code'];
                $rows->where(function ($match) use ($code) {
                    $match->where('intake_code', $code)->orWhereHas('inspection', fn ($inspection) => $inspection->where('lot_number', $code));
                    if (preg_match('/^(RCV-[[:alnum:]]+)(?:-[PH])?-B[1-9][0-9]*$/D', $code, $parts)) {
                        $match->orWhere('intake_code', $parts[1]);
                    }
                    if (preg_match('/^(RCV-[[:alnum:]]+)-(P|H)$/D', $code, $parts)) {
                        $match->orWhere(function ($split) use ($parts) {
                            $split->whereHas('inspection', fn ($inspection) => $inspection->where('lot_number', $parts[1]))
                                ->whereIn('id', DB::table('receiving_resolutions')
                                    ->when($parts[2] === 'H', fn ($resolution) => $resolution->where('held_qty', '>', 0))
                                    ->select('purchase_receipt_id'));
                        });
                    }
                });
            })
            ->when($deliveryView, fn ($rows) => $rows->orderBy('delivery_line_no'), fn ($rows) => $rows->latest('id')->limit(40))
            ->get()->map(fn (PurchaseReceipt $receipt) => [
                ...$receipt->only('id', 'supplier_code', 'delivery_no', 'delivery_line_no', 'expected_qty', 'received_qty',
                    'source_line', 'supplier_lots', 'intake_hold', 'certificate_ref', 'purchase_review_note', 'put_away_at', 'inspection', 'location'),
                'material' => $receipt->inspection?->material ?? $receipt->purchaseOrderLine?->material,
                'purchase_line' => $receipt->purchaseOrderLine?->only('order_no', 'line_no', 'organization_code'),
                'certificate_name' => $receipt->intakeStandard?->certificate_name,
                'intake_mode' => $receipt->intakeStandard?->mode ?? $receipt->intake_mode,
                'putaway_batches' => array_values($receipt->putAwayBatches()),
                'can_put_away' => $receipt->canPutAway(), 'putaway_lot' => $receipt->putAwayLotNumber(),
                'receiving_state' => $receipt->receivingState(),
                'erp_reference' => $receipt->stockDocument?->erp_reference, 'erp_synced' => (bool) $receipt->stockDocument?->erp_synced_at,
                'resolution' => $receipt->resolution(),
            ]);

        $lineId = app(OperatorWorkstationSelection::class)->resolveLine($request);

        return Inertia::render('operator/receiving/Index', [
            'erpWarning' => app(ErpSnapshotStatus::class)->warning($actor->tenant_id, 'purchase'),
            'line' => $lineId ? Line::find($lineId)?->only('id', 'name') : null,
            'filter' => $filter,
            'purchaseLines' => $purchaseLines,
            'receipts' => $receipts,
            'can' => [
                'receive' => $this->allowed($actor, InspectionPermissions::RECEIVE),
                'close' => $this->allowed($actor, InspectionPermissions::CLOSE_RECEIVING),
                'inspect' => $actor->can('viewAny', Inspection::class),
                'publish_standard' => Execution::can($actor, Execution::QUALITY),
                'record_certificate' => $this->allowed($actor, InspectionPermissions::DISPOSITION),
            ],
        ]);
    }

    public function store(Request $request, StationOperation $operation): RedirectResponse|JsonResponse
    {
        return $operation->capture($request, fn () => $this->receive($request));
    }

    private function receive(Request $request): RedirectResponse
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

    public function deliveryLookup(Request $request): JsonResponse
    {
        $this->checkView($request->user());
        $data = $request->validate([
            'supplier_code' => ['required', 'string', 'max:80'],
            'delivery_no' => ['required', 'string', 'max:80'],
        ]);
        $rows = $this->intake->electronicLines($request->user()->tenant_id, $data['supplier_code'], $data['delivery_no'])
            ->orderBy('delivery_line_no')->get()->map(fn ($line) => [
                ...$line->source_line, 'delivery_line_no' => $line->delivery_line_no, 'snapshot_at' => $line->snapshot_at,
            ]);
        $recorded = PurchaseReceipt::where('tenant_id', $request->user()->tenant_id)
            ->where('supplier_code', $data['supplier_code'])->where('delivery_no', $data['delivery_no'])
            ->pluck('delivery_line_no')->all();

        return response()->json(['rows' => $rows, 'recorded' => $recorded]);
    }

    public function intakePurchaseLines(Request $request): JsonResponse
    {
        $this->checkView($request->user());
        $filter = $request->validate([
            'supplier_code' => ['required', 'string', 'max:80'],
            'order_no' => ['required', 'string', 'max:80'],
            'material_code' => ['required', 'string', 'max:100'],
        ]);

        return response()->json($this->purchaseLines($request->user(), $filter));
    }

    private function purchaseLines(User $actor, array $filter): Collection
    {
        return PurchaseOrderLine::where('tenant_id', $actor->tenant_id)
            ->where('order_no', $filter['order_no'])
            ->when(isset($filter['supplier_code']), fn ($rows) => $rows->where('supplier_code', $filter['supplier_code']))
            ->whereHas('material', fn ($query) => $query->where('code', $filter['material_code']))
            ->with('material:id,code,name,unit_of_measure,is_active,default_intake_mode')
            ->withSum('receipts as received_total', 'received_qty')
            ->orderBy('organization_code')->orderBy('line_no')->get()
            ->map(fn (PurchaseOrderLine $line) => [
                ...$line->only('id', 'organization_code', 'order_no', 'line_no', 'supplier_code', 'project_no', 'revision',
                    'ordered_qty', 'closed_at', 'close_reason', 'snapshot_at', 'material'),
                'remaining_qty' => $line->remainingQuantity($line->received_total ?? 0),
                'receivable' => $line->erp_receivable && ! $line->closed_at && $line->material->is_active,
            ]);
    }

    public function intake(Request $request): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($this->allowed($actor, InspectionPermissions::RECEIVE), 403);
        $data = $request->validate([...$this->intakeHeaderRules(), ...$this->intakeRowRules()]);
        $receipt = $this->intake->register($data, $actor);

        return redirect()->route('operator.receiving.index', $receipt->only('supplier_code', 'delivery_no'))
            ->with('success', $receipt->wasRecentlyCreated ? '本行实收已登记。' : '本行已登记，已打开原收货记录。');
    }

    public function intakeDelivery(Request $request): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($this->allowed($actor, InspectionPermissions::RECEIVE), 403);
        $rowRules = $this->intakeRowRules();
        $rowRules['delivery_line_no'][] = 'distinct:strict';
        // The same supplier lot may appear on several different delivery rows.
        $rowRules['supplier_lots.*.reference'] = ['required', 'string', 'max:100'];
        $rowKeys = array_filter(array_keys($rowRules), fn ($key) => ! str_contains($key, '.'));
        $rules = collect($rowRules)->mapWithKeys(fn ($rules, $key) => ["rows.*.$key" => $rules]);
        $data = $request->validate([
            ...$this->intakeHeaderRules(),
            'rows' => ['required', 'array', 'list', 'min:1'],
            'rows.*' => ['required', 'array:'.implode(',', $rowKeys)],
            ...$rules->all(),
        ]);
        $this->intake->registerDelivery(Arr::except($data, 'rows'), $data['rows'], $actor);

        return redirect()->route('operator.receiving.index', Arr::only($data, ['supplier_code', 'delivery_no']));
    }

    private function intakeHeaderRules(): array
    {
        return [
            'supplier_code' => ['required', 'string', 'max:80'],
            'delivery_no' => ['required', 'string', 'max:80'],
            'delivery_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    private function intakeRowRules(): array
    {
        return [
            'delivery_line_no' => ['required', 'string', 'max:40'],
            'organization_code' => ['nullable', 'string', 'max:40'],
            'order_no' => ['required', 'string', 'max:80'],
            'purchase_line_no' => ['nullable', 'string', 'max:40'],
            'material_code' => ['required', 'string', 'max:100'],
            'material_revision' => ['nullable', 'string', 'max:80'],
            'expected_qty' => ['required', 'numeric', 'decimal:0,3', 'min:0.001', 'max:999999999999.999'],
            'received_qty' => ['required', 'numeric', 'decimal:0,3', 'min:0', 'max:999999999999.999'],
            'supplier_lots' => ['sometimes', 'array', 'list', 'max:100'],
            'supplier_lots.*' => ['required', 'array:reference,quantity'],
            'supplier_lots.*.reference' => ['required', 'string', 'max:100', 'distinct:strict'],
            'supplier_lots.*.quantity' => ['required', 'numeric', 'decimal:0,3', 'min:0.001', 'max:999999999999.999'],
        ];
    }

    public function review(Request $request, PurchaseReceipt $receipt): RedirectResponse
    {
        abort_unless($this->allowed($request->user(), InspectionPermissions::CLOSE_RECEIVING), 403);
        $data = $request->validate(['purchase_review_note' => ['required', 'string', 'max:500'], 'purchase_line_id' => ['nullable', 'integer']]);
        $this->intake->review($receipt, $request->user(), $data['purchase_review_note'], isset($data['purchase_line_id']) ? (int) $data['purchase_line_id'] : null);

        return back()->with('success', '采购核对已记录。');
    }

    public function certificate(Request $request, PurchaseReceipt $receipt): RedirectResponse
    {
        abort_unless($this->allowed($request->user(), InspectionPermissions::DISPOSITION), 403);
        $data = $request->validate(['certificate_ref' => ['required', 'string', 'max:150']]);
        $this->intake->supplyCertificate($receipt, $request->user(), $data['certificate_ref']);

        return back()->with('success', '质量已核验并登记证件。');
    }

    public function publishStandard(Request $request, PurchaseOrderLine $purchaseLine): RedirectResponse
    {
        Execution::authorize($request->user(), Execution::QUALITY);
        abort_unless($purchaseLine->tenant_id === $request->user()->tenant_id, 404);
        $data = $request->validate([
            'mode' => ['required', 'in:ordinary,quality'],
            'certificate_name' => ['nullable', 'string', 'max:120'],
        ]);
        PurchaseIntakeStandard::create([
            ...$data, 'material_id' => $purchaseLine->material_id, 'revision' => $purchaseLine->revision ?? '',
            'published_by_id' => $request->user()->id,
        ]);

        return back()->with('success', '已发布该物料版本的收货标准。');
    }

    public function refreshStandard(Request $request, PurchaseReceipt $receipt): RedirectResponse
    {
        Execution::authorize($request->user(), Execution::QUALITY);
        $this->intake->refreshStandard($receipt, $request->user());

        return back()->with('success', '已重新核对物料收货标准。');
    }

    public function label(Request $request, PurchaseReceipt $receipt): View
    {
        abort_unless($this->allowed($request->user(), InspectionPermissions::RECEIVE), 403);
        abort_unless($receipt->tenant_id === $request->user()->tenant_id, 404);
        $inspection = $receipt->inspection;
        $number = $receipt->putAwayLotNumber();
        abort_unless($number, 404);
        $held = $request->query('part') === 'held';
        $batchIndex = $request->query('batch');
        $batch = null;
        if ($batchIndex !== null) {
            $batches = $receipt->supplier_lots ?? [];
            abort_unless(is_string($batchIndex) && ctype_digit($batchIndex)
                && count($batches) > 1 && isset($batches[(int) $batchIndex]), 404);
            $index = (int) $batchIndex;
            $batch = $batches[$index];
            if ($held) {
                abort_unless($receipt->resolution()?->batch_allocations[$index]['held_lot_id'] ?? false, 404);
                $number = $inspection->lot_number.'-H';
            } else {
                abort_unless(isset($receipt->putAwayBatches()[$index]), 404);
            }
            $number .= '-B'.($index + 1);
        } elseif ($held) {
            abort_unless($receipt->resolution()?->held_lot_id, 404);
            $number = $inspection->lot_number.'-H';
        }
        $labels = app(LabelGenerator::class);
        $image = $labels->barcodePng($number, 'code128') ?? $labels->qrPng($number);
        abort_if($image === null, 422, '批次号过长，无法生成标签，请缩短批次号后重试。');
        $barcode = base64_decode(substr($image, strlen('data:image/png;base64,')), true);

        return view('receiving.label', [
            'barcode' => $barcode,
            'width' => getimagesizefromstring($barcode)[0],
            'number' => $number,
            'material' => $inspection?->material->name ?? $receipt->purchaseOrderLine?->material->name ?? $receipt->source_line['material_code'],
            'supplierLot' => $batch['reference'] ?? null,
            'delivery' => $receipt->delivery_no,
            'row' => $receipt->delivery_line_no,
        ]);
    }

    public function putAway(Request $request, PurchaseReceipt $receipt, StationOperation $operation): RedirectResponse|JsonResponse
    {
        return $operation->capture($request, fn () => $this->postPutAway($request, $receipt));
    }

    private function postPutAway(Request $request, PurchaseReceipt $receipt): RedirectResponse
    {
        abort_unless($this->allowed($request->user(), InspectionPermissions::RECEIVE), 403);
        $data = $request->validate([
            'lot_code' => ['required', 'string', 'max:100'],
            'location_code' => ['required', 'string', 'max:100'],
            'serials' => ['sometimes', 'array', 'list'], 'serials.*' => ['required', 'string', 'max:100', 'distinct:strict'],
            'serials_by_lot' => ['sometimes', 'array', 'list', 'max:100'],
            'serials_by_lot.*' => ['required', 'array', 'list'],
            'serials_by_lot.*.*' => ['required', 'string', 'max:100', 'distinct:strict'],
        ]);
        $this->service->putAway($receipt, $data['lot_code'], $data['location_code'], $request->user(), $data['serials'] ?? [], $data['serials_by_lot'] ?? []);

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
        abort_unless($this->allowed($actor, InspectionPermissions::RECEIVE) || $this->allowed($actor, InspectionPermissions::CLOSE_RECEIVING)
            || $this->allowed($actor, InspectionPermissions::DISPOSITION) || Execution::can($actor, Execution::QUALITY), 403);
    }

    private function allowed(User $actor, string $permission): bool
    {
        return ! $actor->isWorkstationAccount() && $actor->checkPermissionTo($permission);
    }
}
