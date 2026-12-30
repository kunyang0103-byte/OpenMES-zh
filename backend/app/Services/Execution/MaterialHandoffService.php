<?php

namespace App\Services\Execution;

use App\Models\ExecutionBadPartCase;
use App\Models\ExecutionMaterialVoucherLine;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\PurchaseReceipt;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Warehouse\StockDocumentService;
use App\Services\Warehouse\WarehouseStockService;
use App\Support\InspectionPermissions;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MaterialHandoffService
{
    private const SIGNED_QUANTITY = 'coalesce(t.received_qty, t.quantity) + t.supplemented_qty - t.returned_qty';

    public function __construct(private StockDocumentService $stock, private SubstituteApprovals $substitutes) {}

    public function extra(WorkOrder $order, int $material, float $qty, string $reason, User $actor, ?string $revision = null): void
    {
        abort_unless(Execution::can($actor, Execution::OPERATE) || Execution::can($actor, Execution::MATERIAL_SIGN), 403);
        $plans = DB::table('execution_releases')->where('work_order_id', $order->id)->pluck('plan');
        $versions = $plans->flatMap(fn ($p) => Execution::directBom(json_decode($p, true, 512, JSON_THROW_ON_ERROR)))
            ->where('id', $material)->pluck('revision')->unique()->values();
        if ($revision === null && $versions->count() === 1) {
            $revision = $versions->first();
        }
        Execution::require($versions->containsStrict($revision), '请填写该工单 BOM 中对应的超领物料版本。');
        DB::table('execution_extra_requests')->insert(['work_order_id' => $order->id, 'material_id' => $material, 'material_revision' => $revision,
            'quantity' => $qty, 'reason' => $reason, 'requested_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function approve(WorkOrder $order, int $id, string $side, User $actor): void
    {
        $engineering = $side === 'engineering';
        Execution::authorize($actor, $engineering ? Execution::ENGINEER : Execution::QUALITY);
        $r = DB::table('execution_extra_requests')->where('work_order_id', $order->id)->where('id', $id)->lockForUpdate()->firstOrFail();
        $column = $engineering ? 'engineering_by' : 'quality_by';
        $other = $engineering ? 'quality_by' : 'engineering_by';
        Execution::require($r->requested_by !== $actor->id && $actor->id !== $r->$other, '申请、工艺批准和质量批准须分别由不同人员操作。');
        if (! $r->$column) {
            DB::table('execution_extra_requests')->where('id', $id)->update([$column => $actor->id, 'updated_at' => now()]);
        }
    }

    public function item(array $plan, int $materialId, ?int $step = null): array
    {
        $item = collect(Execution::directBom($plan))->first(fn ($row) => $row['id'] === $materialId && ($step === null || $row['step'] === $step));
        Execution::require((bool) $item, '扫描的物料不在本工单锁定的 ERP BOM 中。');

        return $item;
    }

    public function revision(MaterialLot $lot): ?string
    {
        $receipt = $lot->inspection_id ? PurchaseReceipt::where('inspection_id', $lot->inspection_id)->first() : null;

        return $receipt?->material_revision ?? ($lot->extra_data['revision'] ?? null);
    }

    /** Resolve receiving_location_id per lot id without locking (used by issueLocations and batchIssue pre-locking). */
    public static function resolveLotBinIds(Collection $lots, ?int $tenant): array
    {
        if ($lots->isEmpty()) {
            return ['receipts' => collect(), 'binIds' => collect()];
        }
        $receipts = PurchaseReceipt::where('tenant_id', $tenant)->whereIntegerInRaw('inspection_id', $lots->pluck('inspection_id')->filter())
            ->get(['inspection_id', 'material_revision', 'receiving_location_id'])->keyBy('inspection_id');
        $receiptBins = DB::table('stock_document_lines as l')->join('purchase_receipts as r', 'r.stock_document_id', '=', 'l.stock_document_id')
            ->where('r.tenant_id', $tenant)->whereNull('l.deleted_at')->whereIntegerInRaw('l.material_lot_id', $lots->pluck('id'))
            ->whereNotNull('r.receiving_location_id')->pluck('r.receiving_location_id', 'l.material_lot_id');
        $binIds = $lots->mapWithKeys(fn ($lot) => [$lot->id => $lot->extra_data['receiving_location_id']
            ?? $receipts->get($lot->inspection_id)?->receiving_location_id ?? $receiptBins->get($lot->id)]);

        return ['receipts' => $receipts, 'binIds' => $binIds];
    }

    /** Resolve bins for imports, inspected receipts and direct put-away. Unlocated legacy stock remains usable. */
    public static function issueLocations(Collection $lots, ?int $tenant, bool $lock = false): Collection
    {
        if ($lots->isEmpty()) {
            return collect();
        }
        ['receipts' => $receipts, 'binIds' => $binIds] = self::resolveLotBinIds($lots, $tenant);
        $sortedBinIds = $binIds->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values();
        $bins = $sortedBinIds->isEmpty()
            ? collect()
            : ReceivingLocation::where('tenant_id', $tenant)->whereIntegerInRaw('id', $sortedBinIds)
                ->where('is_active', true)->where('is_quarantine', false)
                ->when($lock, fn ($q) => Execution::lockForNoKeyUpdate($q->orderBy('id')))->get()->keyBy('id');

        $locations = collect();
        foreach ($lots as $lot) {
            $binId = $binIds->get($lot->id);
            $bin = $bins->get($binId);
            if ($binId !== null && (! $bin || $bin->warehouse_id !== $lot->warehouse_id)) {
                continue;
            }
            $locations->put($lot->id, [
                'bin_code' => $bin?->code,
                'revision' => $receipts->get($lot->inspection_id)?->material_revision ?? $lot->extra_data['revision'] ?? null,
            ]);
        }

        return $locations;
    }

    private function lot(WorkOrder $order, string $code): MaterialLot
    {
        // Follow global warehouse lock order: work_orders -> materials -> material_lots -> receiving_locations.
        $snapshot = MaterialLot::where('tenant_id', $order->tenant_id)->where('lot_number', $code)->first(['id', 'material_id']);
        Execution::require((bool) $snapshot, '未找到扫描的物料批次。');
        Execution::lockForNoKeyUpdate(Material::where('tenant_id', $order->tenant_id)->whereKey($snapshot->material_id))->first(['id']);
        $lot = Execution::lockForNoKeyUpdate(MaterialLot::where('tenant_id', $order->tenant_id)->where('lot_number', $code))->first();
        Execution::require((bool) $lot, '未找到扫描的物料批次。');

        return $lot;
    }

    /** The source and consuming orders can move the same SF lot concurrently. */
    public function lockStockLot(WorkOrder $order, string $code): MaterialLot
    {
        // Global warehouse lock order: work_orders -> materials -> material_lots -> receiving_locations.
        $lot = $this->lot($order, $code);
        if (($lot->extra_data['source'] ?? null) === SemiFinishedStockService::SOURCE) {
            $bin = Execution::lockForNoKeyUpdate(ReceivingLocation::where('tenant_id', $order->tenant_id))
                ->find($lot->extra_data['receiving_location_id'] ?? null, ['id', 'warehouse_id']);
            Execution::require($bin && $bin->warehouse_id === $lot->warehouse_id, '半成品批次的库位与仓库不匹配。');
        }

        return $lot;
    }

    public function dispatch(WorkOrder $order, string $code, float $qty, string $ref, User $actor, ?int $approvalId = null, ?int $approvalReleaseId = null, ?ExecutionMaterialVoucherLine $voucherLine = null, ?bool $requiresSerial = null): object
    {
        Execution::authorize($actor, InspectionPermissions::RECEIVE);
        $order = Execution::lockForNoKeyUpdate(WorkOrder::query()->whereKey($order->id))->firstOrFail();
        Execution::require($order->consumption_mode === null || $order->consumption_mode === 'execution_handoff',
            sprintf('工单 %s 已采用「%s」消耗模式，不能再进行执行发料。', $order->order_no, match ($order->consumption_mode) {
                'backflush' => '托盘倒冲',
                'allocation' => '预分配领料',
                default => '其他',
            }));
        if ($order->consumption_mode === null) {
            Execution::require(! StockDocument::query()
                ->where('work_order_id', $order->id)
                ->where('type', StockDocument::TYPE_MATERIAL_ISSUE)
                ->where('status', '<>', StockDocument::STATUS_CANCELLED)
                ->whereNotNull('source_key')
                ->exists(), sprintf('工单 %s 已生成自动领料单，不能再进行执行发料。', $order->order_no));
            $order->forceFill(['consumption_mode' => 'execution_handoff'])->save();
        }
        $lot = $this->lot($order, $code);
        if (($lot->extra_data['source'] ?? null) === SemiFinishedStockService::SOURCE) {
            Execution::require($voucherLine?->requires_line_sign && $voucherLine->voucher?->work_order_id === $order->id,
                '库存半成品须通过本工单领料单发料，并由产线人员签收。');
        }
        $old = DB::table('execution_transfers')->where('work_order_id', $order->id)->where('reference', $ref)->first();
        if ($old) {
            Execution::require($old->material_lot_id === $lot->id && (float) $old->quantity === $qty
                && $old->substitute_approval_id === $approvalId && ($approvalReleaseId === null || $old->release_id === $approvalReleaseId)
                && ($voucherLine === null || $old->voucher_line_id === $voucherLine->id),
                '同一发料凭据的批号、数量或替代批准不一致。');

            return $old;
        }
        Execution::require(in_array($order->status, ['ACCEPTED', 'IN_PROGRESS'], true), '工单当前不能发料。');
        $releaseId = $approvalReleaseId ?? (int) $order->execution_release_id;
        $caseId = $voucherLine?->voucher?->bad_part_case_id;
        // A pool refill is checked against its own card in replacementCredit(), even on an older release.
        if ($releaseId !== (int) $order->execution_release_id && ! $voucherLine?->voucher?->badPartCase?->isLinesideReplenishment()) {
            Execution::require(($approvalId !== null || $caseId !== null) && DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
                ->where('c.work_order_id', $order->id)->where('c.release_id', $releaseId)->whereNull('c.completed_at')
                ->whereNotIn('u.status', SerialUnit::TERMINAL_STATUSES)->exists(), '历史锁版当前无在制台可使用替代料。');
        }
        $plan = Execution::plan($releaseId);
        $location = self::issueLocations(collect([$lot]), $order->tenant_id, lock: true)->get($lot->id);
        Execution::require($location !== null, '批次位于隔离区或库位不可用，不能发料。');
        $revision = $location['revision'];
        Execution::require($lot->status === MaterialLot::STATUS_RELEASED && $lot->warehouse_id, '批次未放行、未上架或实物版本与 BOM 不符。');
        $approval = $approvalId === null ? null : $this->substitutes->match(
            $order, $releaseId, $approvalId, $lot->material_id, $revision
        );
        $replacementCase = $caseId === null ? null : $this->replacementCredit($order, $releaseId, $voucherLine, $lot, $revision, $qty, $approval);
        $fractionalRedelivery = $caseId !== null && $approval && ! $this->substitutes->projectDecimilliunits($approval, self::decimilliunits($qty))->getDenominator()->isEqualTo(1);
        if ($fractionalRedelivery) {
            // Keep the fractional top-up with its original lot so the total can be installed as one approved quantity.
            $source = DB::table('execution_transfers')->where('voucher_line_id', $voucherLine->id)
                ->where('material_lot_id', $lot->id)->where('substitute_approval_id', $approvalId)->get();
            $physical = self::decimilliunits($qty);
            $writtenOff = $source->sum(fn ($transfer) => self::decimilliunits($transfer->written_off_qty));
            $before = $source->sum(fn ($transfer) => self::decimilliunits($transfer->quantity)
                - self::decimilliunits($transfer->written_off_qty) - self::decimilliunits($transfer->returned_qty));
            Execution::require($writtenOff >= $physical && ! $this->substitutes->projectDecimilliunits($approval, $before)->getDenominator()->isEqualTo(1)
                && $this->substitutes->projectDecimilliunits($approval, $before + $physical)->getDenominator()->isEqualTo(1),
                'A fractional top-up must complete an installable quantity in the original written-off lot.');
        }
        if ($voucherLine?->is_consumable) {
            $item = collect(Execution::directBom($plan))->first(fn (array $line) => ($line['supply_mode'] ?? null) === 'factory_consumable' && $line['id'] === $lot->material_id
                && $line['revision'] === $revision && $line['step'] === $voucherLine->step_no);
            Execution::require($approval === null && $item !== null, '领料单与锁定 BOM 的工厂耗材不符。');
            // Zero-quantity consumables are requested on demand, without a BOM allowance.
            if ($item['qty'] > 0) {
                $this->verifyIssueCapacity($order, $releaseId, $plan, $lot->material_id, $revision, $qty, null, consumable: true);
            }
        } else {
            $this->verifyIssueCapacity($order, $releaseId, $plan, $lot->material_id, $revision, $qty, $approval, $replacementCase !== null, $fractionalRedelivery);
        }
        $available = app(WarehouseStockService::class)->available(['warehouse_id' => $lot->warehouse_id, 'material_id' => $lot->material_id, 'material_lot_id' => $lot->id]);
        Execution::require(min((float) $lot->quantity_available, $available) >= $qty, '所扫库位或批次库存不足。');
        $doc = $this->document($order, $lot, $qty, StockDocument::TYPE_MATERIAL_ISSUE, $actor, $ref);
        if ($requiresSerial === null) {
            // Direct operator dispatch has no voucher line. Freeze the actual substitute at issue too.
            $requiresSerial = $approval !== null
                ? $lot->material?->tracking_type === 'serial'
                : collect(Execution::directBom($plan))->where('id', $lot->material_id)->whereStrict('revision', $revision)
                    ->contains(fn ($row) => Execution::requiresMaterialBinding($row) && Execution::captureMode($row, $lot->material?->tracking_type) === 'serial');
        }
        $id = DB::table('execution_transfers')->insertGetId(['work_order_id' => $order->id, 'release_id' => $releaseId, 'material_lot_id' => $lot->id,
            'stock_document_id' => $doc->id, 'quantity' => $qty, 'reference' => $ref, 'issued_by' => $actor->id, 'created_at' => now(),
            'substitute_approval_id' => $approvalId, 'actual_revision' => $revision, 'voucher_line_id' => $voucherLine?->id,
            'replacement_case_id' => $replacementCase, 'requires_serial' => $requiresSerial]);
        $this->stock->post($doc, $actor);

        return DB::table('execution_transfers')->where('id', $id)->firstOrFail();
    }

    /** 发料事务内仅对免产线签收明细调用，单据汇总由调用方统一刷新。 */
    public function autoSign(WorkOrder $order, int $id, ?User $actor = null): void
    {
        $row = DB::table('execution_transfers')->where('work_order_id', $order->id)->where('id', $id)->lockForUpdate()->firstOrFail();
        if ($row->signed_at !== null) {
            return;
        }
        Execution::require($this->postedTransfers($order->id)->where('t.id', $id)->exists(), '发料库存单据尚未过账，无法自动签收。');
        Execution::require(ExecutionMaterialVoucherLine::where('tenant_id', $order->tenant_id)->whereKey($row->voucher_line_id)
            ->where('requires_line_sign', false)->exists(), '该物料须由产线人员签收。');
        DB::table('execution_transfers')->where('id', $id)->update([
            'received_qty' => $row->quantity, 'signed_by' => $actor?->id, 'signed_at' => now(), 'auto_signed' => true,
        ]);
        app(LinesideWarehouseService::class)->transfer($order, $id, $row->quantity, $actor);
    }

    public function sign(WorkOrder $order, int $id, string $code, float $qty, User $actor): void
    {
        Execution::authorize($actor, Execution::MATERIAL_SIGN);
        $row = DB::table('execution_transfers')->where('work_order_id', $order->id)->where('id', $id)->lockForUpdate()->firstOrFail();
        $lot = $this->lot($order, $code);
        Execution::require($row->issued_by !== $actor->id && $row->material_lot_id === $lot->id, '请由产线人员另行扫码并核对实收批次。');
        if ($row->signed_at) {
            Execution::require((int) $row->signed_by === $actor->id, '该笔发料已由其他人员完成签收，请刷新核对最新状态。');
            Execution::require((float) ($row->received_qty ?? $row->quantity) === $qty, '原签收实收数量已锁定，请通过差异处理登记补签。');

            return;
        }
        Execution::require($qty >= 0 && $qty <= (float) $row->quantity, '实收数量须介于零和仓库发料数量之间。');
        Execution::require($this->postedTransfers($order->id)->where('t.id', $id)->exists()
            && in_array($lot->status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)
            && ! $lot->isExpired() && ! MaterialLotStopService::isStopped($lot->id), '该批物料当前不可签收。');
        $this->verifyReceiptRevision($lot, $row);
        DB::table('execution_transfers')->where('id', $id)->update(['received_qty' => $qty, 'signed_by' => $actor->id, 'signed_at' => now()]);
        app(MaterialVoucherService::class)->syncTransfer($order, $row, $actor);
        if ($qty > 0) {
            app(LinesideWarehouseService::class)->transfer($order, $id, $qty, $actor);
        }
    }

    public function adjustDiscrepancy(WorkOrder $order, int $id, string $code, float $qty, string $ref, string $reason, User $actor, bool $writeOff): void
    {
        Execution::authorize($actor, $writeOff ? InspectionPermissions::RECEIVE : Execution::MATERIAL_SIGN);
        $row = DB::table('execution_transfers')->where('work_order_id', $order->id)->where('id', $id)->lockForUpdate()->firstOrFail();
        $lot = $this->lot($order, $code);
        Execution::require($row->material_lot_id === $lot->id && ($writeOff || $row->issued_by !== $actor->id), '请核对原发料批次并由对应岗位登记。');
        $kind = $writeOff ? 'write_off' : 'supplement';
        $prior = DB::table('execution_transfer_adjustments')->where('transfer_id', $id)->where('reference', $ref)->first();
        if ($prior) {
            Execution::require($prior->kind === $kind && (float) $prior->quantity === $qty && $prior->reason === $reason,
                '该差异凭据已登记，操作、数量及原因须与原记录一致。');

            return;
        }
        $pending = $this->transferDecimilliunits($row)['pending'];
        Execution::require($qty > 0 && self::decimilliunits($qty) <= $pending && $this->postedTransfers($order->id)->where('t.id', $id)->exists(), '处理数量超过原发料待核差异。');
        if (! $writeOff) {
            Execution::require(in_array($lot->status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)
                && ! $lot->isExpired() && ! MaterialLotStopService::isStopped($lot->id), '该批物料当前不可补签。');
            $this->verifyReceiptRevision($lot, $row);
        }
        DB::table('execution_transfer_adjustments')->insert(['transfer_id' => $id, 'kind' => $kind, 'quantity' => $qty,
            'reference' => $ref, 'reason' => $reason, 'recorded_by' => $actor->id, 'created_at' => now()]);
        DB::table('execution_transfers')->where('id', $id)->increment($writeOff ? 'written_off_qty' : 'supplemented_qty', $qty);
        app(MaterialVoucherService::class)->syncTransfer($order, $row, $writeOff ? null : $actor);
        if (! $writeOff) {
            app(LinesideWarehouseService::class)->transfer($order, $id, $qty, $actor, 'receive_supplement', $ref, $reason);
        }
    }

    public function transferQuantities(object $row): array
    {
        $amounts = $this->transferDecimilliunits($row);

        return ['initial_received_qty' => $amounts['initial_received'] === null ? null : $amounts['initial_received'] / 10000.0,
            'total_received_qty' => $amounts['received'] / 10000.0, 'pending_qty' => $amounts['pending'] / 10000.0,
            'net_qty' => $amounts['net_received'] / 10000.0];
    }

    public static function decimilliunits(float|int|string $quantity): int
    {
        // SQLite aggregate queries may return a binary float instead of the stored decimal.
        $decimal = is_float($quantity) ? number_format($quantity, 4, '.', '') : (string) $quantity;

        return BigDecimal::of($decimal)->withPointMovedRight(4)->toInt();
    }

    public function transferDecimilliunits(object $row): array
    {
        $issued = self::decimilliunits($row->quantity);
        $initial = $row->signed_at ? self::decimilliunits($row->received_qty ?? $row->quantity) : null;
        $received = ($initial ?? 0) + self::decimilliunits($row->supplemented_qty);
        $writtenOff = self::decimilliunits($row->written_off_qty);
        $returned = self::decimilliunits($row->returned_qty);

        return ['issued' => $issued, 'initial_received' => $initial, 'received' => $received, 'written_off' => $writtenOff, 'returned' => $returned,
            'pending' => $initial === null ? 0 : $issued - $received - $writtenOff, 'net_received' => $received - $returned];
    }

    public static function milliunits(float|int|string $quantity): int
    {
        // SQLite aggregate queries may return a binary float instead of the stored decimal.
        $decimal = is_float($quantity) ? number_format($quantity, 3, '.', '') : (string) $quantity;

        return BigDecimal::of($decimal)->withPointMovedRight(3)->toInt();
    }

    public function transferMilliunits(object $row): array
    {
        $issued = self::milliunits($row->quantity);
        $initial = $row->signed_at ? self::milliunits($row->received_qty ?? $row->quantity) : null;
        $received = ($initial ?? 0) + self::milliunits($row->supplemented_qty);
        $writtenOff = self::milliunits($row->written_off_qty);
        $returned = self::milliunits($row->returned_qty);

        return ['issued' => $issued, 'initial_received' => $initial, 'received' => $received, 'written_off' => $writtenOff, 'returned' => $returned,
            'pending' => $initial === null ? 0 : $issued - $received - $writtenOff, 'net_received' => $received - $returned];
    }

    private function postedTransfers(int $orderId): Builder
    {
        return DB::table('execution_transfers as t')->join('stock_documents as d', 'd.id', '=', 't.stock_document_id')
            ->where('t.work_order_id', $orderId)->where('d.status', StockDocument::STATUS_POSTED);
    }

    public function signedBindingTransfers(int $orderId): Builder
    {
        return $this->postedTransfers($orderId)->whereNotNull('t.signed_at')
            ->leftJoin('execution_material_voucher_lines as vl', 'vl.id', '=', 't.voucher_line_id')
            ->where(fn ($q) => $q->whereNull('vl.id')->orWhere('vl.is_consumable', false));
    }

    public function signedLots(int $orderId): Collection
    {
        return $this->signedBindingTransfers($orderId)->whereNull('t.substitute_approval_id')->groupBy('t.material_lot_id')
            ->selectRaw('t.material_lot_id, sum('.self::SIGNED_QUANTITY.') as qty')->pluck('qty', 'material_lot_id');
    }

    /** Removed components already retain their original debit against the lot. */
    public function quarantinedLots(int $orderId, array $lotIds): Collection
    {
        if ($lotIds === []) {
            return collect();
        }

        return ExecutionBadPartCase::where('work_order_id', $orderId)->whereIn('material_lot_id', $lotIds)
            ->whereNull('removed_component_id')->whereNotNull('quarantine_scanned_at')
            ->where('status', '!=', ExecutionBadPartCase::CANCELLED)
            ->groupBy('material_lot_id')->selectRaw('material_lot_id, sum(quantity) as qty')->pluck('qty', 'material_lot_id');
    }

    public function signedSubstitutes(int $orderId): Collection
    {
        return $this->signedBindingTransfers($orderId)->whereNotNull('t.substitute_approval_id')
            ->groupBy('t.release_id', 't.material_lot_id', 't.substitute_approval_id')
            ->selectRaw('t.release_id, t.material_lot_id, t.substitute_approval_id, sum('.self::SIGNED_QUANTITY.') as qty')->get();
    }

    public function signedReplacements(int $orderId, array $caseIds): Collection
    {
        // Combine fractional top-ups from the same source before projecting substitute quantities.
        return $this->signedBindingTransfers($orderId)->whereIn('t.replacement_case_id', $caseIds)
            ->groupBy('t.replacement_case_id', 't.release_id', 't.material_lot_id', 't.substitute_approval_id')
            ->selectRaw('t.replacement_case_id, t.release_id, t.material_lot_id, t.substitute_approval_id, sum('.self::SIGNED_QUANTITY.') as qty')
            ->get();
    }

    private function verifyReceiptRevision(MaterialLot $lot, object $row): void
    {
        Execution::require($row->substitute_approval_id === null || $row->actual_revision === $this->revision($lot), '实收物料版本与替代发料记录不符。');
    }

    private function replacementCredit(WorkOrder $order, int $releaseId, ExecutionMaterialVoucherLine $line, MaterialLot $lot, ?string $revision, float $quantity, ?object $approval): ?int
    {
        $case = ExecutionBadPartCase::where('tenant_id', $order->tenant_id)->where('work_order_id', $order->id)
            ->where('emergency_voucher_id', $line->voucher_id)
            ->where(fn ($q) => $q->where('status', ExecutionBadPartCase::REISSUE_REQUESTED)
                ->orWhere(fn ($pool) => $pool->where('replacement_source_mode', 'lineside_pool')
                    ->whereIn('status', [ExecutionBadPartCase::REINSTALLED, ExecutionBadPartCase::CLOSED])))
            ->lockForUpdate()->findOrFail($line->voucher->bad_part_case_id);
        $cardless = $case->serial_unit_id === null;
        Execution::require($case->quarantine_scanned_at !== null && in_array($order->status, [WorkOrder::STATUS_ACCEPTED, WorkOrder::STATUS_IN_PROGRESS], true),
            '请先隔离坏件并确认工单已下达或正在生产。');
        Execution::require($case->material_id !== null && ($cardless || $case->step_no !== null), '补发前请先确认坏件物料和对应工序。');
        Execution::require($line->material_id === $case->material_id && $line->material_revision === $case->material_revision
            && (int) ($approval->primary_material_id ?? $lot->material_id) === $case->material_id
            && ($approval ? $approval->primary_revision : $revision) === $case->material_revision
            && $line->step_no === $case->step_no, '补发物料、版本和工序必须与坏件单一致。');
        $incoming = $this->substitutes->projectDecimilliunits($approval, self::decimilliunits($quantity));
        $issued = $this->replacementIssues($order, [$case->id])->plus($incoming);
        Execution::require($issued->isLessThanOrEqualTo(self::decimilliunits($case->quantity))
            && $issued->isLessThanOrEqualTo(self::decimilliunits($line->qty_requested)), '补发量不能超过本单已隔离的坏件数量或申请量。');

        $replenishment = $case->isLinesideReplenishment();
        if ($cardless) {
            Execution::require(! $replenishment && $case->card_id === null && $case->removed_component_id === null, '开箱坏件不能关联执行卡或拆回件。');
            if ($case->step_no !== null && $order->execution_release_id) {
                // Unboxing can cover several units on one order, without a card to reserve against.
                $bom = collect(Execution::directBom(Execution::plan($order->execution_release_id)))
                    ->where('id', $case->material_id)->whereStrict('revision', $case->material_revision)->where('step', $case->step_no);
                $limit = BigRational::of($order->planned_qty)->multipliedBy($bom->sum(fn ($item) => self::decimilliunits($item['qty'])));
                Execution::require($issued->isLessThanOrEqualTo($limit), '开箱坏件的补发量不能超过工单本工序的 BOM 需求量。');
            }

            return $case->id;
        }

        $card = DB::table('execution_cards')->where([
            'id' => $case->card_id, 'work_order_id' => $order->id, 'release_id' => $releaseId, 'serial_unit_id' => $case->serial_unit_id,
        ])->when(! $replenishment, fn ($q) => $q->whereNull('completed_at'))->exists();
        $unit = $case->serialUnit()->where('tenant_id', $order->tenant_id)->where('work_order_id', $order->id)
            ->whereNotIn('status', $replenishment ? [SerialUnit::STATUS_SCRAPPED] : SerialUnit::TERMINAL_STATUSES)->exists();
        Execution::require($card && $unit, $replenishment
            ? '补库须关联本工单的有效执行卡和未报废整机。' : '请先隔离坏件并确认执行卡仍在生产中。');
        if ($case->removed_component_id === null) {
            // An unmounted part has no unique removal record. Share the cap across
            // registrations for this card and BOM line, even after case closure.
            $bom = collect(Execution::directBom(Execution::plan($releaseId)))->filter(Execution::requiresMaterialBinding(...))
                ->where('id', $case->material_id)->whereStrict('revision', $case->material_revision)->where('step', $case->step_no);
            $limit = $bom->sum(fn ($item) => self::decimilliunits($item['qty']));
            $others = ExecutionBadPartCase::withTrashed()->where('tenant_id', $order->tenant_id)->where('work_order_id', $order->id)
                ->where('card_id', $case->card_id)->where('step_no', $case->step_no)->whereNull('removed_component_id')
                ->where('material_id', $case->material_id)->where('material_revision', $case->material_revision)
                ->where('id', '!=', $case->id)->pluck('id')->all();
            Execution::require($issued->plus($this->replacementIssues($order, $others))->isLessThanOrEqualTo($limit),
                '未安装坏件的累计补发量不能超过本台本工序的 BOM 需求量。');
        } else {
            $component = $case->removedComponent()->where('tenant_id', $order->tenant_id)->where('serial_unit_id', $case->serial_unit_id)
                ->whereNotNull('unbound_at')->where('restores_lot_quota', false)->firstOrFail();
            $removedApproval = $component->substitute_approval_id
                ? DB::table('execution_substitute_approvals')->where('tenant_id', $order->tenant_id)->find($component->substitute_approval_id)
                : null;
            $removedQty = $this->substitutes->projectDecimilliunits($removedApproval, self::decimilliunits($component->quantity));
            Execution::require($issued->isLessThanOrEqualTo($removedQty), '补发量不能超过本单实际拆除的数量。');
        }

        return $case->id;
    }

    private function replacementIssues(WorkOrder $order, array $caseIds): BigRational
    {
        if (! $caseIds) {
            return BigRational::zero();
        }

        return DB::table('execution_transfers as t')->leftJoin('execution_substitute_approvals as a', 'a.id', '=', 't.substitute_approval_id')
            ->where('t.work_order_id', $order->id)->whereIn('t.replacement_case_id', $caseIds)->get(['t.*', 'a.primary_quantity', 'a.actual_quantity'])
            ->reduce(function (BigRational $sum, $row) {
                $amounts = $this->transferDecimilliunits($row);

                return $sum->plus($this->substitutes->projectDecimilliunits($row->substitute_approval_id ? $row : null,
                    $amounts['issued'] - $amounts['written_off'] - $amounts['returned']))->simplified();
            }, BigRational::zero());
    }

    public function verifyIssueCapacity(WorkOrder $order, int $releaseId, array $plan, int $actualId, ?string $actualRevision, float|string $quantity, ?object $approval, bool $replacement = false, bool $fractionalRedelivery = false, bool $consumable = false, ?string $combinedQuantity = null): void
    {
        $primary = (int) ($approval->primary_material_id ?? $actualId);
        $revision = $approval ? $approval->primary_revision : $actualRevision;
        $matches = fn (array $plan) => collect(Execution::directBom($plan))->where('id', $primary)
            ->filter(fn ($line) => $line['revision'] === $revision && (Execution::requiresMaterialBinding($line)
                || ($line['supply_mode'] ?? null) === 'factory_consumable'));
        $inBucket = fn ($line) => (($line['supply_mode'] ?? null) === 'factory_consumable') === $consumable;
        $counts = DB::table('execution_cards')->where('work_order_id', $order->id)->groupBy('release_id')
            ->selectRaw('release_id, count(*) as qty')->pluck('qty', 'release_id');
        $currentReleaseId = (int) $order->execution_release_id;
        $counts[$currentReleaseId] = ($counts[$currentReleaseId] ?? 0) + app(WorkOrderPlanService::class)->launchCapacity($order);
        $bomQuantity = fn (Collection $lines) => $lines->sum(fn ($line) => self::decimilliunits($line['qty']));
        $capacity = $combinedCapacity = BigRational::zero();
        foreach ($counts as $id => $count) {
            $lines = $matches($id === $releaseId ? $plan : Execution::plan($id));
            $capacity = $capacity->plus(BigRational::of($count)->multipliedBy($bomQuantity($lines->filter($inBucket))));
            $combinedCapacity = $combinedCapacity->plus(BigRational::of($count)->multipliedBy($bomQuantity($lines)));
        }
        Execution::require($capacity->isPositive(), '料号或版本未列入锁定 BOM。请注明差异并交工艺按原渠道取得替代批准。');
        // Quarantined replacements have their own cap and never
        // consume capacity reserved for the original BOM quantities.
        $budgeted = $this->postedTransfers($order->id)->whereNull('t.replacement_case_id')
            ->leftJoin('execution_material_voucher_lines as vl', 'vl.id', '=', 't.voucher_line_id');
        $sameBucket = fn ($row) => (bool) $row->is_consumable === $consumable;
        $normal = (clone $budgeted)->join('material_lots as l', 't.material_lot_id', '=', 'l.id')
            ->where('l.material_id', $primary)->whereNull('t.substitute_approval_id')
            ->groupBy('l.id', 'vl.is_consumable')->selectRaw('l.id, vl.is_consumable, sum(t.quantity - t.returned_qty - t.written_off_qty) as net')->get()
            ->filter(fn ($row) => $this->revision(MaterialLot::withTrashed()->findOrFail($row->id)) === $revision);
        $issued = fn ($row) => self::decimilliunits($row->net);
        $alternates = $budgeted->join('execution_substitute_approvals as a', 'a.id', '=', 't.substitute_approval_id')
            ->where('a.primary_material_id', $primary)->where('a.primary_revision', $revision)
            ->get(['vl.is_consumable', 'a.step_no', 'a.primary_quantity', 'a.actual_quantity', 't.release_id', 't.quantity', 't.returned_qty', 't.written_off_qty']);
        $bucketAlternates = $alternates->filter($sameBucket);
        $net = fn (BigRational $sum, $row) => $sum->plus($this->substitutes->projectDecimilliunits($row,
            self::decimilliunits($row->quantity) - self::decimilliunits($row->returned_qty) - self::decimilliunits($row->written_off_qty)))->simplified();
        $extra = self::decimilliunits(DB::table('execution_extra_requests')->where('work_order_id', $order->id)->where('material_id', $primary)
            ->where('material_revision', $revision)->whereNotNull('quality_by')->whereNotNull('engineering_by')->sum('quantity'));
        if ($approval && ! $fractionalRedelivery) {
            $this->substitutes->equivalent($approval, $quantity);
        }
        $quantity = $replacement ? BigRational::zero() : $this->substitutes->projectDecimilliunits($approval, self::decimilliunits($quantity));
        if ($approval) {
            $stepLimit = BigRational::of($counts[$releaseId])->multipliedBy($bomQuantity($matches($plan)->filter($inBucket)->where('step', $approval->step_no)));
            $stepIssued = $bucketAlternates->where('release_id', $releaseId)->where('step_no', $approval->step_no)->reduce($net, BigRational::zero());
            Execution::require($stepIssued->plus($quantity)->isLessThanOrEqualTo($stepLimit), '替代用量超过该锁版工序的主料应领量。');
        }
        $used = $bucketAlternates->reduce($net, $quantity->plus($normal->filter($sameBucket)->sum($issued)));
        Execution::require($used->isLessThanOrEqualTo($capacity->plus($approval ? 0 : $extra)),
            '原料和替代料合计超过该 BOM 应领量。请核对已发料或先退回未用料。');

        // The same extra approval is shared by both supply modes, including all slices of one ERP row.
        if ($extra > 0 || $combinedCapacity->isGreaterThan($capacity)) {
            $incoming = $combinedQuantity === null ? $quantity : BigRational::max($quantity, self::decimilliunits($combinedQuantity));
            $combined = $alternates->reduce($net, $incoming->plus($normal->sum($issued)));
            Execution::require($combined->isLessThanOrEqualTo($combinedCapacity->plus($extra)),
                '主材和辅料合计超过该版本的 BOM 应领量与已批准超领数量。');
        }
    }

    public function netSigned(int $orderId, int $lotId, ?int $approvalId = null, ?int $releaseId = null): float
    {
        return (float) $this->signedBindingTransfers($orderId)->where('t.material_lot_id', $lotId)
            ->where('t.substitute_approval_id', $approvalId)
            ->when($approvalId !== null, fn ($q) => $q->where('t.release_id', $releaseId))
            ->sum(DB::raw(self::SIGNED_QUANTITY));
    }

    public function used(int $orderId, int $lotId, ?int $approvalId = null, ?int $releaseId = null): float
    {
        $used = (float) SerialUnitComponent::where('material_lot_id', $lotId)
            ->where('substitute_approval_id', $approvalId)
            ->where(fn ($q) => $q->whereNull('unbound_at')->orWhere('restores_lot_quota', false))
            ->whereIn('serial_unit_id', $approvalId === null
                ? SerialUnit::where('work_order_id', $orderId)->select('id')
                : DB::table('execution_cards')->where('work_order_id', $orderId)->where('release_id', $releaseId)->select('serial_unit_id'))
            ->sum('quantity');

        return $approvalId === null ? round($used + $this->quarantinedLots($orderId, [$lotId])->get($lotId, 0), 4) : $used;
    }

    public function returnMaterial(WorkOrder $order, int $id, string $code, float $qty, string $ref, string $reason, User $actor): void
    {
        Execution::authorize($actor, InspectionPermissions::RECEIVE);
        Execution::require($qty > 0, '退料数量必须大于零。');
        DB::transaction(fn () => $this->returnLocked($order, $id, $code, $qty, $ref, $reason, $actor), attempts: 3);
    }

    private function returnLocked(WorkOrder $order, int $id, string $code, float $qty, string $ref, string $reason, User $actor): void
    {
        $order = Execution::lockForNoKeyUpdate(WorkOrder::where('tenant_id', $actor->tenant_id))->findOrFail($order->id);
        $row = DB::table('execution_transfers')->where('work_order_id', $order->id)->where('id', $id)->lockForUpdate()->firstOrFail();
        $lot = $this->lockStockLot($order, $code);
        Execution::require($lot->id === $row->material_lot_id, '退料批次与原发料不符。');
        $old = DB::table('execution_returns')->where('transfer_id', $id)->where('reference', $ref)->first();
        if ($old) {
            Execution::require((float) $old->quantity === $qty, '同一退料凭据的数量不一致。');

            return;
        }
        Execution::require($this->postedTransfers($order->id)->where('t.id', $id)->exists(), '原发料单未过账，无法退料。');
        $row->is_consumable = $this->isConsumable($order, $row);
        if ($row->is_consumable) {
            // Lock target consumable balances before computing returnable balance so concurrent
            // consumable_backflush cannot drain shared workshop stock between check and ledger write.
            DB::table('lineside_balances')
                ->where('tenant_id', $order->tenant_id)
                ->where('material_id', $lot->material_id)
                ->where('category', 'consumable')
                ->where('revision_key', LinesideLedger::revision($row->actual_revision ?? null))
                ->whereIn('id', DB::table('lineside_movements')->where('tenant_id', $order->tenant_id)
                    ->where('work_order_id', $order->id)->where('material_lot_id', $lot->id)
                    ->whereIn('movement_type', ['receive_transfer', 'receive_supplement'])->select('balance_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);
        }
        $returnable = $this->returnable($order, $lot, $row);
        if ($returnable < $qty) {
            $signed = $row->is_consumable ? $this->transferQuantities($row)['net_qty']
                : $this->netSigned($order->id, $lot->id, $row->substitute_approval_id, $row->release_id);
            $used = $row->is_consumable ? max(0, $signed - $returnable) : $this->used($order->id, $lot->id, $row->substitute_approval_id, $row->release_id);
            Execution::require(false, '退料数量超过可退余量（当前可退 '.round($returnable, 4).'，已签收 '.round($signed, 4).'，已投用 '.round($used, 4).'）。');
        }
        // Mirror the original booking. ERP-only issues never debited the MES store.
        $issueLine = DB::table('stock_document_lines')->where('stock_document_id', $row->stock_document_id)
            ->where('material_lot_id', $lot->id)->whereNull('deleted_at')->first();
        Execution::require($issueLine !== null, '找不到原发料单明细，无法退料。');
        $doc = $this->document($order, $lot, $qty, StockDocument::TYPE_MATERIAL_RECEIPT, $actor, $ref, (bool) $issueLine->booked_at_source);
        DB::table('execution_returns')->insert(['transfer_id' => $id, 'stock_document_id' => $doc->id, 'quantity' => $qty, 'reference' => $ref,
            'reason' => $reason, 'returned_by' => $actor->id, 'created_at' => now()]);
        $this->stock->post($doc, $actor);
        DB::table('execution_transfers')->where('id', $id)->increment('returned_qty', $qty);
        app(MaterialVoucherService::class)->syncTransfer($order, $row);
        app(LinesideWarehouseService::class)->transfer($order, $id, $qty, $actor, 'return_to_warehouse', $ref, $reason);
    }

    private function isConsumable(WorkOrder $order, object $row): bool
    {
        return $row->is_consumable ?? (! empty($row->voucher_line_id) && ExecutionMaterialVoucherLine::withTrashed()
            ->where('tenant_id', $order->tenant_id)->whereKey($row->voucher_line_id)->where('is_consumable', true)->exists());
    }

    public function returnable(WorkOrder $order, MaterialLot $lot, object $row, ?array $inventory = null): float
    {
        if ($this->isConsumable($order, $row)) {
            // A workshop balance can be shared across orders. Never return another order's receipts.
            $balance = DB::table('lineside_balances as b')->join('lineside_movements as m', 'm.balance_id', '=', 'b.id')
                ->where('b.tenant_id', $order->tenant_id)->where('m.tenant_id', $order->tenant_id)
                ->where('b.material_id', $lot->material_id)->where('b.category', 'consumable')
                ->where('b.revision_key', LinesideLedger::revision($row->actual_revision ?? null))
                ->where('m.work_order_id', $order->id)
                ->whereIn('b.id', DB::table('lineside_movements')->where('tenant_id', $order->tenant_id)
                    ->where('work_order_id', $order->id)->where('material_lot_id', $lot->id)
                    ->whereIn('movement_type', ['receive_transfer', 'receive_supplement'])->select('balance_id'))
                ->groupBy('b.id', 'b.on_hand_qty')->selectRaw('b.on_hand_qty, sum(m.quantity_delta) as remaining')
                ->get()->sum(fn ($b) => max(0, min((float) $b->on_hand_qty, round((float) $b->remaining, 4))));

            return max(0.0, min($this->transferQuantities($row)['net_qty'], round($balance, 4)));
        }
        $lotBalance = round($this->netSigned($order->id, $lot->id, $row->substitute_approval_id, $row->release_id)
            - $this->used($order->id, $lot->id, $row->substitute_approval_id, $row->release_id), 4);
        $free = $lotBalance;
        if (! $lot->isExpired() && in_array($lot->status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)) {
            $stepMaterials = app(StepMaterials::class);
            $free = $row->substitute_approval_id
                ? $stepMaterials->unreservedSubstitute($order, $row, $lotBalance, $inventory)
                : $stepMaterials->unreserved($order, $lot, $inventory, ! empty($row->replacement_case_id) ? (int) $row->replacement_case_id : null);
        }

        return max(0.0, min($lotBalance, $free, $this->transferQuantities($row)['net_qty']));
    }

    private function document(WorkOrder $order, MaterialLot $lot, float $qty, string $type, User $actor, string $ref, bool $bookedAtSource = false): StockDocument
    {
        $materialUnit = $lot->material?->unit_of_measure;
        $unit = $lot->unit_of_measure ?? $materialUnit;

        if ($materialUnit !== null && filled($lot->unit_of_measure)) {
            $countUnits = ['pcs', 'pc', 'piece', 'pieces', 'ea', 'each', 'unit', 'units', '个', '件'];
            $bothCount = in_array(mb_strtolower(trim((string) $lot->unit_of_measure)), $countUnits, true)
                && in_array(mb_strtolower(trim((string) $materialUnit)), $countUnits, true);
            if ($bothCount) {
                $unit = $materialUnit;
            }
        }

        $doc = $this->stock->createDraft(['type' => $type, 'tenant_id' => $order->tenant_id, 'warehouse_id' => $lot->warehouse_id, 'work_order_id' => $order->id, 'notes' => $ref,
            'lines' => [['material_id' => $lot->material_id, 'material_lot_id' => $lot->id, 'lot_number' => $lot->lot_number,
                'quantity' => $qty, 'unit_of_measure' => $unit, 'booked_at_source' => $bookedAtSource]]], $actor);

        return $doc;
    }
}
