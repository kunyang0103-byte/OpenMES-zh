<?php

namespace App\Http\Controllers\Api\Mes\Warehouse;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Warehouse\ReceivingRequest;
use App\Http\Requests\Api\Mes\Warehouse\WarehouseRequestMiddleware as Json;
use App\Models\Inspection;
use App\Models\Material;
use App\Models\PurchaseDeliveryLine;
use App\Models\PurchaseIntakeStandard;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReceipt;
use App\Models\ReceivingLocation;
use App\Models\User;
use App\Services\Warehouse\PurchaseDeliveryIntakeService;
use App\Services\Warehouse\PurchaseReceivingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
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
            ->with('material:id,code,name,unit_of_measure,is_active,default_intake_mode')
            ->withSum(['receipts as received_total' => fn ($q) => $q->where('tenant_id', $tenant)], 'received_qty');
        foreach (['supplier_code', 'order_no', 'revision'] as $field) {
            $query->when(isset($filters[$field]), fn ($q) => $q->where($field, $filters[$field]));
        }
        $query->when($filters['material_code'] ?? null, fn ($q, $code) => $q->whereHas('material', fn ($m) => $m->where('code', $code)))
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($s) => $s->whereLike('order_no', '%'.$term.'%')
                ->orWhereLike('supplier_code', '%'.$term.'%')->orWhereLike('revision', '%'.$term.'%')
                ->orWhereHas('material', fn ($m) => $m->whereLike('code', '%'.$term.'%')->orWhereLike('name', '%'.$term.'%'))));

        $extraMeta = ['bins' => $this->availableBins($tenant)];
        if (isset($filters['order_no']) && trim((string) $filters['order_no']) !== '') {
            $electronicDeliveries = $this->electronicDeliveriesForOrder(
                $tenant,
                trim((string) $filters['order_no']),
                isset($filters['supplier_code']) && trim((string) $filters['supplier_code']) !== ''
                    ? trim((string) $filters['supplier_code'])
                    : null,
            );
            if ($electronicDeliveries !== []) {
                $extraMeta['electronic_deliveries'] = $electronicDeliveries;
            }
        }

        return Json::page($query->orderBy('order_no')->orderBy('line_no')->orderBy('id')
            ->paginate($request->perPage(), page: $request->pageNumber()), $this->presentLine(...), $extraMeta);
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
                        throw ValidationException::withMessages(['supplier_code' => '请为此送货条码选择供应商。']);
                    }
                    $filter['supplier_code'] = $suppliers->first();
                }
            }
        }

        $rows = $this->intake->electronicLines($actor->tenant_id, $filter['supplier_code'], $filter['delivery_no'])
            ->orderBy('delivery_line_no')->orderBy('id')->get();
        $materials = Material::where('tenant_id', $actor->tenant_id)->whereIn('code', $rows->pluck('source_line.material_code')->unique())
            ->get(['code', 'name', 'unit_of_measure', 'default_intake_mode'])->keyBy('code');
        $recorded = $receipts->where('supplier_code', $filter['supplier_code'])->where('delivery_no', $filter['delivery_no'])
            ->orderBy('delivery_line_no')->orderBy('id')->get();

        return Json::success([
            'header' => Arr::only($filter, ['supplier_code', 'delivery_no']) + ['delivery_date' => $recorded->first()?->delivery_date],
            'rows' => $rows->map(fn ($row) => [...$row->source_line, 'delivery_line_no' => $row->delivery_line_no,
                'material' => $materials->get($row->source_line['material_code'] ?? null)?->only('code', 'name', 'unit_of_measure', 'default_intake_mode'),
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
        $rawHeader = $input['header'] ?? Arr::except($input, 'rows');
        $header = Arr::only($rawHeader, ['supplier_code', 'delivery_no', 'delivery_date']);
        $locationCode = trim((string) ($rawHeader['location_code'] ?? $input['location_code'] ?? ''));
        $identities = Arr::only($header, ['supplier_code', 'delivery_no']);
        $rows = $this->receiptQuery($actor)->where($identities)->whereIn('delivery_line_no', array_column($input['rows'], 'delivery_line_no'));

        return DB::transaction(function () use ($rows, $header, $input, $actor, $locationCode) {
            $existing = (clone $rows)->count();
            $this->intake->registerDelivery($header, $input['rows'], $actor);
            $receipts = $rows->orderBy('delivery_line_no')->orderBy('id')->get();

            if ($locationCode !== '') {
                $location = ReceivingLocation::where('tenant_id', $actor->tenant_id)
                    ->where('code', $locationCode)->where('is_active', true)->where('is_quarantine', false)->with('warehouse')->first();
                if (! $location?->warehouse?->is_active || ! $location->warehouse->acceptsMaterials()) {
                    throw ValidationException::withMessages(['location_code' => '请选择或扫描有效的原料库位。']);
                }

                foreach ($receipts as $receipt) {
                    if ($receipt->canPutAway() && $receipt->put_away_at === null
                        && $receipt->purchaseOrderLine?->material?->tracking_type !== 'serial') {
                        $this->receiving->putAway($receipt, $receipt->putAwayLotNumber(), $locationCode, $actor);
                    }
                }

                $receipts = $rows->orderBy('delivery_line_no')->orderBy('id')->get();
            }

            $presented = $receipts->map($this->presentReceipt(...))->values();
            $summary = [
                'total' => $presented->count(),
                'put_away' => $presented->where('status', 'put_away')->count(),
                'pending_putaway' => $presented->where('status', 'pending_putaway')->count(),
                'pending_iqc' => $presented->where('status', 'pending_iqc')->count(),
                'held' => $presented->where('status', 'held')->count(),
            ];

            return Json::success([
                'header' => $header + ($locationCode !== '' ? ['location_code' => $locationCode] : []),
                'receipts' => $presented->all(),
                'summary' => $summary,
            ], $existing === $receipts->count() ? 200 : 201);
        }, 3);
    }

    public function receipts(ReceivingRequest $request): JsonResponse
    {
        $actor = $request->user();
        $filters = $request->validated();
        $query = $this->receiptQuery($actor);
        foreach (['supplier_code', 'delivery_no'] as $field) {
            $query->when(isset($filters[$field]), fn ($q) => $q->where($field, $filters[$field]));
        }
        $query->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($s) => $s->whereLike('delivery_no', '%'.$term.'%')
            ->orWhereLike('supplier_code', '%'.$term.'%')->orWhereLike('intake_code', '%'.$term.'%')
            ->orWhereHas('inspection', fn ($i) => $i->whereLike('lot_number', '%'.$term.'%'))
            ->orWhereHas('purchaseOrderLine', fn ($l) => $l->whereLike('order_no', '%'.$term.'%')
                ->orWhereLike('project_no', '%'.$term.'%')
                ->orWhereHas('material', fn ($m) => $m->whereLike('code', '%'.$term.'%')->orWhereLike('name', '%'.$term.'%')))
            ->orWhereHas('location', fn ($loc) => $loc->whereLike('code', '%'.$term.'%'))
            ->orWhereHas('stockDocument', fn ($doc) => $doc->whereLike('document_no', '%'.$term.'%'))));

        [$windowStart, $windowEnd] = $this->resolveReceiptDateWindow($filters);
        if ($windowStart !== null || $windowEnd !== null) {
            $query->where(function (Builder $w) use ($windowStart, $windowEnd) {
                $w->where(function (Builder $c) use ($windowStart, $windowEnd) {
                    if ($windowStart !== null) {
                        $c->where('created_at', '>=', $windowStart);
                    }
                    if ($windowEnd !== null) {
                        $c->where('created_at', '<=', $windowEnd);
                    }
                })->orWhere(function (Builder $p) use ($windowStart, $windowEnd) {
                    $p->whereNotNull('put_away_at');
                    if ($windowStart !== null) {
                        $p->where('put_away_at', '>=', $windowStart);
                    }
                    if ($windowEnd !== null) {
                        $p->where('put_away_at', '<=', $windowEnd);
                    }
                });
            });
        }

        $baseQuery = clone $query;
        $ready = $this->readyReceipts(clone $baseQuery)->select('purchase_receipts.id');
        $iqc = (clone $baseQuery)->whereNull('put_away_at')->whereNull('intake_hold')
            ->whereHas('inspection', fn ($i) => $i->where('status', Inspection::STATUS_PENDING))->select('purchase_receipts.id');

        $allCount = (clone $baseQuery)->count();
        $putAwayCount = (clone $baseQuery)->whereNotNull('put_away_at')->count();
        $pendingPutawayCount = (clone $baseQuery)->whereIn('id', $ready)->count();
        $pendingIqcCount = (clone $baseQuery)->whereIn('id', $iqc)->whereNotIn('id', $ready)->count();
        $counts = [
            'all' => $allCount,
            'pending_putaway' => $pendingPutawayCount,
            'pending_iqc' => $pendingIqcCount,
            'held' => max(0, $allCount - $putAwayCount - $pendingPutawayCount - $pendingIqcCount),
            'put_away' => $putAwayCount,
        ];

        $status = $filters['status'] ?? null;
        if ($status && $status !== 'all') {
            match ($status) {
                'put_away' => $query->whereNotNull('put_away_at'),
                'pending_putaway' => $query->whereIn('id', $ready),
                'pending_iqc' => $query->whereIn('id', $iqc)->whereNotIn('id', $ready),
                'held' => $query->whereNull('put_away_at')->whereNotIn('id', $ready)->whereNotIn('id', $iqc),
            };
        }

        return Json::page(
            $query->latest('id')->paginate($request->perPage(), page: $request->pageNumber()),
            $this->presentReceipt(...),
            [
                'counts' => $counts,
                'today_summary' => $this->todaySummary($actor),
                'bins' => $this->availableBins($actor->tenant_id),
            ],
        );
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

        return DB::transaction(function () use ($actor, $line, $data, $mode) {
            $standard = PurchaseIntakeStandard::create([
                'mode' => $mode,
                'certificate_name' => $data['certificate_name'] ?? null,
                'material_id' => $line->material_id,
                'revision' => $line->revision ?? '',
                'published_by_id' => $actor->id,
            ]);

            $payload = $standard->only('id', 'material_id', 'revision', 'mode', 'certificate_name', 'published_by_id');
            if (! empty($data['receipt_id'])) {
                $target = $this->receiptQuery($actor)->findOrFail($data['receipt_id']);
                $payload['applied'] = $target->intake_hold === 'standard_pending' && $target->purchase_order_line_id === $line->id;
                if ($payload['applied']) {
                    $this->intake->refreshStandard($target, $actor);
                }
                $payload['receipt'] = $this->presentReceipt($target->refresh());
            }

            return Json::success($payload, 201);
        }, 3);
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

    /**
     * Summarize pending electronic delivery lines imported for the queried PO so warehouse intake
     * can display synced delivery notes (e.g. SHD-xxxxxxxx) right from a PO lookup.
     *
     * @return array<int, array<string, mixed>>
     */
    private function electronicDeliveriesForOrder(?int $tenant, string $orderNo, ?string $supplierCode): array
    {
        $query = PurchaseDeliveryLine::where('tenant_key', $tenant ?? 0);
        if ($supplierCode !== null) {
            $query->where('supplier_code', $supplierCode);
        }

        $matching = $query->orderBy('delivery_no')->orderBy('delivery_line_no')->orderBy('id')->get()
            ->filter(fn (PurchaseDeliveryLine $line) => ($line->source_line['order_no'] ?? null) === $orderNo)
            ->values();

        if ($matching->isEmpty()) {
            return [];
        }

        $recorded = PurchaseReceipt::where('tenant_id', $tenant)
            ->whereIn('supplier_code', $matching->pluck('supplier_code')->unique()->all())
            ->whereIn('delivery_no', $matching->pluck('delivery_no')->unique()->all())
            ->get(['supplier_code', 'delivery_no', 'delivery_line_no'])
            ->mapWithKeys(fn (PurchaseReceipt $r) => [
                $r->supplier_code."\0".$r->delivery_no."\0".$r->delivery_line_no => true,
            ]);

        return $matching
            ->groupBy(fn (PurchaseDeliveryLine $line) => $line->supplier_code."\0".$line->delivery_no)
            ->map(function ($group) use ($recorded) {
                $first = $group->first();
                $pending = $group
                    ->reject(fn (PurchaseDeliveryLine $line) => $recorded->has(
                        $line->supplier_code."\0".$line->delivery_no."\0".$line->delivery_line_no
                    ))
                    ->map(fn (PurchaseDeliveryLine $line) => [
                        ...($line->source_line ?? []),
                        'delivery_line_no' => $line->delivery_line_no,
                        'snapshot_at' => $line->snapshot_at?->toIso8601String(),
                    ])
                    ->values();

                if ($pending->isEmpty()) {
                    return null;
                }

                return [
                    'delivery_no' => $first->delivery_no,
                    'supplier_code' => $first->supplier_code,
                    'snapshot_at' => $first->snapshot_at?->toIso8601String(),
                    'total_lines' => $group->count(),
                    'pending_lines' => $pending->count(),
                    'rows' => $pending->all(),
                ];
            })
            ->filter()
            ->sortBy('delivery_no')
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function availableBins(?int $tenant): array
    {
        return ReceivingLocation::where('tenant_id', $tenant)
            ->where('is_active', true)->where('is_quarantine', false)
            ->whereHas('warehouse', fn ($q) => $q->where('tenant_id', $tenant)->active()->forMaterials())
            ->with('warehouse:id,code,name')
            ->orderBy('code')
            ->orderBy('id')
            ->get(['id', 'code', 'name', 'warehouse_id', 'is_quarantine'])
            ->map(fn (ReceivingLocation $bin) => [
                'id' => $bin->id,
                'code' => $bin->code,
                'name' => $bin->name,
                'warehouse_id' => $bin->warehouse_id,
                'is_quarantine' => (bool) $bin->is_quarantine,
                'warehouse' => $bin->warehouse?->only('id', 'code', 'name'),
            ])
            ->all();
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function resolveReceiptDateWindow(array $filters): array
    {
        if (! empty($filters['date'])) {
            $day = Carbon::parse($filters['date'], config('app.timezone'));

            return [$day->copy()->startOfDay(), $day->copy()->endOfDay()];
        }

        if (! empty($filters['date_from']) || ! empty($filters['date_to'])) {
            $start = ! empty($filters['date_from'])
                ? Carbon::parse($filters['date_from'], config('app.timezone'))->startOfDay()
                : null;
            $end = ! empty($filters['date_to'])
                ? Carbon::parse($filters['date_to'], config('app.timezone'))->endOfDay()
                : null;

            return [$start, $end];
        }

        return match ($filters['range'] ?? null) {
            'today' => [now()->startOfDay(), now()->endOfDay()],
            '7d' => [now()->subDays(6)->startOfDay(), now()->endOfDay()],
            '30d' => [now()->subDays(29)->startOfDay(), now()->endOfDay()],
            default => [null, null],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function todaySummary(User $actor): array
    {
        $todayStart = now()->startOfDay();
        $todayEnd = now()->endOfDay();
        $tenantReceipts = PurchaseReceipt::where('tenant_id', $actor->tenant_id);
        // Use the same activity window as the ledger, counting a receipt only once.
        $todayReceived = (clone $tenantReceipts)->where(fn ($q) => $q
            ->whereBetween('created_at', [$todayStart, $todayEnd])->orWhereBetween('put_away_at', [$todayStart, $todayEnd]));
        $todayPutAway = (clone $tenantReceipts)->whereBetween('put_away_at', [$todayStart, $todayEnd]);

        $allReady = $this->readyReceipts(clone $tenantReceipts)->select('purchase_receipts.id');
        $allIqc = (clone $tenantReceipts)->whereNull('put_away_at')->whereNull('intake_hold')
            ->whereHas('inspection', fn ($i) => $i->where('status', Inspection::STATUS_PENDING))->select('purchase_receipts.id');
        $allTotal = (clone $tenantReceipts)->count();
        $allPutAway = (clone $tenantReceipts)->whereNotNull('put_away_at')->count();
        $allPendingPutaway = (clone $tenantReceipts)->whereIn('id', $allReady)->count();
        $allPendingIqc = (clone $tenantReceipts)->whereIn('id', $allIqc)->whereNotIn('id', $allReady)->count();

        return [
            'date' => now()->toDateString(),
            'received_lines' => (clone $todayReceived)->count(),
            'received_deliveries' => (clone $todayReceived)->get(['supplier_code', 'delivery_no'])
                ->unique(fn ($r) => $r->supplier_code."\0".$r->delivery_no)->count(),
            'received_qty' => PurchaseDeliveryIntakeService::decimal((float) ((clone $todayReceived)->sum('received_qty') ?? 0)),
            'put_away_lines' => (clone $todayPutAway)->count(),
            'put_away_qty' => PurchaseDeliveryIntakeService::decimal((float) ((clone $todayPutAway)->sum('received_qty') ?? 0)),
            'pending_putaway' => $allPendingPutaway,
            'pending_iqc' => $allPendingIqc,
            'held' => max(0, $allTotal - $allPutAway - $allPendingPutaway - $allPendingIqc),
        ];
    }

    private function receiptQuery(User $actor): Builder
    {
        return PurchaseReceipt::where('tenant_id', $actor->tenant_id)->with('inspection', 'intakeStandard', 'purchaseOrderLine.material', 'stockDocument', 'location.warehouse', 'receivedBy:id,name');
    }

    private function readyReceipts(Builder $query): Builder
    {
        return $query->whereNull('put_away_at')->whereNull('intake_hold')->whereNotNull('purchase_order_line_id')
            ->where(function ($q) {
                $q->where(fn ($ordinary) => $ordinary->whereNull('inspection_id')->where(fn ($std) => $std
                    ->where(fn ($fallback) => $fallback->whereNull('intake_standard_id')
                        ->where(fn ($mode) => $mode->whereNull('intake_mode')->orWhere('intake_mode', PurchaseIntakeStandard::MODE_ORDINARY)))
                    ->orWhereHas('intakeStandard', fn ($s) => $s->where('mode', PurchaseIntakeStandard::MODE_ORDINARY))))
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
            'material' => $line->material?->only('id', 'code', 'name', 'unit_of_measure', 'default_intake_mode'),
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
            'intake_mode' => $receipt->intakeStandard?->mode ?? $receipt->intake_mode,
            'lot_code' => $lot, 'label_url' => $lot ? '/operator/receiving/'.$receipt->id.'/label' : null,
            'status' => $status, 'receiving_state' => $state, 'can_put_away' => $status === 'pending_putaway',
            'putaway_batches' => array_values($receipt->putAwayBatches()), 'erp_reference' => $receipt->stockDocument?->erp_reference,
            'material' => $receipt->purchaseOrderLine?->material?->only('id', 'code', 'name', 'unit_of_measure', 'tracking_type', 'default_intake_mode'),
            'project_no' => $receipt->purchaseOrderLine?->project_no,
            'purchase_line_closed' => $receipt->purchaseOrderLine?->closed_at !== null,
            'location' => $receipt->location ? [
                'id' => $receipt->location->id,
                'code' => $receipt->location->code,
                'name' => $receipt->location->name,
                'warehouse_code' => $receipt->location->warehouse?->code,
                'warehouse_name' => $receipt->location->warehouse?->name,
            ] : null,
            'stock_document_no' => $receipt->stockDocument?->document_no,
            'document_no' => $receipt->stockDocument?->document_no,
            'received_by' => $receipt->receivedBy?->only('id', 'name'),
        ];
    }
}
