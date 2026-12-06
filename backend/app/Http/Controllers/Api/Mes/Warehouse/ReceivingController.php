<?php

namespace App\Http\Controllers\Api\Mes\Warehouse;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Warehouse\ReceivingRequest;
use App\Http\Requests\Api\Mes\Warehouse\WarehouseRequestMiddleware as Json;
use App\Models\Inspection;
use App\Models\PurchaseDeliveryLine;
use App\Models\PurchaseIntakeStandard;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReceipt;
use App\Models\User;
use App\Services\Warehouse\PurchaseDeliveryIntakeService;
use App\Services\Warehouse\PurchaseReceivingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReceivingController extends Controller
{
    public function __construct(private PurchaseDeliveryIntakeService $intake, private PurchaseReceivingService $receiving) {}

    public function purchaseLines(ReceivingRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $tenant = $request->user()->tenant_id;
        $query = PurchaseOrderLine::where('tenant_id', $tenant)
            ->whereHas('material', fn ($q) => $q->where('tenant_id', $tenant))
            ->with('material:id,code,name,unit_of_measure,is_active')
            ->withSum(['receipts as received_total' => fn ($q) => $q->where('tenant_id', $tenant)], 'received_qty');
        foreach (['supplier_code', 'order_no', 'revision'] as $field) {
            $query->when(isset($filters[$field]), fn ($q) => $q->where($field, $filters[$field]));
        }
        $query->when($filters['material_code'] ?? null, fn ($q, $code) => $q->whereHas('material', fn ($m) => $m->where('code', $code)))
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($s) => $s->whereLike('order_no', '%'.$term.'%')
                ->orWhereLike('supplier_code', '%'.$term.'%')->orWhereLike('revision', '%'.$term.'%')
                ->orWhereHas('material', fn ($m) => $m->whereLike('code', '%'.$term.'%')->orWhereLike('name', '%'.$term.'%'))));

        return Json::page($query->orderBy('order_no')->orderBy('line_no')->orderBy('id')
            ->paginate($request->perPage(), page: $request->pageNumber()), $this->presentLine(...));
    }

    public function delivery(ReceivingRequest $request): JsonResponse
    {
        $actor = $request->user();
        $filter = $request->validated();
        $receipts = $this->receiptQuery($actor);
        if (isset($filter['barcode'])) {
            $code = $filter['barcode'];
            $parentCode = preg_replace('/(?:-P)?-B[1-9][0-9]*$|-P$/', '', $code);
            $match = (clone $receipts)->where(fn ($q) => $q->whereIn('intake_code', [$code, $parentCode])
                ->orWhereHas('inspection', fn ($i) => $i->whereIn('lot_number', [$code, $parentCode])))
                ->when(isset($filter['supplier_code']), fn ($q) => $q->where('supplier_code', $filter['supplier_code']))
                ->when(isset($filter['delivery_no']), fn ($q) => $q->where('delivery_no', $filter['delivery_no']))
                ->orderBy('id')->first();
            if ($match) {
                $filter += $match->only('supplier_code', 'delivery_no');
            } else {
                abort_unless($code === ($filter['delivery_no'] ?? $code), 404);
                $filter['delivery_no'] = $code;
                if (! isset($filter['supplier_code'])) {
                    $suppliers = PurchaseDeliveryLine::where('tenant_key', $actor->tenant_id ?? 0)->where('delivery_no', $code)
                        ->distinct()->limit(2)->pluck('supplier_code');
                    abort_if($suppliers->isEmpty(), 404);
                    if ($suppliers->count() > 1) {
                        throw ValidationException::withMessages(['supplier_code' => 'Select the supplier for this delivery barcode.']);
                    }
                    $filter['supplier_code'] = $suppliers->first();
                }
            }
        }

        $rows = $this->intake->electronicLines($actor->tenant_id, $filter['supplier_code'], $filter['delivery_no'])
            ->orderBy('delivery_line_no')->orderBy('id')->get();
        $recorded = $receipts->where('supplier_code', $filter['supplier_code'])->where('delivery_no', $filter['delivery_no'])
            ->orderBy('delivery_line_no')->orderBy('id')->get();

        return Json::success([
            'header' => Arr::only($filter, ['supplier_code', 'delivery_no']) + ['delivery_date' => $recorded->first()?->delivery_date],
            'rows' => $rows->map(fn ($row) => [...$row->source_line, 'delivery_line_no' => $row->delivery_line_no,
                'snapshot_at' => $row->snapshot_at?->toIso8601String()]),
            'recorded' => $recorded->pluck('delivery_line_no'),
            'receipts' => $recorded->map($this->presentReceipt(...)),
            'snapshot_at' => $rows->first()?->snapshot_at?->toIso8601String(),
        ]);
    }

    public function intake(ReceivingRequest $request): JsonResponse
    {
        $actor = $request->user();
        $input = $request->validated();
        $header = $input['header'] ?? Arr::except($input, 'rows');
        $identities = Arr::only($header, ['supplier_code', 'delivery_no']);
        $rows = $this->receiptQuery($actor)->where($identities)->whereIn('delivery_line_no', array_column($input['rows'], 'delivery_line_no'));

        return DB::transaction(function () use ($rows, $header, $input, $actor) {
            $existing = (clone $rows)->count();
            $this->intake->registerDelivery($header, $input['rows'], $actor);
            $receipts = $rows->orderBy('delivery_line_no')->orderBy('id')->get();

            return Json::success(['header' => $header, 'receipts' => $receipts->map($this->presentReceipt(...))],
                $existing === $receipts->count() ? 200 : 201);
        }, 3);
    }

    public function receipts(ReceivingRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $query = $this->receiptQuery($request->user());
        foreach (['supplier_code', 'delivery_no'] as $field) {
            $query->when(isset($filters[$field]), fn ($q) => $q->where($field, $filters[$field]));
        }
        $query->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($s) => $s->whereLike('delivery_no', '%'.$term.'%')
            ->orWhereLike('supplier_code', '%'.$term.'%')->orWhereLike('intake_code', '%'.$term.'%')
            ->orWhereHas('inspection', fn ($i) => $i->whereLike('lot_number', '%'.$term.'%'))
            ->orWhereHas('purchaseOrderLine', fn ($l) => $l->whereLike('order_no', '%'.$term.'%'))));

        if (isset($filters['status'])) {
            $ready = $this->readyReceipts(clone $query)->select('purchase_receipts.id');
            $iqc = (clone $query)->whereNull('put_away_at')->whereNull('intake_hold')
                ->whereHas('inspection', fn ($i) => $i->where('status', Inspection::STATUS_PENDING))->select('purchase_receipts.id');
            match ($filters['status']) {
                'put_away' => $query->whereNotNull('put_away_at'),
                'pending_putaway' => $query->whereIn('id', $ready),
                'pending_iqc' => $query->whereIn('id', $iqc)->whereNotIn('id', $ready),
                'held' => $query->whereNull('put_away_at')->whereNotIn('id', $ready)->whereNotIn('id', $iqc),
            };
        }

        return Json::page($query->latest('id')->paginate($request->perPage(), page: $request->pageNumber()), $this->presentReceipt(...));
    }

    public function review(ReceivingRequest $request, string $receipt): JsonResponse
    {
        $actor = $request->user();
        $receipt = $this->receiptQuery($actor)->findOrFail($receipt);
        $selected = $request->validated('purchase_line_id');
        if ($selected !== null) {
            $this->purchaseLine($actor, $selected);
        }
        $this->intake->review($receipt, $actor, $request->validated('purchase_review_note'), $selected);

        return Json::success($this->presentReceipt($receipt->refresh()));
    }

    public function certificate(ReceivingRequest $request, string $receipt): JsonResponse
    {
        $receipt = $this->receiptQuery($request->user())->findOrFail($receipt);
        $this->intake->supplyCertificate($receipt, $request->user(), $request->validated('certificate_ref'));

        return Json::success($this->presentReceipt($receipt->refresh()));
    }

    public function refreshStandard(ReceivingRequest $request, string $receipt): JsonResponse
    {
        $receipt = $this->receiptQuery($request->user())->findOrFail($receipt);
        $this->intake->refreshStandard($receipt, $request->user());

        return Json::success($this->presentReceipt($receipt->refresh()));
    }

    public function putAway(ReceivingRequest $request, string $receipt): JsonResponse
    {
        $receipt = $this->receiptQuery($request->user())->findOrFail($receipt);
        $input = $request->validated();
        $receipt = $this->receiving->putAway($receipt, $input['lot_code'], $input['location_code'], $request->user(),
            $input['serials'] ?? [], $input['serials_by_lot'] ?? []);

        return Json::success([
            'receipt' => $this->presentReceipt($receipt),
            'stock_document' => $receipt->stockDocument?->only('id', 'document_no', 'type', 'status', 'erp_reference', 'erp_synced_at'),
        ]);
    }

    public function standard(ReceivingRequest $request, string $purchaseLine): JsonResponse
    {
        $actor = $request->user();
        $line = $this->purchaseLine($actor, $purchaseLine);
        $data = $request->validated();
        $mode = $data['mode'] === 'iqc' ? PurchaseIntakeStandard::MODE_QUALITY : $data['mode'];
        $standard = PurchaseIntakeStandard::create([
            ...$data, 'mode' => $mode, 'material_id' => $line->material_id,
            'revision' => $line->revision ?? '', 'published_by_id' => $actor->id,
        ]);

        return Json::success($standard->only('id', 'material_id', 'revision', 'mode', 'certificate_name', 'published_by_id'), 201);
    }

    public function close(ReceivingRequest $request, string $purchaseLine): JsonResponse
    {
        $line = $this->purchaseLine($request->user(), $purchaseLine);
        $this->receiving->closeShort($line, $request->validated('close_reason'), $request->user());

        return Json::success($this->presentLine($line->refresh()));
    }

    private function purchaseLine(User $actor, int|string $id): PurchaseOrderLine
    {
        return PurchaseOrderLine::where('tenant_id', $actor->tenant_id)
            ->whereHas('material', fn ($q) => $q->where('tenant_id', $actor->tenant_id))->with('material')->findOrFail($id);
    }

    private function receiptQuery(User $actor): Builder
    {
        return PurchaseReceipt::where('tenant_id', $actor->tenant_id)->with('inspection', 'intakeStandard', 'purchaseOrderLine.material', 'stockDocument');
    }

    private function readyReceipts(Builder $query): Builder
    {
        return $query->whereNull('put_away_at')->whereNull('intake_hold')->whereNotNull('purchase_order_line_id')
            ->where(function ($q) {
                $q->where(fn ($ordinary) => $ordinary->whereNull('inspection_id')->whereHas('intakeStandard',
                    fn ($s) => $s->where('mode', PurchaseIntakeStandard::MODE_ORDINARY)))
                    ->orWhereHas('inspection', function ($inspection) {
                        $resolution = fn ($r) => $r->from('receiving_resolutions')->whereColumn('purchase_receipt_id', 'purchase_receipts.id');
                        $inspection->where(fn ($i) => $i
                            ->where(fn ($r) => $r->whereNotIn('disposition', [Inspection::DISPOSITION_REJECT, Inspection::DISPOSITION_RETURN_TO_SUPPLIER, Inspection::DISPOSITION_SCRAP])
                                ->whereExists(fn ($row) => $resolution($row)->where('accepted_qty', '>', 0)
                                    ->where(fn ($decision) => $decision->where('deviation', false)
                                        ->orWhere(fn ($approved) => $approved->whereNotNull('engineering_by')->whereNotNull('purchasing_by')))))
                            ->orWhere(fn ($r) => $r->whereNotExists($resolution)->where(fn ($d) => $d
                                ->whereIn('disposition', [Inspection::DISPOSITION_ACCEPT, Inspection::DISPOSITION_ACCEPT_WITH_DEVIATION])
                                ->orWhere(fn ($legacy) => $legacy->whereNull('purchase_receipts.source_line')->where('status', Inspection::STATUS_PASS)
                                    ->where(fn ($decision) => $decision->whereNull('disposition')->orWhere('disposition', Inspection::DISPOSITION_PENDING))))));
                    });
            });
    }

    private function presentLine(PurchaseOrderLine $line): array
    {
        return [
            ...$line->only('id', 'organization_code', 'order_no', 'line_no', 'supplier_code', 'project_no', 'revision',
                'ordered_qty', 'closed_at', 'close_reason', 'snapshot_at'),
            'material' => $line->material?->only('id', 'code', 'name', 'unit_of_measure'),
            'remaining_qty' => PurchaseDeliveryIntakeService::decimal($line->remainingQuantity($line->received_total)),
            'receivable' => $line->erp_receivable && ! $line->closed_at && (bool) $line->material?->is_active,
        ];
    }

    private function presentReceipt(PurchaseReceipt $receipt): array
    {
        $lot = $receipt->putAwayLotNumber();
        $state = $receipt->receivingState();
        $status = match ($state) {
            'ready_to_put_away' => 'pending_putaway',
            'inspection_pending' => 'pending_iqc',
            'put_away' => 'put_away',
            default => 'held',
        };

        return [
            ...$receipt->only('id', 'supplier_code', 'delivery_no', 'delivery_line_no', 'delivery_date', 'purchase_order_line_id',
                'inspection_id', 'received_qty', 'expected_qty', 'intake_hold', 'certificate_ref', 'purchase_review_note', 'put_away_at', 'stock_document_id'),
            'header' => $receipt->only('supplier_code', 'delivery_no', 'delivery_date'),
            'row' => [...($receipt->source_line ?? []), ...$receipt->only('delivery_line_no', 'received_qty', 'supplier_lots')],
            'purchase_line_id' => $receipt->purchase_order_line_id, 'received_at' => $receipt->created_at?->toIso8601String(),
            'certificate_name' => $receipt->intakeStandard?->certificate_name,
            'lot_code' => $lot, 'label_url' => $lot ? '/operator/receiving/'.$receipt->id.'/label' : null,
            'status' => $status, 'receiving_state' => $state, 'can_put_away' => $status === 'pending_putaway',
            'putaway_batches' => array_values($receipt->putAwayBatches()), 'erp_reference' => $receipt->stockDocument?->erp_reference,
        ];
    }
}
