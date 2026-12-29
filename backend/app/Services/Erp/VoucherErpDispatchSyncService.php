<?php

namespace App\Services\Erp;

use App\Models\AuditLog;
use App\Models\ExecutionBadPartCase;
use App\Models\ExecutionErpVoucherSyncBatch as Batch;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\ExecutionMaterialVoucherLine as VoucherLine;
use App\Models\LinesideBalance;
use App\Models\LinesideMovement;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Models\WorkOrderErpJob;
use App\Services\Execution\Execution;
use App\Services\Execution\LinesideWarehouseService;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Execution\MaterialHandoffService;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\WorkOrderPlanService;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Warehouse\StockDocumentService;
use App\Support\InspectionPermissions;
use App\Support\Units\UnitNormalizer;
use Brick\Math\BigDecimal;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VoucherErpDispatchSyncService
{
    private const BLOCKED = '本批物料已被在制整机投用或进入坏件流程，无法一键回退，请先撤销误绑或走退料流程。';

    private const INCOMPLETE = '本批发料记录、凭据或库存单据不完整，无法一键回退。';

    private const ALREADY_SYNCED = '本行发料单据已同步 ERP 或已关联独立 ERP 凭证';

    private const NOTHING_TO_RECONCILE = '所选物料的发料单据均已完成 ERP 同步或已关联独立 ERP 凭证，无需重复关联。';

    public function __construct(
        private ErpDispatchBridgeService $bridge,
        private ErpMaterialDispatchService $dispatches,
        private MaterialVoucherService $vouchers,
        private MaterialHandoffService $handoff,
        private LinesideWarehouseService $lineside,
        private LotSerialRegistry $registry,
        private StockDocumentService $stock,
    ) {}

    private function canRead(User $actor): bool
    {
        $tenant = (string) config('execution.erp_read_tenant');

        return Execution::can($actor, InspectionPermissions::RECEIVE)
            && (! ctype_digit($tenant) || (int) $tenant === ($actor->tenant_id ?? 0));
    }

    private function open(Voucher $voucher): bool
    {
        return ! in_array($voucher->status, [Voucher::CLOSED, Voucher::CANCELLED], true);
    }

    private function context(Voucher $voucher, bool $lock = false): array
    {
        $lines = $voucher->lines()->where('tenant_id', $voucher->tenant_id)->reorder()
            ->orderByRaw('case when coalesce(issue_step_no, step_no) is null then 1 else 0 end')
            ->orderByRaw('coalesce(issue_step_no, step_no)')->orderBy('step_no')->orderBy('line_no')->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $pending = $this->dispatches->pendingQuantities($voucher, $lines);
        $hasPending = $pending->contains(fn ($qty) => $qty->isPositive());
        $mode = $hasPending && $voucher->voucher_type !== Voucher::EMERGENCY_REISSUE ? 'import' : 'reconcile';

        return [$lines, $pending, $mode, $hasPending];
    }

    private function unclaimed(?int $tenant, array $rows): Collection
    {
        $taken = [];
        foreach (array_chunk(array_column($rows, 'external_reference'), 500) as $keys) {
            $claims = DB::table('execution_erp_dispatch_claims')->where('tenant_key', $tenant ?? 0)
                ->whereIn('erp_external_key', $keys)->pluck('erp_external_key');
            $existing = DB::table('execution_transfers as t')->join('work_orders as wo', 'wo.id', '=', 't.work_order_id')
                ->where('wo.tenant_id', $tenant)->whereIn('t.erp_external_key', $keys)->pluck('t.erp_external_key');
            foreach ($claims->concat($existing) as $key) {
                $taken[$key] = true;
            }
        }

        return collect($rows)->reject(fn ($row) => isset($taken[$row['external_reference']]))->values();
    }

    public function candidates(Voucher $voucher, User $actor, ?string $search): array
    {
        abort_unless($this->canRead($actor), 403);
        $source = $this->bridge->voucherRows($warnings);
        $order = $voucher->workOrder;
        [$lines, $pending, $mode, $hasPending] = $this->context($voucher);
        $rows = $this->unclaimed($actor->tenant_id, $source ?? []);
        $groups = $rows->groupBy(Batch::groupKey(...));
        $search = trim((string) $search);
        if ($search !== '') {
            $groups = $groups->filter(fn ($group) => $group->contains(fn ($row) => collect(Arr::only($row, [
                'erp_voucher_no', 'erp_job_no', 'erp_project_no', 'material_code', 'lot_number', 'external_reference', 'erp_transaction_id',
            ]))->contains(fn ($value) => mb_stripos($value, $search) !== false)));
        }
        $candidates = $this->preview($voucher, $order, $actor, $lines, $pending, $mode, $groups);
        $exact = $candidates->where('match_type', 'exact');
        $auto = $warnings === [] && $search === '' && $this->open($voucher) && $mode === 'import' && $exact->count() === 1
            && ! $candidates->contains('match_type', 'suggested') && $exact->first()['total_row_count'] <= 200
            && $exact->first()['eligible_row_count'] === $exact->first()['total_row_count']
            && $this->canImportAll($order, $voucher, $lines, $pending, $exact->first()['rows']);

        return [
            'configured' => $source !== null, 'message' => $source === null ? '尚未配置 ERP 发料只读数据源。' : ($warnings[0] ?? null),
            'warnings' => $warnings,
            'recommended_mode' => $mode, 'has_pending_issue' => $hasPending,
            'voucher_has_erp_jobs' => $order->erpJobs->isNotEmpty(),
            'auto_sync_candidate_group_key' => $auto ? $exact->first()['group_key'] : null,
            'candidates' => $candidates->all(), 'sync_batches' => $this->history($voucher, $actor),
        ];
    }

    private function preview(Voucher $voucher, WorkOrder $order, User $actor, Collection $lines, Collection $pending, string $mode, Collection $groups): Collection
    {
        $rows = $groups->collapse();
        $stampable = $mode === 'reconcile' ? $this->stampableDocuments($voucher, $lines, false) : collect();
        $jobs = $order->erpJobs->pluck('erp_job_no');
        $other = WorkOrderErpJob::where('tenant_key', $order->tenant_id ?? 0)->where('work_order_id', '!=', $order->id)
            ->whereIn('erp_job_no', $rows->pluck('erp_job_no')->filter(fn ($job) => filled($job))->uniqueStrict())
            ->whereHas('workOrder', fn ($q) => $q->where('tenant_id', $order->tenant_id)->where('status', '!=', WorkOrder::STATUS_CANCELLED))
            ->pluck('work_order_id', 'erp_job_no');
        $visible = WorkOrder::where('tenant_id', $order->tenant_id)->forUser($actor)->whereKey($other->values()->all())->pluck('order_no', 'id');
        $materials = Material::where('tenant_id', $order->tenant_id)
            ->whereIn('code', $rows->pluck('material_code')->uniqueStrict())->get()->keyBy('code');
        $lots = MaterialLot::where('tenant_id', $order->tenant_id)->whereIn('lot_number', $rows->pluck('lot_number')->uniqueStrict())
            ->get()->keyBy('lot_number');
        $stopped = MaterialLotStopService::stoppedLots()->whereIntegerInRaw('l.material_lot_id', $lots->modelKeys())
            ->pluck('l.material_lot_id')->flip();
        $warehouses = Warehouse::where('tenant_id', $order->tenant_id)->active()->forMaterials()->get(['code', 'erp_code']);
        $codes = $warehouses->pluck('code')->concat($warehouses->pluck('erp_code'));
        $units = UnitNormalizer::forCurrentTenant();
        $candidates = [];
        foreach ($groups as $key => $group) {
            $first = $group->first();
            $groupJobs = $group->pluck('erp_job_no')->filter(fn ($job) => filled($job))->uniqueStrict();
            $job = $groupJobs->count() === 1 ? $groupJobs->first() : null;
            $occupied = $groupJobs->map(fn ($job) => $other->get($job))->filter()->first();
            $foreignOrder = $group->pluck('work_order_no')->first(fn ($no) => filled($no) && $no !== $order->order_no);
            $exact = $group->contains(fn ($row) => ($row['work_order_no'] ?? null) === $order->order_no
                || (isset($row['erp_job_no']) && ($jobs->containsStrict($row['erp_job_no'])
                    || in_array($row['erp_job_no'], [$order->order_no, $order->external_ref], true))));
            $project = filled($order->erp_project_no) && $group->pluck('erp_project_no')->containsStrict($order->erp_project_no);
            $remaining = clone $pending;
            $details = [];
            $count = 0;
            $allocation = $mode === 'import' ? ErpMaterialDispatchService::orderedVoucherRows($group->all()) : $group;
            foreach ($allocation as $row) {
                $material = $materials->get($row['material_code']);
                $matches = $lines->whereStrict('material_code', $row['material_code']);
                $count += (int) $matches->isNotEmpty();
                $versions = $matches->when(isset($row['material_revision']), fn ($q) => $q->whereStrict('material_revision', $row['material_revision']));
                $line = $versions->first(fn ($line) => $mode === 'import'
                    ? $remaining[$line->id]->isPositive() : $stampable->has($line->id))
                    ?? $versions->first(fn ($line) => (float) $line->qty_issued > 0) ?? $versions->first();
                $lot = $lots->get($row['lot_number']);
                $revision = $lot ? $this->handoff->revision($lot) : null;
                $reason = match (true) {
                    $mode === 'import' && $voucher->execution_release_id !== $order->execution_release_id => '发料单与当前工单下达版本不一致',
                    $matches->isEmpty() => '物料不在本发料单',
                    ! $line, $versions->pluck('material_revision')->uniqueStrict()->count() > 1 => '版本不一致或未指定唯一版本',
                    ! $material || $line->material_id !== $material->id => '物料主数据不匹配',
                    isset($row['unit_of_measure']) && ! $units->same($row['unit_of_measure'], $material->unit_of_measure) => '计量单位不一致',
                    $mode === 'reconcile' && (float) $line->qty_issued <= 0 => '本行尚未发料',
                    $mode === 'reconcile' => $stampable->has($line->id) ? null : self::ALREADY_SYNCED,
                    ! $material->is_active => '物料已停用',
                    isset($row['warehouse_code']) && ! $codes->containsStrict($row['warehouse_code']) => '指定的原料仓不存在或未启用',
                    $lot && $lot->material_id !== $material->id => '发料批次已属于其他物料',
                    $lot && (! in_array($lot->status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)
                        || $lot->isExpired() || $stopped->has($lot->id)) => '发料批次已停用、过期或未放行',
                    $revision !== null && $revision !== $line->material_revision => '批次版本不一致',
                    count($row['serials'] ?? []) > (float) $row['quantity'] => '零件 SN 数量超过实发量',
                    default => null,
                };
                $available = $line ? (string) $remaining[$line->id] : null;
                if ($mode === 'import' && ! $reason) {
                    try {
                        $slices = $this->dispatches->allocate($versions, BigDecimal::of((string) $row['quantity']), $remaining);
                        foreach ($slices as $slice) {
                            $id = $slice['line']->id;
                            $remaining[$id] = $remaining[$id]->minus($slice['quantity']);
                        }
                    } catch (ValidationException) {
                        $reason = '超出本行待发量';
                    }
                }
                $details[] = [
                    'external_reference' => $row['external_reference'], 'material_code' => $row['material_code'],
                    'material_name' => $material?->name ?? $line?->material_name, 'material_revision' => $row['material_revision'] ?? $line?->material_revision,
                    'lot_number' => $row['lot_number'], 'quantity' => $row['quantity'],
                    'unit_of_measure' => $row['unit_of_measure'] ?? $material?->unit_of_measure,
                    'warehouse_code' => $row['warehouse_code'] ?? null, 'issued_at' => $row['issued_at'] ?? null,
                    'serials_count' => count($row['serials'] ?? []), 'matched_line_id' => $line?->id,
                    'matched_line_no' => $line?->line_no, 'line_pending_qty' => $available,
                    'eligible' => $reason === null, 'ineligible_reason' => $reason,
                ];
            }
            $match = match (true) {
                $occupied !== null || $foreignOrder !== null => 'other',
                $exact => 'exact',
                $project || $count > 0 => 'suggested',
                default => 'other',
            };
            $candidates[] = [
                'group_key' => $key, 'label' => $first['erp_voucher_no'] ?? $job ?? $first['erp_transaction_id'] ?? $first['external_reference'],
                'match_type' => $match, 'erp_voucher_no' => $first['erp_voucher_no'] ?? null, 'erp_job_no' => $job,
                'erp_project_no' => $project ? $order->erp_project_no : ($first['erp_project_no'] ?? null),
                'issued_at' => $group->max('issued_at'), 'matched_line_count' => $count, 'total_row_count' => count($details),
                'eligible_row_count' => count(array_filter(array_column($details, 'eligible'))),
                'other_work_order_no' => $occupied ? $visible->get($occupied, '（无查看权限）') : $foreignOrder,
                'can_bind_erp_job' => $job !== null && ! $occupied && ! $jobs->containsStrict($job),
                'rows' => $details, 'project_match' => $project,
            ];
        }

        $rank = ['exact' => 0, 'suggested' => 1, 'other' => 2];

        return collect($candidates)->sortBy([
            fn ($a, $b) => $rank[$a['match_type']] <=> $rank[$b['match_type']], ['project_match', 'desc'], ['matched_line_count', 'desc'], ['issued_at', 'desc'],
        ])->values();
    }

    private function canImportAll(WorkOrder $order, Voucher $voucher, Collection $lines, Collection $pending, array $rows): bool
    {
        if (! $order->execution_release_id || $order->execution_release_id !== $voucher->execution_release_id
            || DB::table('execution_transfers')->where('work_order_id', $order->id)
                ->whereIn('reference', array_column($rows, 'external_reference'))->exists()) {
            return false;
        }
        $plan = Execution::plan($order->execution_release_id);
        try {
            $this->dispatches->assertCanIssue($order);
            foreach (collect($rows)->groupBy(fn ($row) => Execution::json([$row['material_code'], $row['material_revision']])) as $group) {
                $line = $lines->find($group->first()['matched_line_id']);
                $matches = $lines->whereStrict('material_id', $line->material_id)->whereStrict('material_revision', $line->material_revision);
                $quantity = $group->reduce(fn ($sum, $row) => $sum->plus((string) $row['quantity']), BigDecimal::zero());
                $slices = $this->dispatches->allocate($matches, $quantity, $pending);
                $this->dispatches->verifyCapacity($order, $plan, $slices, $quantity);
            }
        } catch (ValidationException) {
            return false;
        }

        return true;
    }

    public function sync(Voucher $voucher, User $actor, array $input): array
    {
        abort_unless($this->canRead($actor), 403);
        // Read outside the write transaction. Never let a slow feed hold a work order or lot lock.
        $source = $this->bridge->voucherRows();
        Execution::require($source !== null, '尚未配置 ERP 发料只读数据源。');
        $selected = collect($source)->filter(fn ($row) => Batch::groupKey($row) === $input['group_key']
            && in_array($row['external_reference'], $input['external_references'], true))->values();
        Execution::require($selected->count() === count($input['external_references']), 'ERP 发料单或所选凭据已变更，请刷新后重试。');

        return $this->lineside->transaction(function () use ($voucher, $actor, $input, $selected) {
            [$order, $voucher] = $this->vouchers->lockVoucher($voucher, $actor);
            Execution::require($this->open($voucher) && $order->status !== WorkOrder::STATUS_CANCELLED, '已关闭或取消的单据不能同步 ERP 发料。');
            $available = $this->unclaimed($actor->tenant_id, $selected->all());
            $taken = $selected->pluck('external_reference')->diff($available->pluck('external_reference'))->first();
            Execution::require($taken === null, "ERP 发料凭据 {$taken} 已被其他工单认领，请刷新后重试。");
            [$lines, $pending, $mode] = $this->context($voucher, true);
            Execution::require(($input['mode'] ?? $mode) === $mode, $mode === 'reconcile'
                ? '当前发料单仅可关联 ERP 凭证，不能重复发料。' : '本单仍有待发量，请使用发料导入模式。');
            $group = $this->preview($voucher, $order, $actor, $lines, $pending, $mode, $selected->groupBy(Batch::groupKey(...)))->sole();
            Execution::require(! collect($group['rows'])->every(fn ($row) => $row['ineligible_reason'] === self::ALREADY_SYNCED),
                self::NOTHING_TO_RECONCILE);
            foreach ($group['rows'] as $row) {
                Execution::require($row['eligible'], $row['material_code'].'：'.$row['ineligible_reason']);
            }
            $match = $group['match_type'] === 'other' ? 'manual' : $group['match_type'];
            $batch = Batch::start($voucher, $selected->all(), $mode, $match, $actor, ['synced_notes' => $input['notes'] ?? null]);
            foreach ($selected->pluck('external_reference')->sort(SORT_STRING) as $reference) {
                $this->dispatches->claim($order, $reference, $batch);
            }
            if ($input['bind_erp_job'] ?? false) {
                Execution::require($group['can_bind_erp_job'], '该 ERP 任务号为空、已绑定或已被其他工单占用。');
                $job = $group['erp_job_no'];
                app(WorkOrderPlanService::class)->assertUniqueErpJobs([$job], $order->tenant_id ?? 0, $order->id);
                $binding = $order->erpJobs()->create([
                    'tenant_id' => $order->tenant_id, 'tenant_key' => $order->tenant_id ?? 0,
                    'erp_job_no' => $job, 'sort_order' => ($order->erpJobs->max('sort_order') ?? -1) + 1,
                ]);
                $batch->update(['bound_erp_job_no' => $job,
                    'previous_voucher_erp_state' => [...$batch->previous_voucher_erp_state, 'binding_id' => $binding->id]]);
            }
            $lots = [];
            if ($mode === 'import') {
                $results = $this->dispatches->dispatchToVoucher($order, $voucher, $batch, $selected->all());
                ErpReadSyncService::trackImportedLots($lots, 'material_dispatch', $results);
            } else {
                $this->reconcile($voucher, $batch, $lines, $group['rows']);
            }
            $voucher->update(['erp_voucher_no' => $batch->erp_voucher_no, 'erp_notes' => $input['notes'] ?? $voucher->erp_notes]);
            $this->audit($batch, $actor, $voucher, 'voucher_erp_dispatch_sync', $batch->previous_voucher_erp_state);
            $missing = $this->registry->missingSerialSummaryForLots($actor->tenant_id, array_keys($lots), $lots);

            return [
                'sync_batch_id' => $batch->id, 'missing_serial_lots' => $missing,
                'missing_serial_summary' => ['lot_count' => count($missing), 'total_missing' => array_sum(array_column($missing, 'missing_count'))],
            ];
        }, 3);
    }

    /** Group the same eligible issue documents by line for the preview and the locked write. */
    private function stampableDocuments(Voucher $voucher, Collection $lines, bool $lock): Collection
    {
        $lineIds = DB::table('execution_transfers')->where('work_order_id', $voucher->work_order_id)
            ->whereIn('voucher_line_id', $lines->modelKeys())->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())
            ->pluck('voucher_line_id', 'stock_document_id');

        return StockDocument::where('tenant_id', $voucher->tenant_id)->where('work_order_id', $voucher->work_order_id)
            ->whereIn('id', $lineIds->keys())->where('type', StockDocument::TYPE_MATERIAL_ISSUE)->where('status', StockDocument::STATUS_POSTED)
            ->whereNull('erp_synced_at')->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get()
            ->filter(fn ($doc) => blank($doc->erp_reference) || (($doc->voucher_erp_stamp['voucher_id'] ?? null) === $voucher->id
                && ($doc->voucher_erp_stamp['reference'] ?? null) === $doc->erp_reference))
            ->groupBy(fn ($doc) => $lineIds[$doc->id]);
    }

    private function reconcile(Voucher $voucher, Batch $batch, Collection $lines, array $rows): void
    {
        $matched = $lines->filter(fn ($line) => collect($rows)->contains(fn ($row) => $row['material_code'] === $line->material_code
            && $row['material_revision'] === $line->material_revision));
        $documents = $this->stampableDocuments($voucher, $matched, true);
        // An independent acknowledgement can occur between the preview and the document locks.
        if ($documents->isNotEmpty()) {
            Execution::require(collect($rows)->every(fn ($row) => $documents->has($row['matched_line_id'])),
                '部分所选物料的 ERP 关联状态已发生变化，请刷新后重试。');
        }
        $previous = [];
        foreach ($documents->collapse() as $document) {
            $previous[$document->id] = $document->only(['erp_reference', 'voucher_erp_stamp', 'erp_synced_at']);
            // Eloquent clears a stamp on any unrelated change to the ERP reference or acknowledgement.
            StockDocument::whereKey($document->id)->update([
                'erp_reference' => $batch->erp_voucher_no, 'erp_synced_at' => $batch->synced_at,
                'voucher_erp_stamp' => Execution::json(['voucher_id' => $voucher->id, 'reference' => $batch->erp_voucher_no, 'batch_id' => $batch->id]),
            ]);
        }
        Execution::require($previous !== [], self::NOTHING_TO_RECONCILE);
        $batch->update(['stock_document_ids' => array_keys($previous),
            'previous_voucher_erp_state' => [...$batch->previous_voucher_erp_state, 'stock_documents' => $previous]]);
        $pending = $this->dispatches->hasUnsyncedDocuments($voucher);
        $voucher->update(['erp_sync_status' => $pending ? 'pending' : 'posted', 'erp_synced_at' => $pending ? null : $batch->synced_at]);
    }

    private function audit(Batch $batch, User $actor, Voucher $voucher, string $action, array $before): void
    {
        AuditLog::create([
            'tenant_id' => $actor->tenant_id, 'user_id' => $actor->id, 'entity_type' => Voucher::class,
            'entity_id' => $voucher->id, 'action' => $action, 'before_state' => $before,
            'after_state' => [...Batch::voucherState($voucher), 'batch_id' => $batch->id, 'mode' => $batch->mode,
                'external_references' => $batch->external_references, 'transfer_ids' => $batch->transfer_ids,
                'stock_document_ids' => $batch->stock_document_ids, 'bound_erp_job_no' => $batch->bound_erp_job_no,
                'rollback_reason' => $batch->rollback_reason],
        ]);
    }

    public function history(Voucher $voucher, User $actor): array
    {
        $batches = Batch::where('tenant_key', $actor->tenant_id ?? 0)->where('voucher_id', $voucher->id)
            ->where('work_order_id', $voucher->work_order_id)->latest('id')->limit(20)->get();
        if ($batches->isEmpty()) {
            return [];
        }
        $names = User::withTrashed()->where('tenant_id', $actor->tenant_id)
            ->whereIn('id', $batches->pluck('synced_by')->concat($batches->pluck('rolled_back_by'))->filter()->unique())->pluck('name', 'id');

        return $batches->map(function (Batch $batch) use ($voucher, $actor, $names) {
            $blocked = null;
            $numbers = [$voucher->voucher_no];
            try {
                Execution::require($batch->rolled_back_at === null, '该同步批次已回退。');
                Execution::require($this->canRead($actor), '当前账号无权回退此批次。');
                $plan = $this->rollbackPlan($voucher, $voucher->workOrder, $batch, false);
                $numbers = $plan['vouchers']->pluck('voucher_no')->all();
            } catch (ValidationException $error) {
                $blocked = collect($error->errors())->flatten()->first();
            }

            return [
                ...$batch->only('id', 'mode', 'match_type', 'erp_voucher_no', 'erp_job_no', 'erp_project_no',
                    'bound_erp_job_no', 'external_references', 'synced_at', 'rolled_back_at', 'rollback_reason'),
                'snapshot_rows' => array_map(fn ($row) => [
                    ...Arr::only($row, ['material_code', 'material_revision', 'lot_number', 'quantity', 'unit_of_measure',
                        'external_reference', 'erp_job_no', 'warehouse_code', 'issued_at']),
                    'serials_count' => count($row['serials'] ?? []),
                ], $batch->snapshot_rows),
                'transfer_count' => count($batch->transfer_ids), 'voucher_nos' => $numbers,
                'synced_by_name' => $names->get($batch->synced_by), 'rolled_back_by_name' => $names->get($batch->rolled_back_by),
                'can_rollback' => $blocked === null, 'rollback_blocked_reason' => $blocked,
            ];
        })->all();
    }

    /** The same checks drive the read-only preview and the locked reversal. */
    private function rollbackPlan(Voucher $voucher, WorkOrder $order, Batch $batch, bool $lock): array
    {
        Execution::require($batch->rolled_back_at === null, '该同步批次已回退。');
        $tenant = $voucher->tenant_id;
        $voucherIds = $batch->previous_voucher_erp_state['voucher_ids'] ?? [$voucher->id];
        $vouchers = collect([$voucher->id => $voucher]);
        $batches = collect([$batch->id => $batch]);
        if (count($voucherIds) > 1) {
            $vouchers = Voucher::where('tenant_id', $tenant)->where('work_order_id', $order->id)->whereKey($voucherIds)
                ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
            $related = DB::table('execution_transfers')->where('work_order_id', $order->id)
                ->whereIn('erp_external_key', $batch->external_references)->pluck('erp_sync_batch_id')->unique();
            $batches = Batch::where('tenant_key', $tenant ?? 0)->where('work_order_id', $order->id)
                ->whereIn('voucher_id', $voucherIds)->whereIn('id', $related)->whereNull('rolled_back_at')
                ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
            Execution::require($batches->has($batch->id) && $batches->count() === count($voucherIds)
                && $vouchers->count() === count($voucherIds) && $batches->every(fn ($related) => $related->external_references === $batch->external_references),
                self::INCOMPLETE);
        }
        Execution::require($vouchers->every(fn ($v) => $this->open($v)), '已关闭或取消的发料单不能回退。');
        $claims = DB::table('execution_erp_dispatch_claims')->where('tenant_key', $tenant ?? 0)->where('work_order_id', $order->id)
            ->whereIn('sync_batch_id', $batches->keys())->whereIn('erp_external_key', $batch->external_references)
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        Execution::require($claims->count() === count($batch->external_references), self::INCOMPLETE);
        if ($batch->mode === 'reconcile') {
            return compact('vouchers', 'batches', 'claims');
        }

        $ids = $batches->pluck('transfer_ids')->collapse();
        $transfers = DB::table('execution_transfers')->where('work_order_id', $order->id)
            ->whereIn('erp_sync_batch_id', $batches->keys())->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        Execution::require($ids->isNotEmpty() && $transfers->count() === $ids->count()
            && $transfers->every(fn ($t) => $t->issued_source === 'erp' && in_array($t->id, $batches[$t->erp_sync_batch_id]->transfer_ids, true)
                && in_array($t->erp_external_key, $batch->external_references, true)), self::INCOMPLETE);
        Execution::require(! DB::table('execution_returns')->whereIn('transfer_id', $ids)->exists()
            && ! $transfers->contains(fn ($t) => (float) $t->returned_qty > 0), '本批物料已有退料记录，无法一键回退。');
        Execution::require(! DB::table('execution_transfer_adjustments')->whereIn('transfer_id', $ids)->exists()
            && ! $transfers->contains(fn ($t) => (float) $t->written_off_qty > 0 || (float) $t->supplemented_qty > 0),
            '本批物料已有差异补签或核销记录，无法一键回退。');

        $lines = VoucherLine::where('tenant_id', $tenant)->whereIn('voucher_id', $voucherIds)
            ->whereIn('id', $transfers->pluck('voucher_line_id'))->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        Execution::require($transfers->every(fn ($t) => $lines->get($t->voucher_line_id)?->voucher_id === $batches[$t->erp_sync_batch_id]->voucher_id),
            self::INCOMPLETE);
        $byLot = $transfers->groupBy('material_lot_id');
        $lots = MaterialLot::where('tenant_id', $tenant)->whereIn('id', $byLot->keys())->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        Execution::require($lots->count() === $byLot->count(), self::INCOMPLETE);
        $signed = $transfers->filter(fn ($t) => $t->signed_at !== null && (float) $t->received_qty > 0);
        foreach ($lots as $lot) {
            $this->registry->rollbackErpSerials($lot, $byLot[$lot->id]);
            Execution::require(! ExecutionBadPartCase::where('tenant_id', $tenant)->where('work_order_id', $order->id)
                ->where('material_lot_id', $lot->id)->where('status', '!=', ExecutionBadPartCase::CANCELLED)->exists(), self::BLOCKED);
            $quantity = $signed->where('material_lot_id', $lot->id)->reject(fn ($t) => $lines[$t->voucher_line_id]->is_consumable)
                ->sum(fn ($t) => MaterialHandoffService::decimilliunits($t->received_qty));
            if ($quantity > 0) {
                $net = MaterialHandoffService::decimilliunits($this->handoff->netSigned($order->id, $lot->id));
                $used = MaterialHandoffService::decimilliunits($this->handoff->used($order->id, $lot->id));
                Execution::require($net - $used >= $quantity, self::BLOCKED);
            }
        }
        $documents = StockDocument::where('tenant_id', $tenant)->where('work_order_id', $order->id)
            ->where('type', StockDocument::TYPE_MATERIAL_ISSUE)->whereIn('id', $batches->pluck('stock_document_ids')->collapse())
            ->with('lines')->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        Execution::require($documents->count() === $transfers->count() && $transfers->every(function ($t) use ($documents) {
            $doc = $documents->get($t->stock_document_id);

            return $doc && $doc->lines->count() === 1 && $doc->lines->first()->booked_at_source
                && $doc->lines->first()->material_lot_id === $t->material_lot_id;
        }), self::INCOMPLETE);
        $this->checkBalances($order, $signed, $lock);

        return compact('vouchers', 'batches', 'claims', 'transfers', 'signed', 'lines', 'byLot', 'lots', 'documents');
    }

    private function checkBalances(WorkOrder $order, Collection $signed, bool $lock): void
    {
        if ($signed->isEmpty()) {
            return;
        }
        // Several lots (and several vouchers) can draw from one shared material/revision balance.
        $movements = LinesideMovement::where('tenant_key', $order->tenant_id ?? 0)->where('work_order_id', $order->id)
            ->whereIn('idempotency_key', $signed->map(fn ($t) => 'transfer_sign:'.$t->id))->get()->keyBy('idempotency_key');
        if (! $order->line_id) {
            Execution::require($movements->isEmpty(), '工单产线已变更，请先核对线边仓。');

            return;
        }
        $required = [];
        foreach ($signed as $t) {
            $movement = $movements->get('transfer_sign:'.$t->id);
            Execution::require($movement && $movement->line_id === $order->line_id && $movement->material_lot_id === $t->material_lot_id
                && MaterialHandoffService::decimilliunits($movement->quantity_delta) === MaterialHandoffService::decimilliunits($t->received_qty),
                '签收流水或产线已变更，请先核对线边仓。');
            $id = $movement->balance_id;
            $required[$id] = ($required[$id] ?? 0) + MaterialHandoffService::decimilliunits($t->received_qty);
        }
        $balances = LinesideBalance::where('tenant_key', $order->tenant_id ?? 0)->whereKey(array_keys($required))
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        Execution::require($balances->count() === count($required), '未找到原签收线边仓余额，无法一键回退。');
        // The shared on-hand total can include other orders' receipts after this order was backflushed.
        $consumables = $balances->where('category', 'consumable');
        $netByOrder = $consumables->isEmpty() ? collect() : LinesideMovement::where('tenant_key', $order->tenant_id ?? 0)
            ->where('work_order_id', $order->id)->whereIn('balance_id', $consumables->modelKeys())
            ->selectRaw('balance_id, sum(quantity_delta) as net_qty')->groupBy('balance_id')->pluck('net_qty', 'balance_id');
        foreach ($balances as $balance) {
            Execution::require(MaterialHandoffService::decimilliunits($balance->on_hand_qty) >= $required[$balance->id],
                '线边仓余额不足，物料可能已被消耗，无法一键回退。');
            if ($balance->category === 'consumable') {
                Execution::require(MaterialHandoffService::decimilliunits($netByOrder->get($balance->id, 0)) >= $required[$balance->id], self::BLOCKED);
            }
            if ($lock) {
                Execution::require($order->line && $this->lineside->resolveForLine($order->line)->id === $balance->lineside_warehouse_id,
                    '产线的线边仓已变更，无法一键回退。');
            }
        }
    }

    public function rollback(Voucher $voucher, User $actor, int $batchId, string $reason): void
    {
        abort_unless($this->canRead($actor), 403);
        $reason = trim($reason);
        Execution::require($reason !== '', '请填写回退原因。');
        $this->lineside->transaction(function () use ($voucher, $actor, $batchId, $reason) {
            [$order, $voucher] = $this->vouchers->lockVoucher($voucher, $actor);
            $batch = Batch::where('tenant_key', $actor->tenant_id ?? 0)->where('voucher_id', $voucher->id)
                ->where('work_order_id', $order->id)->lockForUpdate()->findOrFail($batchId);
            $plan = $this->rollbackPlan($voucher, $order, $batch, true);
            if ($batch->mode === 'reconcile') {
                $this->restoreDocuments($batch);
            } else {
                $this->reverseTransfers($order, $plan, $actor, $reason);
            }
            DB::table('execution_erp_dispatch_claims')->where('tenant_key', $actor->tenant_id ?? 0)
                ->whereIn('id', $plan['claims']->pluck('id'))->delete();
            foreach ($plan['batches'] as $item) {
                $current = $plan['vouchers'][$item->voucher_id];
                $before = Batch::voucherState($current);
                $item->update(['rolled_back_by' => $actor->id, 'rolled_back_at' => now(), 'rollback_reason' => $reason]);
                $this->restoreVoucher($current, $item);
                $this->audit($item, $actor, $current, 'voucher_erp_dispatch_rollback', $before);
            }
            $this->releaseJobs($order, $batch);
        }, 3);
    }

    private function reverseTransfers(WorkOrder $order, array $plan, User $actor, string $reason): void
    {
        foreach ($plan['signed'] as $t) {
            $this->lineside->transfer($order, $t->id, (string) $t->received_qty, $actor, 'return_to_warehouse',
                'ERP-RB-'.$t->erp_sync_batch_id.'-'.$t->id, $reason);
        }
        // StockDocumentService rejects cancelling a document while its owning transfer still exists.
        // Queue the reversal first, then unlink under the same transaction and keep the locked snapshots.
        $ids = $plan['transfers']->pluck('id')->all();
        DB::table('execution_transfers')->where('work_order_id', $order->id)->whereIn('id', $ids)->delete();
        foreach ($plan['documents'] as $document) {
            if ($document->status === StockDocument::STATUS_POSTED) {
                $this->stock->cancel($document, $actor, 'ERP 误挂回退：'.$reason);
            }
        }
        foreach ($plan['lots'] as $lot) {
            $this->registry->rollbackErpSerials($lot, $plan['byLot'][$lot->id], true);
        }
        $this->restoreLotRevisions($plan['lots'], $plan['batches']);
        foreach ($plan['lines'] as $line) {
            $line->update([
                'linked_transfer_ids' => array_values(array_diff($line->linked_transfer_ids ?? [], $ids)),
                'linked_stock_document_ids' => array_values(array_diff($line->linked_stock_document_ids ?? [], $plan['documents']->keys()->all())),
            ]);
        }
    }

    private function restoreLotRevisions(Collection $lots, Collection $batches): void
    {
        $assigned = [];
        foreach ($batches as $batch) {
            $assigned += $batch->previous_voucher_erp_state['lot_revisions'] ?? [];
        }
        $candidates = $lots->filter(fn ($lot) => isset($assigned[$lot->id])
            && ($lot->extra_data['revision'] ?? null) === $assigned[$lot->id]);
        if ($candidates->isEmpty()) {
            return;
        }
        $ids = $candidates->modelKeys();
        $protected = DB::table('execution_bad_part_cases')->whereIn('material_lot_id', $ids)
            ->where('status', '!=', ExecutionBadPartCase::CANCELLED)->pluck('material_lot_id');
        foreach (['execution_transfers', 'serial_unit_components', 'execution_erp_inbound_links'] as $table) {
            $protected = $protected->concat(DB::table($table)->whereIn('material_lot_id', $ids)->distinct()->pluck('material_lot_id'));
        }
        // Receipts link through either the inspection or the put-away stock document.
        $receipts = DB::table('purchase_receipts')->where('purchase_receipts.tenant_id', $candidates->first()->tenant_id);
        $inspections = (clone $receipts)->whereIn('inspection_id', $candidates->pluck('inspection_id')->filter())->pluck('inspection_id');
        $protected = $protected->concat($receipts->join('stock_document_lines as l', 'l.stock_document_id', '=', 'purchase_receipts.stock_document_id')
            ->whereIn('l.material_lot_id', $ids)->pluck('l.material_lot_id'))->flip();
        foreach ($candidates as $lot) {
            if (! $protected->has($lot->id) && ! $inspections->containsStrict($lot->inspection_id)) {
                $lot->update(['extra_data' => Arr::except($lot->extra_data, 'revision')]);
            }
        }
    }

    private function restoreDocuments(Batch $batch): void
    {
        $documents = StockDocument::where('tenant_id', $batch->tenant_id)->where('work_order_id', $batch->work_order_id)
            ->whereIn('id', $batch->stock_document_ids)->orderBy('id')->lockForUpdate()->get();
        foreach ($documents as $doc) {
            $stamp = $doc->voucher_erp_stamp;
            if (($stamp['batch_id'] ?? null) !== $batch->id || ($stamp['voucher_id'] ?? null) !== $batch->voucher_id
                || ($stamp['reference'] ?? null) !== $batch->erp_voucher_no || $doc->erp_reference !== $batch->erp_voucher_no) {
                continue;
            }
            $original = $batch->previous_voucher_erp_state['stock_documents'][$doc->id];
            StockDocument::whereKey($doc->id)->update([
                'erp_reference' => $original['erp_reference'], 'erp_synced_at' => $original['erp_synced_at'],
                'voucher_erp_stamp' => $original['voucher_erp_stamp'] === null ? null : Execution::json($original['voucher_erp_stamp']),
            ]);
        }
    }

    private function restoreVoucher(Voucher $voucher, Batch $batch): void
    {
        $history = Batch::where('tenant_key', $voucher->tenant_id ?? 0)->where('voucher_id', $voucher->id);
        $latest = (clone $history)->whereNull('rolled_back_at')->latest('id')->first();
        if ($latest) {
            $pending = $this->dispatches->hasUnsyncedDocuments($voucher);
            $voucher->fill(['erp_voucher_no' => $latest->erp_voucher_no, 'erp_sync_status' => $pending ? 'pending' : 'posted',
                'erp_synced_at' => $pending ? null : $latest->synced_at,
                'erp_notes' => $latest->previous_voucher_erp_state['synced_notes'] ?? $latest->previous_voucher_erp_state['erp_notes']]);
        } else {
            // Follow only the current chain, skipping previously undone batches when reversals were out of order.
            $state = $batch->previous_voucher_erp_state;
            while ($state['previous_batch_id'] ?? null) {
                $state = (clone $history)->findOrFail($state['previous_batch_id'])->previous_voucher_erp_state;
            }
            $voucher->fill(Arr::only($state, ['erp_voucher_no', 'erp_sync_status', 'erp_synced_at', 'erp_notes']));
        }
        if ($batch->mode === 'import') {
            $remaining = DB::table('execution_transfers')->where('work_order_id', $voucher->work_order_id)
                ->whereIn('voucher_line_id', $voucher->lines()->where('tenant_id', $voucher->tenant_id)->reorder()->select('id'));
            $issued = (clone $remaining)->latest('created_at')->latest('id')->first();
            $received = $remaining->whereNotNull('signed_at')->latest('signed_at')->latest('id')->first();
            $voucher->fill(['issued_by' => $issued?->issued_by, 'issued_at' => $issued?->created_at,
                'received_by' => $received?->signed_by, 'received_at' => $received?->signed_at]);
            $shortLines = $voucher->lines()->where('tenant_id', $voucher->tenant_id)->where('qty_discrepancy', '>', 0)
                ->whereNotNull('discrepancy_reason')->pluck('id');
            $this->vouchers->refreshStatus($voucher);
            if ($shortLines->isNotEmpty()) {
                $voucher->lines()->whereIn('id', $shortLines)->where('qty_discrepancy', 0)->update(['discrepancy_reason' => null]);
            }
        } else {
            $voucher->save();
        }
    }

    private function releaseJobs(WorkOrder $order, Batch $batch): void
    {
        $jobs = collect($batch->snapshot_rows)->pluck('erp_job_no')->filter(fn ($job) => filled($job))->uniqueStrict();
        foreach ($jobs as $job) {
            $history = Batch::where('tenant_key', $order->tenant_id ?? 0)->where('work_order_id', $order->id);
            $origin = (clone $history)->where('bound_erp_job_no', $job)->latest('id')->first();
            $id = $origin?->previous_voucher_erp_state['binding_id'] ?? null;
            if (! $id || DB::table('execution_transfers')->where('work_order_id', $order->id)->where('erp_job_no', $job)->exists()
                || $history->whereNull('rolled_back_at')->where('mode', 'reconcile')->get()
                    ->contains(fn ($b) => in_array($job, array_column($b->snapshot_rows, 'erp_job_no'), true))) {
                continue;
            }
            $order->erpJobs()->whereKey($id)->where('erp_job_no', $job)->delete();
        }
    }
}
