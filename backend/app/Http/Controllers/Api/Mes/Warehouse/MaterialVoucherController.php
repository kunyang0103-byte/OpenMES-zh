<?php

namespace App\Http\Controllers\Api\Mes\Warehouse;

use App\Exports\ErpMaterialPrepListExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Warehouse\VoucherRequest;
use App\Http\Requests\Api\Mes\Warehouse\WarehouseRequestMiddleware as Json;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\ExecutionMaterialVoucherLine;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Services\Erp\VoucherErpDispatchSyncService;
use App\Services\Execution\Execution;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Execution\MaterialHandoffService;
use App\Services\Execution\MaterialPrepListService;
use App\Services\Execution\MaterialVoucherPdfService;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\StepMaterials;
use App\Services\Execution\SubstituteApprovals;
use App\Services\Quality\MaterialLotStopService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

class MaterialVoucherController extends Controller
{
    public function __construct(
        private MaterialVoucherService $vouchers,
        private MaterialHandoffService $handoff,
        private SubstituteApprovals $approvals,
        private MaterialPrepListService $prepLists,
        private MaterialVoucherPdfService $pdf,
        private VoucherErpDispatchSyncService $erpDispatch,
    ) {}

    public function index(VoucherRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $query = $this->query($request->user());
        foreach (['voucher_type', 'work_order_id', 'warehouse_id', 'voucher_no'] as $field) {
            $query->when(isset($filters[$field]), fn ($q) => $q->where($field, $filters[$field]));
        }
        $query->when($filters['q'] ?? null, function ($q, $term) {
            $term = '%'.$term.'%';
            $q->where(fn ($s) => $s->whereLike('voucher_no', $term)->orWhereLike('erp_voucher_no', $term)
                ->orWhereHas('workOrder', fn ($o) => $o->whereLike('order_no', $term)->orWhereLike('erp_project_no', $term)
                    ->orWhereHas('erpJobs', fn ($j) => $j->whereLike('erp_job_no', $term)))
                ->orWhereHas('lines', fn ($l) => $l->whereLike('material_code', $term)->orWhereLike('material_name', $term)));
        });

        $counts = collect(VoucherRequest::STATUSES)
            ->mapWithKeys(fn ($status) => [$status => (clone $query)->where('status', $status)->count()])->all();
        $terminal = [Voucher::RECEIVED, Voucher::CLOSED, Voucher::CANCELLED];
        $counts['urgent'] = (clone $query)->where('priority', 'urgent')
            ->whereNotIn('status', $terminal)->count();

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        } elseif (! isset($filters['voucher_no'])) {
            $query->whereNotIn('status', ($filters['priority'] ?? null) === 'urgent' ? $terminal : [Voucher::CANCELLED]);
        }
        $page = $query->when($filters['priority'] ?? null, fn ($q, $priority) => $q->where('priority', $priority))
            ->with([
                'workOrder:id,order_no,status,line_id,planned_qty,erp_project_no', 'workOrder.erpJobs',
                'workOrder.line' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name'),
                'line' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name'),
                'warehouse' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name'),
            ])->withCount('lines')->orderByDesc('priority')->orderBy('requested_at')->orderBy('id')
            ->paginate($request->perPage(), page: $request->pageNumber());

        $names = $this->actorNames($request->user(), $page->getCollection());

