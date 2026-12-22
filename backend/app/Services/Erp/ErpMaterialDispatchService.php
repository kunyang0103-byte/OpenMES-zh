<?php

namespace App\Services\Erp;

use App\Models\ExecutionErpVoucherSyncBatch as SyncBatch;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\ExecutionMaterialVoucherLine as VoucherLine;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\StockDocument;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\LinesideWarehouseService;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Execution\MaterialHandoffService;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Warehouse\StockDocumentService;
use App\Support\TenantContext;
use App\Support\Units\UnitNormalizer;
use Brick\Math\BigDecimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class ErpMaterialDispatchService
{
    private const UNMATCHED_WORK_ORDER = 'UNMATCHED_WORK_ORDER';

    public function __construct(
        private TenantContext $tenant,
        private MaterialVoucherService $vouchers,
        private MaterialHandoffService $handoff,
        private StockDocumentService $stock,
        private LotSerialRegistry $registry,
    ) {}

    public function import(array $dispatches, bool $includeMissingSerials = true): array
    {
        abort_unless($this->tenant->isEstablished(), 403);
        $report = ['imported' => 0, 'skipped' => 0, 'errors' => [], 'results' => []];
        $units = UnitNormalizer::forCurrentTenant();
        foreach (array_values($dispatches) as $index => $row) {
            $key = ['row' => $index + 1, 'external_reference' => $row['external_reference']];
            $order = null;
            try {
                $result = app(LinesideWarehouseService::class)->transaction(function () use ($row, $units, &$order) {
                    $order = null;
                    $order = $this->lockOrder($row);

                    return $this->dispatch($order, $row, $units);
                }, 3);
                $report[$result['status']]++;
                $report['results'][] = $key + $result;
            } catch (Throwable $error) {
                $key['work_order_id'] = $order?->id;
                if ($error instanceof ValidationException) {
                    if (isset($error->errors()[self::UNMATCHED_WORK_ORDER])) {
                        $key['error_code'] = self::UNMATCHED_WORK_ORDER;
                    }
                    $message = collect($error->errors())->flatten()->first();
                } else {
                    Log::error('ERP 发料导入失败', ['row' => $index + 1, 'exception' => $error::class]);
                    $message = '发料记录处理失败，请核对数据后重试。';
                }
                $report['errors'][] = $key + ['message' => $message];
                $report['results'][] = $key + ['status' => 'error', 'message' => $message];
            }
        }

        if ($includeMissingSerials) {
            $lots = [];
            ErpReadSyncService::trackImportedLots($lots, 'material_dispatch', $report['results']);
            $report['missing_serial_lots'] = $this->registry->missingSerialSummaryForLots($this->tenant->id(), array_keys($lots), $lots);
        }

        return $report;
    }

    /** The unique insert is the arbiter across orders, even when neither transaction saw a prior claim. */
    public function claim(WorkOrder $order, string $reference, ?SyncBatch $batch = null): bool
    {
        $key = ['tenant_key' => $order->tenant_id ?? 0, 'erp_external_key' => $reference];
        $inserted = DB::table('execution_erp_dispatch_claims')->insertOrIgnore([
            ...$key, 'tenant_id' => $order->tenant_id, 'work_order_id' => $order->id,
            'voucher_id' => $batch?->voucher_id, 'sync_batch_id' => $batch?->id, 'created_at' => now(),
        ]);
        if (! $inserted) {
            $owner = DB::table('execution_erp_dispatch_claims')->where($key)->lockForUpdate()->value('work_order_id');
            Execution::require(! $batch && $owner === $order->id, $batch
                ? "ERP 发料凭据 {$reference} 已被其他工单认领，请刷新后重试。" : '该 ERP 发料凭据已被其他工单认领。');
        }

        return (bool) $inserted;
    }

    /** Preview and posting must allocate a material's lots to the same lines in the same order. */
    public static function orderedVoucherRows(array $rows): array
    {
        usort($rows, fn ($a, $b) => strcmp($a['lot_number'], $b['lot_number'])
            ?: strcmp($a['external_reference'], $b['external_reference']));

        return $rows;
    }

    /** The caller has locked the order and voucher and reserved every reference in this transaction. */
    public function dispatchToVoucher(WorkOrder $order, Voucher $voucher, SyncBatch $batch, array $rows): array
    {
        // Lock existing lots in the same order as rollback. Competing inserts follow lot number order.
        MaterialLot::where('tenant_id', $order->tenant_id)->whereIn('lot_number', array_column($rows, 'lot_number'))
            ->orderBy('id')->lockForUpdate()->get(['id']);
        $units = UnitNormalizer::forCurrentTenant();
        $results = [];
        $revisions = [];
        foreach (self::orderedVoucherRows($rows) as $row) {
            $result = $this->dispatch($order, $row, $units, $voucher);
            if (isset($result['assigned_revision'])) {
                $revisions[$result['material_lot_id']] = $result['assigned_revision'];
            }
            $results[] = $result;
        }
        $this->linkTransfers($batch, array_merge(...array_column($results, 'transfer_ids')), $revisions);

        return $results;
    }

    private function linkTransfers(SyncBatch $batch, array $ids, array $revisions): void
    {
        $transfers = DB::table('execution_transfers')->where('work_order_id', $batch->work_order_id)->whereIn('id', $ids);
        $transfers->update(['erp_sync_batch_id' => $batch->id]);
        $batch->update(['transfer_ids' => $ids, 'stock_document_ids' => $transfers->orderBy('id')->pluck('stock_document_id')->all(),
            'previous_voucher_erp_state' => [...$batch->previous_voucher_erp_state, 'lot_revisions' => $revisions]]);
    }

    public function pendingQuantities(Voucher $voucher, Collection $lines): Collection
    {
        $writtenOff = $this->vouchers->writtenOffQuantities($voucher);

        return $lines->mapWithKeys(fn ($line) => [$line->id => BigDecimal::max(0, BigDecimal::of($line->qty_requested)
            ->minus($line->qty_issued)->plus($line->qty_returned)->plus($writtenOff->get($line->id, 0)))]);
    }

    private function dispatch(WorkOrder $order, array $row, UnitNormalizer $units, ?Voucher $target = null): array
    {
        $quantity = BigDecimal::of((string) $row['quantity']);
        Execution::require($quantity->isPositive() && $quantity->isLessThanOrEqualTo('99999999999.9999'), '发料数量超出允许范围。');
        $material = Material::where('tenant_id', $order->tenant_id)->where('code', $row['material_code'])->first();
        Execution::require($material !== null, '未找到匹配的物料。');
        $warehouse = null;
        $code = trim((string) ($row['warehouse_code'] ?? ''));
        if ($code !== '') {
            $warehouse = Warehouse::where('tenant_id', $order->tenant_id)->active()->forMaterials()
                ->where(fn ($q) => $q->where('code', $code)->orWhere('erp_code', $code))->first();
            Execution::require($warehouse !== null, '指定的原料仓不存在或未启用。');
        }
        $existing = DB::table('execution_transfers as t')->join('material_lots as l', 'l.id', '=', 't.material_lot_id')
            ->leftJoin('stock_document_lines as dl', fn ($join) => $join->on('dl.stock_document_id', '=', 't.stock_document_id')
                ->on('dl.material_lot_id', '=', 't.material_lot_id'))
            ->where('t.work_order_id', $order->id)->where('t.erp_external_key', $row['external_reference'])
            ->where('l.tenant_id', $order->tenant_id)->orderBy('t.id')
            ->get(['t.id', 't.material_lot_id', 't.quantity', 't.actual_revision', 'l.material_id', 'l.lot_number', 'dl.unit_of_measure']);
        if ($existing->isNotEmpty()) {
            Execution::require(! $target, '该 ERP 发料凭据已认领，请刷新后重试。');
            $this->claim($order, $row['external_reference']);
            $issued = BigDecimal::zero();
            foreach ($existing as $transfer) {
                Execution::require($transfer->material_id === $material->id && $transfer->lot_number === $row['lot_number'],
                    '同一 ERP 发料凭据的物料或批次不一致。');
                Execution::require(! array_key_exists('material_revision', $row) || $row['material_revision'] === $transfer->actual_revision,
                    '同一 ERP 发料凭据的物料版本不一致。');
                Execution::require(! isset($row['unit_of_measure']) || $units->same($row['unit_of_measure'], $transfer->unit_of_measure),
                    '同一 ERP 发料凭据的计量单位不一致。');
                $issued = $issued->plus((string) $transfer->quantity);
            }
            Execution::require($issued->isEqualTo($quantity), '同一 ERP 发料凭据的数量不一致。');
            $first = $existing->first();
            $lot = MaterialLot::where('tenant_id', $order->tenant_id)->findOrFail($first->material_lot_id);
            $this->registry->assertErpReplayMatches($lot, 'dispatch:'.$first->id, $row['serials'] ?? []);

            return ['status' => 'skipped', 'idempotent_replay' => true, 'work_order_id' => $order->id,
                'work_order_no' => $order->order_no, 'material_lot_id' => $lot->id,
                'transfer_ids' => $existing->pluck('id')->all()];
        }

        if (! $target) {
            $reconciled = SyncBatch::where('tenant_key', $order->tenant_id ?? 0)->where('work_order_id', $order->id)
                ->where('mode', 'reconcile')->whereNull('rolled_back_at')
                ->whereIn('id', DB::table('execution_erp_dispatch_claims')->where('tenant_key', $order->tenant_id ?? 0)
                    ->where('erp_external_key', $row['external_reference'])->select('sync_batch_id'))->first();
            if ($reconciled) {
                // Manual issues have no ERP transfer key. Replay against the immutable source row instead.
                $saved = collect($reconciled->snapshot_rows)->first(fn ($item) => $item['external_reference'] === $row['external_reference']);
                Execution::require($saved && $saved['material_code'] === $row['material_code'] && $saved['lot_number'] === $row['lot_number']
                    && $quantity->isEqualTo((string) $saved['quantity'])
                    && ($row['material_revision'] ?? null) === ($saved['material_revision'] ?? null)
                    && $units->same($row['unit_of_measure'] ?? $material->unit_of_measure, $saved['unit_of_measure'] ?? $material->unit_of_measure)
                    && collect($row['serials'] ?? [])->sort(SORT_STRING)->values()->all() === collect($saved['serials'] ?? [])->sort(SORT_STRING)->values()->all(),
                    '同一 ERP 发料凭据与已关联的发料明细不一致。');

                return ['status' => 'skipped', 'idempotent_replay' => true, 'work_order_id' => $order->id,
                    'work_order_no' => $order->order_no, 'transfer_ids' => [], 'voucher_ids' => [$reconciled->voucher_id]];
            }
        }
        $this->assertCanIssue($order);
        if ($order->consumption_mode === null) {
            $order->forceFill(['consumption_mode' => 'execution_handoff'])->save();
        }
        Execution::require((bool) $material->is_active, '物料已停用。');
        Execution::require(! isset($row['unit_of_measure']) || $units->same($row['unit_of_measure'], $material->unit_of_measure),
            '发料单位与物料基础单位不一致。');
        if ($target) {
            Execution::require($target->execution_release_id === $order->execution_release_id
                && $target->work_order_id === $order->id && in_array($target->voucher_type, [Voucher::AUTO_ON_RELEASE, Voucher::PRODUCTION_REQUEST], true),
                '仅当前工单有效版本的下达发料单和生产请领单可导入。');
            $vouchers = collect([$target->id => $target]);
        } else {
            $this->vouchers->ensureReleaseVoucher($order, null);
            $vouchers = Voucher::where('tenant_id', $order->tenant_id)->where('work_order_id', $order->id)
                ->whereIn('voucher_type', [Voucher::AUTO_ON_RELEASE, Voucher::PRODUCTION_REQUEST])
                ->where('execution_release_id', $order->execution_release_id)->whereNotIn('status', [Voucher::CANCELLED, Voucher::CLOSED])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        }
        $lines = VoucherLine::where('tenant_id', $order->tenant_id)->whereIn('voucher_id', $vouchers->keys())
            ->where('material_id', $material->id)
            ->when(array_key_exists('material_revision', $row), fn ($q) => $q->where('material_revision', $row['material_revision']))
            ->orderBy('voucher_id')
            ->orderByRaw('case when coalesce(issue_step_no, step_no) is null then 1 else 0 end')
            ->orderByRaw('coalesce(issue_step_no, step_no)')
            ->orderBy('step_no')->orderBy('line_no')->orderBy('id')->lockForUpdate()->get()
            ->sortBy(fn ($line) => $vouchers->get($line->voucher_id)->voucher_type === Voucher::AUTO_ON_RELEASE ? 0 : 1);
        Execution::require($lines->isNotEmpty(), '物料或版本不在工单锁定 BOM 的有效发料单中。');
        Execution::require($lines->pluck('material_revision')->uniqueStrict()->count() === 1, '发料单存在多个物料版本，请指定 material_revision。');
        $revision = $lines->first()->material_revision;
        $slices = $this->allocate($lines, $quantity, $target ? $this->pendingQuantities($target, $lines) : null);
        $this->verifyCapacity($order, Execution::plan($order->execution_release_id), $slices, $quantity);

        $firstVoucher = $vouchers->get($slices[0]['line']->voucher_id);
        [$lot, $assignedRevision] = $this->resolveLot($material, $revision, $firstVoucher, $warehouse, $row);
        // Preserve existing lot/revision diagnostics. Reserve before the first posting, still inside the order transaction.
        Execution::require($target || $this->claim($order, $row['external_reference']), '该 ERP 发料凭据已关联本工单的发料单，不能重复发料。');
        $lotWarehouse = $lot->warehouse_id === null ? null : Warehouse::where('tenant_id', $order->tenant_id)
            ->active()->forMaterials()->find($lot->warehouse_id);
        $issuedAt = isset($row['issued_at']) ? Carbon::parse($row['issued_at'])->setTimezone(config('app.timezone')) : now();
        $ids = $byVoucher = $touched = $references = $warehouseIds = $autoSignedVoucherIds = [];
        $base = $row['external_reference'];
        if (count($slices) > 1 && mb_strlen($base) > 80) {
            $base = mb_substr($base, 0, 72).'-'.substr(hash('sha256', $base), 0, 8);
        }
        foreach ($slices as $slice) {
            $line = $slice['line'];
            $voucher = $vouchers->get($line->voucher_id);
            $warehouseIds[$voucher->id] ??= $lotWarehouse?->id ?? $warehouse?->id ?? $this->fallbackWarehouse($voucher)->id;
            $reference = $base;
            if (count($slices) > 1) {
                $reference = $base.'#L'.$line->line_no;
                // Different vouchers can reuse the same line number.
                if (isset($references[$reference])) {
                    $suffix = '#V'.$voucher->id.'L'.$line->line_no;
                    $reference = mb_substr($base, -(100 - strlen($suffix))).$suffix;
                }
            }
            $references[$reference] = true;
            $ids[] = $this->postSlice($order, $line, $lot, $warehouseIds[$voucher->id], (string) $slice['quantity'], $reference, $row, $issuedAt);
            $byVoucher[$voucher->id][] = end($ids);
            $touched[$voucher->id] = $voucher;
            if ($line->requires_line_sign === false) {
                $autoSignedVoucherIds[$voucher->id] = true;
            }
        }
        // Dispatch-only lots have zero receipt quantity. All transfer slices must exist before computing the deficit.
        $this->registry->recordErpSerials($lot, $row, 'dispatch:'.$ids[0],
            frozenSerial: collect($slices)->contains(fn ($slice) => $this->registry->requiresSerialRegistration($slice['line'], $lot)));
        foreach ($touched as $voucher) {
            if (! $target) {
                // One ERP row may be allocated across multiple vouchers. Its claim and SN digest are indivisible.
                $batch = SyncBatch::start($voucher, [$row], 'import', 'global', null, ['voucher_ids' => array_keys($touched)]);
                $this->linkTransfers($batch, $byVoucher[$voucher->id], $assignedRevision === null ? [] : [$lot->id => $assignedRevision]);
                if ($voucher->id === $firstVoucher->id) {
                    DB::table('execution_erp_dispatch_claims')->where('tenant_key', $order->tenant_id ?? 0)
                        ->where('erp_external_key', $row['external_reference'])->where('work_order_id', $order->id)
                        ->update(['voucher_id' => $voucher->id, 'sync_batch_id' => $batch->id]);
                }
            }
            $pending = $this->hasUnsyncedDocuments($voucher);
            $voucher->fill([
                'issued_by' => null, 'issued_at' => $issuedAt,
                'erp_voucher_no' => filled($voucher->erp_voucher_no) ? $voucher->erp_voucher_no : SyncBatch::voucherNumber($row),
                'erp_sync_status' => $pending ? 'pending' : 'posted', 'erp_synced_at' => $pending ? null : now(),
            ]);
            if (isset($autoSignedVoucherIds[$voucher->id])) {
                $voucher->fill(['received_at' => $voucher->received_at ?? $issuedAt]);
            }
            $this->vouchers->refreshStatus($voucher);
        }

        return ['status' => 'imported', 'idempotent_replay' => false, 'work_order_id' => $order->id,
            'work_order_no' => $order->order_no, 'material_lot_id' => $lot->id,
            ...($target ? ['assigned_revision' => $assignedRevision] : []),
            'transfer_ids' => $ids, 'voucher_ids' => array_keys($touched)];
    }

    public function verifyCapacity(WorkOrder $order, array $plan, array $slices, BigDecimal $quantity): void
    {
        // Validate the entire amount per supply mode before posting any of its slices.
        foreach (collect($slices)->groupBy(fn ($slice) => (int) $slice['line']->is_consumable) as $consumable => $group) {
            $line = $group->first()['line'];
            $total = $group->reduce(fn ($sum, $slice) => $sum->plus($slice['quantity']), BigDecimal::zero());
            $this->handoff->verifyIssueCapacity($order, $order->execution_release_id, $plan, $line->material_id, $line->material_revision,
                (string) $total, null, consumable: (bool) $consumable, combinedQuantity: (string) $quantity);
        }
    }

    private function lockOrder(array $row): WorkOrder
    {
        $tenant = $this->tenant->id();
        $job = $row['erp_job_no'] ?? null;
        $orders = WorkOrder::where('tenant_id', $tenant)->whereNotNull('execution_release_id')
            ->where('status', '!=', WorkOrder::STATUS_CANCELLED);
        if (isset($row['work_order_no'])) {
            $ids = $orders->where('order_no', $row['work_order_no'])->pluck('id');
        } else {
            $ids = (clone $orders)->whereHas('erpJobs', fn ($q) => $q->where('erp_job_no', $job))->limit(2)->pluck('id');
            if ($ids->isEmpty()) {
                $ids = $orders->where(fn ($q) => $q->where('order_no', $job)->orWhere('external_ref', $job))->limit(2)->pluck('id');
            }
        }
        if ($ids->count() > 1) {
            throw ValidationException::withMessages([self::UNMATCHED_WORK_ORDER => 'ERP 任务号匹配到多张在制工单，请指定 work_order_no']);
        }
        $order = $ids->isEmpty() ? null : WorkOrder::where('tenant_id', $tenant)->lockForUpdate()->find($ids->first());
        if (! $order || $order->execution_release_id === null || $order->status === WorkOrder::STATUS_CANCELLED) {
            throw ValidationException::withMessages([self::UNMATCHED_WORK_ORDER => '未找到已下达的匹配工单']);
        }
        if ($job !== null && $job !== $order->order_no && $job !== $order->external_ref
            && ! $order->erpJobs()->where('erp_job_no', $job)->exists()) {
            throw ValidationException::withMessages([self::UNMATCHED_WORK_ORDER => 'ERP 任务号与指定工单不匹配。']);
        }

        return $order;
    }

    public function assertCanIssue(WorkOrder $order): void
    {
        Execution::require(in_array($order->status, [WorkOrder::STATUS_ACCEPTED, WorkOrder::STATUS_IN_PROGRESS], true),
            '工单当前不能发料。');
        Execution::require(in_array($order->consumption_mode, [null, 'execution_handoff'], true), '工单已使用其他消耗模式，不能重复发料。');
        Execution::require(! StockDocument::where('tenant_id', $order->tenant_id)->where('work_order_id', $order->id)
            ->where('type', StockDocument::TYPE_MATERIAL_ISSUE)->where('status', '!=', StockDocument::STATUS_CANCELLED)
            ->whereNotNull('source_key')->exists(), '工单已生成自动领料单，不能重复发料。');
    }

    public function hasUnsyncedDocuments(Voucher $voucher): bool
    {
        $transfers = DB::table('execution_transfers as t')->join('execution_material_voucher_lines as vl', 'vl.id', '=', 't.voucher_line_id')
            ->where('vl.tenant_id', $voucher->tenant_id)->where('vl.voucher_id', $voucher->id)->where('t.work_order_id', $voucher->work_order_id);
        $issues = (clone $transfers)->select('t.stock_document_id');
        $returns = $transfers->join('execution_returns as r', 'r.transfer_id', '=', 't.id')->select('r.stock_document_id');

        return StockDocument::where('tenant_id', $voucher->tenant_id)->where('status', StockDocument::STATUS_POSTED)
            ->whereNull('erp_synced_at')->whereIn('id', $issues->unionAll($returns))->exists();
    }

    public function allocate(Collection $lines, BigDecimal $remaining, ?Collection $pending = null): array
    {
        $slices = [];
        foreach ($lines as $line) {
            $outstanding = $pending[$line->id] ?? BigDecimal::max(0, BigDecimal::of($line->qty_requested)->minus($line->qty_issued));
            $amount = ! $pending && $line === $lines->last() ? $remaining : BigDecimal::min($outstanding, $remaining);
            if ($amount->isPositive()) {
                $slices[] = ['line' => $line, 'quantity' => $amount];
                $remaining = $remaining->minus($amount);
            }
            if ($remaining->isZero()) {
                break;
            }
        }

        Execution::require($remaining->isZero(), '超出本行待发量。');

        return $slices;
    }

    private function fallbackWarehouse(Voucher $voucher): Warehouse
    {
        $warehouse = Warehouse::where('tenant_id', $voucher->tenant_id)->active()->forMaterials()->find($voucher->warehouse_id)
            ?? Warehouse::resolveDefault(Warehouse::KIND_RAW_MATERIAL);
        Execution::require($warehouse !== null && $warehouse->tenant_id === $voucher->tenant_id, '未找到可用的原料仓。');

        return $warehouse;
    }

    /** @return array{MaterialLot, ?string} Lot and the revision written by this dispatch, if any. */
    private function resolveLot(Material $material, ?string $revision, Voucher $voucher, ?Warehouse $warehouse, array $row): array
    {
        $tenant = $material->tenant_id;
        $query = MaterialLot::where('tenant_id', $tenant)->where('lot_number', $row['lot_number'])->lockForUpdate();
        $lot = (clone $query)->first();
        if (! $lot) {
            $warehouse ??= $this->fallbackWarehouse($voucher);
            try {
                // A savepoint keeps the outer PostgreSQL transaction usable after a competing insert.
                $lot = DB::transaction(fn () => MaterialLot::create([
                    'tenant_id' => $tenant, 'material_id' => $material->id, 'lot_number' => $row['lot_number'],
                    'supplier_lot_no' => $row['supplier_lot_no'] ?? null, 'warehouse_id' => $warehouse->id,
                    'quantity_received' => 0, 'quantity_available' => 0, 'unit_of_measure' => $material->unit_of_measure,
                    'received_at' => now(), 'status' => MaterialLot::STATUS_CONSUMED,
                    'extra_data' => ['source' => 'erp_dispatch', 'revision' => $revision],
                ]));

                return [$lot, $revision];
            } catch (UniqueConstraintViolationException) {
                $lot = $query->firstOrFail();
            }
        }

        Execution::require($lot->material_id === $material->id, '发料批次已属于其他物料。');
        Execution::require(in_array($lot->status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)
            && ! $lot->isExpired() && ! MaterialLotStopService::isStopped($lot->id), '发料批次已停用、过期或未放行。');
        $actual = $this->handoff->revision($lot);
        Execution::require($actual === null || $actual === $revision, '发料批次版本与 BOM 不一致。');
        if ($actual === null && $revision !== null) {
            foreach (['execution_transfers', 'serial_unit_components'] as $table) {
                $conflict = DB::table($table)->where('material_lot_id', $lot->id)
                    ->where(fn ($q) => $q->whereNull('actual_revision')->orWhere('actual_revision', '!=', $revision))->exists();
                Execution::require(! $conflict, '批次已有无版本或不同版本的发料或绑定记录，不能回填版本。');
            }
            $lot->update(['extra_data' => [...($lot->extra_data ?? []), 'revision' => $revision]]);
        }

        return [$lot, $actual === null ? $revision : null];
    }

    private function postSlice(WorkOrder $order, VoucherLine $line, MaterialLot $lot, int $warehouseId, string $quantity, string $reference, array $row, Carbon $issuedAt): int
    {
        Execution::require(! DB::table('execution_transfers')->where('work_order_id', $order->id)
            ->where('reference', $reference)->exists(), '发料凭据编号已占用，请核对外部凭据。');
        $document = $this->stock->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE, 'tenant_id' => $order->tenant_id,
            'warehouse_id' => $warehouseId, 'work_order_id' => $order->id, 'notes' => $row['notes'] ?? $reference,
            'lines' => [[
                'material_id' => $line->material_id, 'material_lot_id' => $lot->id, 'lot_number' => $lot->lot_number,
                'quantity' => $quantity, 'unit_of_measure' => $lot->material->unit_of_measure, 'booked_at_source' => true,
            ]],
        ], null);
        $autoSign = $line->requires_line_sign === false;
        $id = DB::table('execution_transfers')->insertGetId([
            'work_order_id' => $order->id, 'release_id' => $order->execution_release_id, 'material_lot_id' => $lot->id,
            'stock_document_id' => $document->id, 'quantity' => $quantity, 'reference' => $reference,
            'voucher_line_id' => $line->id, 'actual_revision' => $line->material_revision,
            'requires_serial' => $this->registry->requiresSerialRegistration($line, $lot),
            'issued_by' => null, 'issued_source' => 'erp', 'signed_by' => null, 'created_at' => $issuedAt,
            'signed_at' => $autoSign ? $issuedAt : null, 'received_qty' => $autoSign ? $quantity : null, 'auto_signed' => $autoSign,
            'erp_external_key' => $row['external_reference'], 'erp_transaction_id' => $row['erp_transaction_id'] ?? null,
            'erp_job_no' => $row['erp_job_no'] ?? null, 'erp_project_no' => $row['erp_project_no'] ?? $order->erp_project_no,
        ]);
        $posted = $this->stock->post($document, null);
        $posted->forceFill([
            'erp_reference' => SyncBatch::voucherNumber($row),
            'erp_synced_at' => now(),
        ])->save();
        $line->update([
            'linked_transfer_ids' => [...($line->linked_transfer_ids ?? []), $id],
            'linked_stock_document_ids' => [...($line->linked_stock_document_ids ?? []), $document->id],
        ]);
        if ($autoSign) {
            app(LinesideWarehouseService::class)->transfer($order, $id, $quantity, null);
        }

        return $id;
    }
}