        return Json::success(['vouchers' => $page->getCollection()->map(fn ($row) => $this->header($row, $names)), 'counts' => $counts], meta: [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]);
    }

    public function show(VoucherRequest $request, string $voucher): JsonResponse
    {
        return Json::success($this->detail($this->query($request->user())->findOrFail($voucher), $request->user()));
    }

    public function prepList(VoucherRequest $request, string $voucher): JsonResponse
    {
        $actor = $request->user();

        return Json::success($this->prepLists->build($this->query($actor)->findOrFail($voucher), $actor, $request->validated('mode', 'summary')));
    }

    public function exportPrepList(VoucherRequest $request, string $voucher): Response
    {
        $actor = $request->user();
        $list = $this->prepLists->build($this->query($actor)->findOrFail($voucher), $actor, $request->validated('mode', 'summary'));
        if ($request->validated('format') === 'pdf') {
            return $this->pdf->prepList($list);
        }
        $export = new ErpMaterialPrepListExport($list);
        $filename = 'erp-prep-list-'.((int) $list['voucher']['id']);
        if ($request->validated('format', 'xlsx') === 'csv') {
            return response()->streamDownload(function () use ($export) {
                $stream = fopen('php://output', 'wb');
                fwrite($stream, "\xEF\xBB\xBF");
                fputcsv($stream, $export->headings(), ',', '"', '');
                foreach ($export->array() as $row) {
                    fputcsv($stream, $row, ',', '"', '');
                }
                fclose($stream);
            }, $filename.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
        }

        return Excel::download($export, $filename.'.xlsx', null, ['Cache-Control' => 'private, no-store']);
    }

    public function outboundPdf(VoucherRequest $request, string $voucher): Response
    {
        $actor = $request->user();
        $voucher = $this->query($actor)->findOrFail($voucher);
        if ($voucher->status === Voucher::CANCELLED) {
            return Json::error(409, 'STATE_CONFLICT', '已取消的发料单不可打印出库单。');
        }

        return $this->pdf->outbound($voucher, $actor, $request->validated('transfer_ids'), $request->validated('disposition', 'inline'));
    }

    public function store(VoucherRequest $request): JsonResponse
    {
        $actor = $request->user();
        $input = $request->validated();
        $lines = collect($input['lines'])->map(function (array $line) {
            if (array_key_exists('revision', $line)) {
                $line['material_revision'] ??= $line['revision'];
            }
            if (isset($line['step'])) {
                $line['step_no'] ??= $line['step'];
            }

            return Arr::except($line, ['revision', 'step']);
        })->all();

        return DB::transaction(function () use ($actor, $input, $lines) {
            $order = Execution::order($input['work_order_id'], $actor);
            $materialIds = collect($lines)->pluck('material_id')->map(fn ($id) => (int) $id)->unique()->values();
            abort_unless(Material::where('tenant_id', $actor->tenant_id)->whereKey($materialIds->all())->count() === $materialIds->count(), 404);
            if (isset($input['release_id'])) {
                abort_unless((int) $input['release_id'] === $order->execution_release_id, 404);
            }
            $hasExplicitWarehouse = array_key_exists('warehouse_id', $input);
            $explicitWarehouseId = null;
            if ($hasExplicitWarehouse && $input['warehouse_id'] !== null) {
                $warehouse = Warehouse::where('tenant_id', $actor->tenant_id)->findOrFail((int) $input['warehouse_id']);
                Execution::require($warehouse->is_active && $warehouse->acceptsMaterials(), '指定的参考仓库未启用或不可存放原料。');
                $explicitWarehouseId = $warehouse->id;
            }
            $voucher = $this->vouchers->createProductionRequest($order, $lines, $actor,
                $input['notes'] ?? $input['reason'] ?? null, $input['priority'] ?? 'normal',
                $explicitWarehouseId, $hasExplicitWarehouse);

            return Json::success($this->detail($voucher, $actor), 201);
        });
    }

    public function batchIssue(VoucherRequest $request, string $voucher): JsonResponse
    {
        $actor = $request->user();
        $voucher = $this->query($actor)->findOrFail($voucher);
        $input = $request->validated();
        $approvalIds = collect($input['items'])->pluck('substitute_approval_id')->filter()->unique();
        if ($approvalIds->isNotEmpty()) {
            abort_unless(DB::table('execution_substitute_approvals')->where('tenant_id', $actor->tenant_id)
                ->whereIn('id', $approvalIds)->count() === $approvalIds->count(), 404);
        }
        $issuedIds = collect();
        $voucher = $this->vouchers->batchIssue($voucher, $input['items'], $input['reference'] ?? (string) Str::ulid(), $actor, $issuedIds);

        return $this->issueResponse($voucher, $actor, $issuedIds);
    }

    public function issue(VoucherRequest $request, string $voucher, string $line): JsonResponse
    {
        $actor = $request->user();
        $voucher = $this->query($actor)->findOrFail($voucher);
        $line = $voucher->lines()->where('tenant_id', $actor->tenant_id)->findOrFail($line);
        $input = $request->validated();
        if (isset($input['substitute_approval_id'])) {
            DB::table('execution_substitute_approvals')->where('tenant_id', $actor->tenant_id)
                ->where('id', $input['substitute_approval_id'])->firstOrFail();
        }
        $issuedIds = collect();
        $this->vouchers->issueLine($voucher, $line, $input, $actor, $issuedIds);

        return $this->issueResponse($voucher, $actor, $issuedIds);
    }

    private function issueResponse(Voucher $voucher, User $actor, Collection $issuedIds): JsonResponse
    {
        return Json::success([
            ...$this->detail($voucher->refresh(), $actor),
            'last_issued_transfer_ids' => $issuedIds->all(),
            'outbound_pdf_url' => '/api/mes/v1/warehouse/vouchers/'.$voucher->id.'/outbound-pdf'
                .($issuedIds->isEmpty() ? '' : '?transfer_ids='.$issuedIds->implode(',')),
        ]);
    }

    public function batchReceive(VoucherRequest $request, string $voucher): JsonResponse
    {
        $actor = $request->user();
        $voucher = $this->query($actor)->findOrFail($voucher);
        $result = $this->vouchers->batchReceive($voucher, $request->validated(), $actor);

        return Json::success([...$this->detail($voucher->refresh(), $actor), 'batch_result' => $result]);
    }

    public function receive(VoucherRequest $request, string $voucher, string $line): JsonResponse
    {
        $actor = $request->user();
        $voucher = $this->query($actor)->findOrFail($voucher);
        $line = $voucher->lines()->where('tenant_id', $actor->tenant_id)->findOrFail($line);
        $input = $request->validated();
        if (isset($input['transfer_id'])) {
            DB::table('execution_transfers')->where('work_order_id', $voucher->work_order_id)->where('voucher_line_id', $line->id)
                ->where('id', $input['transfer_id'])->firstOrFail();
        }
        $this->vouchers->receiveLine($voucher, $line, $input, $actor);

        return Json::success($this->detail($voucher->refresh(), $actor));
    }

    public function erpDispatches(VoucherRequest $request, string $voucher): JsonResponse
    {
        $actor = $request->user();
        $record = $this->query($actor)->findOrFail($voucher);

        return Json::success($this->erpDispatch->candidates($record, $actor, $request->validated('q')));
    }

    public function syncErpDispatches(VoucherRequest $request, string $voucher): JsonResponse
    {
        $actor = $request->user();
        $record = $this->query($actor)->findOrFail($voucher);
        $result = $this->erpDispatch->sync($record, $actor, $request->validated());
        $detail = $this->detail($record->refresh(), $actor);

        return Json::success([...$detail, ...$result, 'sync_batch' => collect($detail['erp_sync_batches'])->firstWhere('id', $result['sync_batch_id'])]);
    }

    public function rollbackErpDispatches(VoucherRequest $request, string $voucher): JsonResponse
    {
        $actor = $request->user();
        $record = $this->query($actor)->findOrFail($voucher);
        $this->erpDispatch->rollback($record, $actor, $request->validated('batch_id'), $request->validated('reason'));

        return Json::success($this->detail($record->refresh(), $actor));
    }

    public function stampErp(VoucherRequest $request, string $voucher): JsonResponse
    {
        $actor = $request->user();
        $voucher = $this->vouchers->stampErpVoucher($this->query($actor)->findOrFail($voucher), $request->validated(), $actor);

        return Json::success($this->detail($voucher, $actor));
    }

    public function close(VoucherRequest $request, string $voucher): JsonResponse
    {
        $actor = $request->user();
        $voucher = $this->vouchers->closeVoucher($this->query($actor)->findOrFail($voucher), $actor, $request->validated('exception_reason'));

        return Json::success($this->detail($voucher, $actor));
    }

    public function cancel(VoucherRequest $request, string $voucher): JsonResponse
    {
        $actor = $request->user();
        $voucher = $this->vouchers->cancelVoucher($this->query($actor)->findOrFail($voucher), $actor, $request->validated('reason'));

        return Json::success($this->detail($voucher, $actor));
    }

    public function supplement(VoucherRequest $request, string $transfer): JsonResponse
    {
        return $this->adjustTransfer($request, (int) $transfer, false);
    }

    public function writeOff(VoucherRequest $request, string $transfer): JsonResponse
    {
        return $this->adjustTransfer($request, (int) $transfer, true);
    }

    private function adjustTransfer(VoucherRequest $request, int $id, bool $writeOff): JsonResponse
    {
        $actor = $request->user();
        $input = $request->validated();

        return DB::transaction(function () use ($actor, $input, $id, $writeOff) {
            $transfer = $this->transfer($actor, $id);
            $order = Execution::order($transfer->work_order_id, $actor);
            $this->handoff->adjustDiscrepancy($order, $id, $input['lot'], (float) $input['quantity'],
                $input['reference'], $input['reason'], $actor, $writeOff);

            return Json::success($this->transfer($actor, $id));
        });
    }

    public function returnStock(VoucherRequest $request): JsonResponse
    {
        $actor = $request->user();
        $input = $request->validated();

        return DB::transaction(function () use ($actor, $input) {
            $transfer = $this->transfer($actor, $input['transfer_id']);
            $order = Execution::order($transfer->work_order_id, $actor);
            if (isset($input['voucher_id'])) {
                $voucher = $this->query($actor)->where('work_order_id', $order->id)->findOrFail($input['voucher_id']);
                $voucher->lines()->where('tenant_id', $actor->tenant_id)->findOrFail($transfer->voucher_line_id);
            }
            $query = DB::table('execution_returns')->where('transfer_id', $transfer->id)->where('reference', $input['reference']);
            $existing = $query->first();
            if ($existing && $existing->reason !== $input['reason']) {
                return Json::error(409, 'IDEMPOTENCY_MISMATCH', 'The return reference belongs to a different return.');
            }
            $this->handoff->returnMaterial($order, $transfer->id, $input['lot'], (float) $input['quantity'],
                $input['reference'], $input['reason'], $actor);

            return Json::success($query->firstOrFail(), $existing ? 200 : 201);
        });
    }

    private function extraQuery(User $actor): \Illuminate\Database\Query\Builder
    {
        return DB::table('execution_extra_requests')
            ->select('execution_extra_requests.*')
            ->addSelect([
                'material_code' => Material::withTrashed()->select('code')->where('tenant_id', $actor->tenant_id)
                    ->whereColumn('id', 'execution_extra_requests.material_id'),
                'material_name' => Material::withTrashed()->select('name')->where('tenant_id', $actor->tenant_id)
                    ->whereColumn('id', 'execution_extra_requests.material_id'),
            ])->whereIn('work_order_id', $this->orders($actor)->select('id'));
    }

    public function extraRequests(VoucherRequest $request): JsonResponse
    {
        $actor = $request->user();
        $query = $this->extraQuery($actor)
            ->when($request->validated('work_order_id'), fn ($q, $id) => $q->where('work_order_id', $id))
            ->when($request->validated('q'), fn ($q, $term) => $q->whereLike('reason', '%'.$term.'%'));
        match ($request->validated('status')) {
            'approved' => $query->whereNotNull('engineering_by')->whereNotNull('quality_by'),
            'pending' => $query->where(fn ($q) => $q->whereNull('engineering_by')->orWhereNull('quality_by')),
            default => null,
        };

        return Json::page($query->latest('id')->paginate($request->perPage(), page: $request->pageNumber()), $this->presentExtra(...));
    }

    public function createExtra(VoucherRequest $request): JsonResponse
    {
        $actor = $request->user();
        $input = $request->validated();

        return DB::transaction(function () use ($actor, $input) {
            $order = Execution::order($input['work_order_id'], $actor);
            Material::where('tenant_id', $actor->tenant_id)->findOrFail($input['material_id']);
            $this->handoff->extra($order, (int) $input['material_id'], (float) $input['quantity'], $input['reason'],
                $actor, $input['material_revision'] ?? null);
            $row = $this->extraQuery($actor)->where('work_order_id', $order->id)->latest('id')->firstOrFail();

            return Json::success($this->presentExtra($row), 201);
        });
    }

    public function approveExtra(VoucherRequest $request, string $id): JsonResponse
    {
        $actor = $request->user();
        $side = $request->validated('side');
        Execution::authorize($actor, $side === 'engineering' ? Execution::ENGINEER : Execution::QUALITY);

        return DB::transaction(function () use ($actor, $id, $side) {
            $query = $this->extraQuery($actor)->where('id', $id);
            $order = Execution::order($query->firstOrFail()->work_order_id, $actor);
            $this->handoff->approve($order, (int) $id, $side, $actor);

            return Json::success($this->presentExtra($query->firstOrFail()));
        });
    }

    public function substitutes(VoucherRequest $request): JsonResponse
    {
        $order = Execution::order($request->validated('work_order_id'), $request->user(), lock: false);
        $release = $request->validated('release_id') ?? $order->execution_release_id;
        abort_unless($release, 404);
        $rows = $this->approvals->list($order, (int) $release, (bool) $request->validated('include_inactive'))
            ->when($request->validated('q'), fn ($rows, $term) => $rows->filter(fn ($row) => mb_stripos($row->label, $term) !== false || mb_stripos($row->reason, $term) !== false));
        $page = new LengthAwarePaginator(
            $rows->forPage($request->pageNumber(), $request->perPage())->values(),
            $rows->count(), $request->perPage(), $request->pageNumber(),
        );

        return Json::page($page, $this->presentSubstitute(...));
    }

    public function createSubstitute(VoucherRequest $request): JsonResponse
    {
        $actor = $request->user();
        $input = $request->validated();
        $primary = $input['bom_line'];

        return DB::transaction(function () use ($actor, $input, $primary) {
            $order = Execution::order($input['work_order_id'], $actor);
            abort_unless($order->execution_release_id && (! isset($input['release_id']) || (int) $input['release_id'] === $order->execution_release_id), 404);
            // A long-term approval can be registered against any order on the same revision.
            DB::table('product_revisions')->where('id', $order->product_revision_id)->lockForUpdate()->firstOrFail();
            Material::where('tenant_id', $actor->tenant_id)->findOrFail($primary['material_id']);
            $this->approvals->register($order, $input + [
                'step_no' => $primary['step'], 'primary_material_id' => $primary['material_id'],
                'primary_revision' => $primary['revision'] ?? null,
            ], $actor);
            $row = $this->approvals->list($order, $order->execution_release_id, true)->first();

            return Json::success($this->presentSubstitute($row), 201);
        });
    }

    public function confirmSubstitute(VoucherRequest $request, string $id): JsonResponse
    {
        return $this->updateSubstitute($request, (int) $id, true);
    }

    public function revokeSubstitute(VoucherRequest $request, string $id): JsonResponse
    {
        return $this->updateSubstitute($request, (int) $id, false);
    }

    private function updateSubstitute(VoucherRequest $request, int $id, bool $confirm): JsonResponse
    {
        $actor = $request->user();
        $approval = DB::table('execution_substitute_approvals')->where('tenant_id', $actor->tenant_id)->where('id', $id)->firstOrFail();
        $candidates = $this->orders($actor)->where('product_revision_id', $approval->product_revision_id)->whereNotNull('execution_release_id')
            ->when($request->validated('work_order_id'), fn ($q, $orderId) => $q->whereKey($orderId))
            ->when($approval->temporary_release_id, fn ($q, $release) => $q->where('execution_release_id', $release));
        $candidate = $candidates->orderBy('id')->cursor()->first(fn ($order) => $this->approvals->list($order, $order->execution_release_id, true)->contains('id', $id));
        abort_unless($candidate, 404);

        return DB::transaction(function () use ($request, $actor, $id, $confirm, $candidate) {
            $order = Execution::order($candidate->id, $actor);
            if ($confirm) {
                $this->approvals->confirmQuality($order, $id, $request->validated('quality_reference'), $actor);
            } else {
                $this->approvals->revoke($order, $id, $request->validated('reason'), $actor);
            }
            $row = $this->approvals->list($order, $order->execution_release_id, true)->firstWhere('id', $id);

            return Json::success($this->presentSubstitute($row));
        });
    }

    private function orders(User $actor): Builder
    {
        return WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor);
    }

    private function query(User $actor): Builder
    {
        return Voucher::where('tenant_id', $actor->tenant_id)->whereIn('work_order_id', $this->orders($actor)->select('id'));
    }

    private function transfer(User $actor, int $id): object
    {
        return DB::table('execution_transfers')->where('id', $id)->whereIn('work_order_id', $this->orders($actor)->select('id'))->firstOrFail();
    }

    private function presentExtra(object $request): array
    {
        return [...(array) $request, 'status' => $request->engineering_by && $request->quality_by ? 'approved' : 'pending'];
    }

    private function presentSubstitute(object $row): array
    {
        return [...(array) $row, 'status' => match (true) {
            (bool) $row->revoked_at => 'revoked',
            $row->valid_until !== null && $row->valid_until < today()->toDateString() => 'expired',
            $row->requires_quality && ! $row->quality_by => 'pending_quality',
            (bool) $row->usable => 'active',
            default => 'inactive',
        }];
    }

    private function actorNames(User $actor, Collection $records): Collection
    {
        $ids = $records->flatMap(fn ($row) => [$row->requested_by ?? null, $row->issued_by ?? null,
            $row->received_by ?? null, $row->signed_by ?? null])->filter()->unique();

        return User::withTrashed()->where('tenant_id', $actor->tenant_id)->whereIn('id', $ids)->pluck('name', 'id');
    }

    private function header(Voucher $voucher, Collection $names): array
    {
        $voucher->loadMissing([
            'workOrder:id,order_no,status,line_id,planned_qty,erp_project_no',
            'workOrder.erpJobs',
            'warehouse' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name'),
        ]);

        return [
            ...$voucher->only('id', 'voucher_no', 'voucher_type', 'status', 'priority', 'work_order_id', 'line_id',
                'warehouse_id', 'execution_release_id', 'bad_part_case_id', 'serial_unit_id', 'notes', 'requested_by',
                'requested_at', 'issued_by', 'issued_at', 'received_by', 'received_at', 'erp_voucher_no', 'erp_sync_status',
                'erp_synced_at', 'erp_notes', 'cancelled_reason', 'exception_reason', 'created_at', 'updated_at', 'lines_count'),
            'requested_by_name' => $names->get($voucher->requested_by),
            'issued_by_name' => $names->get($voucher->issued_by),
            'received_by_name' => $names->get($voucher->received_by),
            'signed_by_name' => $names->get($voucher->received_by),
            'warehouse' => $voucher->warehouse?->only('id', 'code', 'name'),
            'work_order' => $voucher->workOrder ? [
                ...$voucher->workOrder->only('id', 'order_no', 'status', 'erp_project_no'),
                'planned_qty' => (int) $voucher->workOrder->planned_qty,
                'erp_job_nos' => $voucher->workOrder->erpJobs->pluck('erp_job_no')->all(),
            ] : null,
            'release_id' => $voucher->execution_release_id,
            'line' => $this->prepLists->voucherLine($voucher)?->only('id', 'code', 'name'),
        ];
    }

    private function detail(Voucher $voucher, User $actor): array
    {
        $lines = $voucher->lines()->where('tenant_id', $actor->tenant_id)->get();
        $trackingTypes = Material::withTrashed()->where('tenant_id', $actor->tenant_id)
            ->whereIn('id', $lines->pluck('material_id')->filter()->unique())->pluck('tracking_type', 'id');
        $transfers = DB::table('execution_transfers as t')->join('material_lots as l', 'l.id', '=', 't.material_lot_id')
            ->where('t.work_order_id', $voucher->work_order_id)->where('l.tenant_id', $actor->tenant_id)
            ->whereIn('t.voucher_line_id', $lines->modelKeys())->orderBy('t.id')->get(['t.*', 'l.lot_number as lot']);
        $returns = DB::table('execution_returns')->whereIn('transfer_id', $transfers->pluck('id'))->pluck('stock_document_id');
        $documents = StockDocument::where('tenant_id', $actor->tenant_id)->where('work_order_id', $voucher->work_order_id)
            ->whereIn('id', $transfers->pluck('stock_document_id')->merge($returns))->orderBy('id')
            ->get(['id', 'document_no', 'type', 'status', 'erp_reference', 'erp_synced_at', 'posted_at']);
        $badPart = $voucher->badPartCase()->where('tenant_id', $actor->tenant_id)->where('work_order_id', $voucher->work_order_id)
            ->first(['id', 'case_no', 'status']);
        $releaseId = $voucher->execution_release_id ?? $voucher->workOrder?->execution_release_id;
        $plan = $this->prepLists->frozenPlan($voucher, $releaseId);
        $perUnit = $this->vouchers->perUnitDecimilliunits($plan, $lines)
            ->map(fn ($qty) => $qty === null ? null : (string) BigDecimal::of($qty)->withPointMovedLeft(4));
        $approvals = $releaseId === null ? collect() : $this->approvals->list($voucher->workOrder, $releaseId);
        $names = $this->actorNames($actor, $transfers->concat([$voucher]));
        $header = $this->header($voucher, $names);
        $locations = $this->prepLists->stepLocations($voucher, $lines, $actor, $plan);
        $unknownLocation = ['step_name' => null, 'step_stage' => null, 'step_responsible' => null, 'workstations' => [], 'step_location' => null];
        $lots = $this->availableLots($voucher, $lines, $approvals, $actor);
        $writtenOff = $this->vouchers->writtenOffQuantities($voucher);
        $posted = $documents->where('type', StockDocument::TYPE_MATERIAL_ISSUE)->where('status', StockDocument::STATUS_POSTED)->keyBy('id');
        $transferLots = MaterialLot::where('tenant_id', $actor->tenant_id)
            ->whereIn('id', $transfers->pluck('material_lot_id'))->get()->keyBy('id');
        $signedLots = $transferLots->toBase()->only($transfers->whereNotNull('signed_at')->pluck('material_lot_id')->all());
        $blocked = $this->vouchers->receiptBlocks($transfers, $lines->keyBy('id'), $transferLots,
            $posted->map(fn () => $voucher->work_order_id), $actor);
        $maySign = Execution::can($actor, Execution::MATERIAL_SIGN) && ! in_array($voucher->status, [Voucher::CLOSED, Voucher::CANCELLED], true);
        $inventory = $signedLots->isEmpty() ? null : app(StepMaterials::class)->forOrder($voucher->workOrder);
        $consumables = $lines->pluck('is_consumable', 'id');
        foreach ($transfers as $row) {
            $row->issued_by_name = $names->get($row->issued_by);
            $row->signed_by_name = $names->get($row->signed_by);
            $row->auto_signed = (bool) ($row->auto_signed ?? false);
            $row->blocked_reason = $blocked[$row->id];
            $row->can_sign = $maySign && $row->blocked_reason === null;
            $lot = $signedLots->get($row->material_lot_id);
            $row->is_consumable = $consumables->get($row->voucher_line_id);
            $row->returnable_qty = $row->signed_at && $lot && $posted->has($row->stock_document_id)
                ? $this->handoff->returnable($voucher->workOrder, $lot, $row, $inventory) : 0;
        }
        $byLine = $transfers->groupBy('voucher_line_id');

        return [
            ...$header, 'lines_count' => $lines->count(), 'bad_part_case' => $badPart,
            'erp_sync_batches' => $this->erpDispatch->history($voucher, $actor),
            'approval_names' => $approvals->pluck('label', 'id'),
            'lines' => $lines->map(function ($line) use ($trackingTypes, $locations, $unknownLocation, $perUnit, $writtenOff, $lots, $byLine) {
                $deliveryStepNo = $line->issue_step_no ?? $line->step_no;
                $deliveryLocation = $deliveryStepNo === null ? $unknownLocation : ($locations[(int) $deliveryStepNo] ?? $unknownLocation);
                $installLocation = $line->step_no === null ? $unknownLocation : ($locations[(int) $line->step_no] ?? $unknownLocation);

                return [
                    ...$line->only('id', 'line_no', 'material_id', 'material_code', 'material_name', 'material_revision', 'step_no', 'issue_step_no', 'uom',
                        'qty_requested', 'qty_issued', 'qty_received', 'qty_returned', 'qty_discrepancy', 'discrepancy_reason', 'notes',
                        'supply_mode', 'is_consumable', 'requires_line_sign'),
                    'delivery_step_no' => $deliveryStepNo === null ? null : (int) $deliveryStepNo,
                    'install_step_name' => $installLocation['step_name'],
                    ...$this->lineTracking($line, $trackingTypes->get($line->material_id)),
                    ...$deliveryLocation,
                    'per_unit_qty' => $perUnit->get($line->id),
                    'qty_written_off' => $writtenOff->get($line->id, '0.0000'),
                    'over_issued_qty' => (string) BigDecimal::max(0, BigDecimal::of($line->qty_issued ?? '0')
                        ->minus($writtenOff->get($line->id, '0.0000'))
                        ->minus($line->qty_returned ?? '0')
                        ->minus($line->qty_requested ?? '0'))
                        ->toScale(4, RoundingMode::HalfUp),
                    'available_lots' => $lots->get($line->id, []),
                    'execution_transfers' => $byLine->get($line->id, collect()),
                ];
            }),
            'execution_transfers' => $transfers, 'stock_documents' => $documents,
        ];
    }

    private function lineTracking(ExecutionMaterialVoucherLine $line, ?string $liveTracking): array
    {
        $materialTracking = $line->tracking_type ?? $liveTracking;
        $capture = $line->capture_mode ?? $materialTracking;

        return ['tracking_type' => $capture, 'capture_mode' => $capture, 'material_tracking_type' => $materialTracking];
    }

    private function availableLots(Voucher $voucher, Collection $lines, Collection $approvals, User $actor): Collection
    {
        $candidates = MaterialLot::where('tenant_id', $actor->tenant_id)->where('status', MaterialLot::STATUS_RELEASED)
            ->where(fn ($q) => $q->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', today()))
            ->where('quantity_available', '>', 0)->whereNotIn('id', MaterialLotStopService::stoppedLots())
            ->whereHas('material', fn ($q) => $q->where('tenant_id', $actor->tenant_id)->where('is_active', true))
            ->whereHas('warehouse', fn ($q) => $q->where('tenant_id', $actor->tenant_id)->active()->forIssuableMaterials())
            ->with(['material:id,tracking_type', 'warehouse:id,code,name'])
            ->withSum(['warehouseStocks as warehouse_balance' => fn ($q) => $q->where('warehouse_stocks.tenant_id', $actor->tenant_id)
                ->whereColumn('warehouse_stocks.material_id', 'material_lots.material_id')
                ->whereColumn('warehouse_stocks.warehouse_id', 'material_lots.warehouse_id')], 'quantity')
            ->whereIn('material_id', $lines->pluck('material_id')->merge($approvals->pluck('actual_material_id')))
            ->when($voucher->warehouse_id, fn ($q, $warehouseId) => $q->orderByRaw('case when warehouse_id = ? then 0 else 1 end', [$warehouseId]))
            ->orderBy('received_at')->orderBy('id')->get()->where('warehouse_balance', '>', 0);
        $locations = MaterialHandoffService::issueLocations($candidates, $actor->tenant_id);
        $lots = $candidates->filter(fn ($lot) => $locations->has($lot->id))->values();
        $candidates = $lots->groupBy('material_id');
        $pools = app(LotSerialRegistry::class)->poolsForLots($actor->tenant_id, $lots, $lines);

        return $lines->mapWithKeys(function ($line) use ($candidates, $locations, $approvals, $pools) {
            $approved = $approvals->where('primary_material_id', $line->material_id)
                ->whereStrict('primary_revision', $line->material_revision)->where('step_no', $line->step_no);
            $matches = $candidates->get($line->material_id, collect())->merge(
                $approved->pluck('actual_material_id')->unique()->flatMap(fn ($id) => $candidates->get($id, collect())),
            )->unique('id');
            $lots = $matches->map(function (MaterialLot $lot) use ($line, $locations, $approved, $pools) {
                $revision = $locations[$lot->id]['revision'];
                $primary = $lot->material_id === $line->material_id && $revision === $line->material_revision;
                $substitutes = $approved->where('actual_material_id', $lot->material_id)->whereStrict('actual_revision', $revision)->pluck('id')->values();
                if (! $primary && $substitutes->isEmpty()) {
                    return null;
                }

                return [
                    ...$lot->only('id', 'lot_number', 'material_id', 'warehouse_id', 'supplier_lot_no'),
                    'warehouse_code' => $lot->warehouse?->code,
                    'warehouse_name' => $lot->warehouse?->name,
                    'quantity_available' => min((float) $lot->quantity_available, (float) $lot->warehouse_balance),
                    'tracking_type' => $lot->material?->tracking_type,
                    'registered_serial_count' => $pools[$lot->id]['available_registered'] ?? 0,
                    'free_serial_count' => $pools[$lot->id]['free_serials'] ?? 0,
                    'serial_deficit' => $pools[$lot->id]['serial_deficit'] ?? 0,
                    'revision' => $revision, 'substitute_approval_ids' => $substitutes,
                ];
            })->filter()->values();

            return [$line->id => $lots];
        });
    }
}
