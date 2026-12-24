<?php

namespace App\Services\Execution;

use App\Models\ExecutionBadPartCase as BadPartCase;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\ExecutionMaterialVoucherLine as VoucherLine;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\ReceivingLocation;
use App\Models\SerialUnitComponent;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Quality\MaterialLotStopService;
use App\Support\InspectionPermissions;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MaterialVoucherService
{
    public function __construct(
        private MaterialHandoffService $handoff,
        private SubstituteApprovals $substitutes,
        private LotSerialRegistry $registry,
    ) {}

    public function ensureReleaseVoucher(WorkOrder $wo, ?User $actor = null): ?Voucher
    {
        return DB::transaction(function () use ($wo, $actor) {
            $order = Execution::lockForNoKeyUpdate(WorkOrder::where('tenant_id', $wo->tenant_id))->findOrFail($wo->id);
            abort_if($actor && $order->tenant_id !== $actor->tenant_id, 404);
            if (! $order->execution_release_id) {
                return null;
            }

            $source = "release:{$order->id}:{$order->execution_release_id}";
            $existing = Voucher::where('tenant_id', $order->tenant_id)->where('source_key', $source)->first();
            if ($existing) {
                return $existing;
            }

            $plan = Execution::plan($order->execution_release_id);
            $bom = array_values(array_filter(Execution::directBom($plan), fn (array $row) => Execution::requiresMaterialBinding($row)
                || (($row['supply_mode'] ?? null) === 'factory_consumable' && $row['qty'] > 0)));
            if ($bom === []) {
                return null;
            }

            $materials = Material::withTrashed()->where('tenant_id', $order->tenant_id)->whereKey(array_column($bom, 'id'))->get()->keyBy('id');
            $lines = array_map(fn (array $row) => $this->lineData($materials->get($row['id']), $row, round($row['qty'] * $order->planned_qty, 4)), $bom);

            return $this->create($order, $lines, $actor, ['voucher_type' => Voucher::AUTO_ON_RELEASE, 'source_key' => $source]);
        });
    }

    public function createProductionRequest(WorkOrder $wo, array $lines, User $actor, ?string $notes = null, string $priority = 'normal', ?int $warehouseId = null, bool $useExplicitWarehouse = false): Voucher
    {
        abort_unless(Execution::can($actor, Execution::OPERATE) || Execution::can($actor, Execution::MATERIAL_SIGN), 403);
        Execution::require($lines !== [] && in_array($priority, ['normal', 'urgent'], true), 'Provide materials and a valid priority.');

        return DB::transaction(function () use ($wo, $lines, $actor, $notes, $priority, $warehouseId, $useExplicitWarehouse) {
            $order = Execution::order($wo->id, $actor);
            Execution::require($order->execution_release_id && in_array($order->status, [WorkOrder::STATUS_ACCEPTED, WorkOrder::STATUS_IN_PROGRESS], true),
                'Select a released work order that can receive material.');
            $bom = collect(Execution::directBom(Execution::plan($order->execution_release_id)));
            $materials = Material::where('tenant_id', $order->tenant_id)->whereKey(array_column($lines, 'material_id'))->get()->keyBy('id');
            $rows = [];
            foreach ($lines as $line) {
                $material = $materials->get($line['material_id'] ?? null);
                $matches = $bom->where('id', $material?->id)
                    ->when(isset($line['step_no']), fn ($rows) => $rows->where('step', $line['step_no']))
                    ->when(array_key_exists('material_revision', $line), fn ($rows) => $rows->whereStrict('revision', $line['material_revision']));
                Execution::require($matches->count() === 1, 'Select one matching material, revision and step from the locked BOM.');
                $row = $matches->first();
                Execution::require(($row['supply_mode'] ?? 'factory_bind') !== 'supplier_provided', '供应商随件物料不能申请工厂领料。');
                $rows[] = $this->lineData($material, $row, $this->quantity($line['qty_requested'] ?? $line['quantity'] ?? null))
                    + ['notes' => $line['notes'] ?? null];
            }

            $attributes = ['voucher_type' => Voucher::PRODUCTION_REQUEST, 'notes' => $notes, 'priority' => $priority];
            if ($useExplicitWarehouse) {
                $attributes['warehouse_id'] = $warehouseId;
            }

            return $this->create($order, $rows, $actor, $attributes);
        });
    }

    public function createEmergencyReissue(BadPartCase $case, User $actor, ?float $qty = null, ?string $notes = null): Voucher
    {
        Execution::authorize($actor, Execution::OPERATE);

        return DB::transaction(function () use ($case, $actor, $qty, $notes) {
            $order = Execution::order($case->work_order_id, $actor, shiftSupport: true);
            $case = BadPartCase::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)->lockForUpdate()->findOrFail($case->id);
            if ($case->emergency_voucher_id) {
                $voucher = Voucher::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)
                    ->where('bad_part_case_id', $case->id)->findOrFail($case->emergency_voucher_id);
                Execution::require($qty === null || (float) $voucher->lines()->sole()->qty_requested === $qty, '已有紧急补发单的数量与本次申请不一致。');

                return $voucher;
            }
            Execution::require(BadPartWorkflowService::canRequestEmergencyReissue($case) && $case->quarantine_scanned_at && $case->material_id,
                '请先确认坏件物料并扫码隔离后再申请补发。');
            $quantity = $this->quantity($qty ?? $case->quantity);
            Execution::require($quantity <= (float) $case->quantity, '紧急补发量不能超过已登记的坏件数量。');

            $cardless = $case->serial_unit_id === null;
            if ($cardless) {
                Execution::require($case->card_id === null && $case->removed_component_id === null && $case->material_lot_id
                    && $order->execution_release_id && in_array($order->status, [WorkOrder::STATUS_ACCEPTED, WorkOrder::STATUS_IN_PROGRESS], true),
                    '请为已下达或生产中的工单选择已隔离的开箱坏件。');
                $releaseId = $order->execution_release_id;
            } else {
                Execution::require($case->card_id !== null, '请先确认坏件对应的执行卡。');
                $releaseId = DB::table('execution_cards')->where(['id' => $case->card_id, 'work_order_id' => $order->id,
                    'serial_unit_id' => $case->serial_unit_id])->firstOrFail(['release_id'])->release_id;
            }
            $material = Material::query()->when(! $cardless, fn ($q) => $q->withTrashed())
                ->where('tenant_id', $order->tenant_id)->findOrFail($case->material_id);
            $matches = collect(Execution::directBom(Execution::plan($releaseId)))
                ->where('id', $material->id)->whereStrict('revision', $case->material_revision)
                ->when($case->step_no !== null, fn ($rows) => $rows->where('step', $case->step_no));
            if ($cardless) {
                $matches = $matches->reject(fn ($row) => ($row['supply_mode'] ?? null) === 'supplier_provided');
                Execution::require($matches->isNotEmpty(), '开箱坏件的物料、版本和工序须与工单锁定的工厂供料清单一致。');
                Execution::require($matches->map(fn ($row) => $row['supply_mode'] ?? 'factory_bind')->unique()->count() === 1,
                    '该物料有多种供料方式，请指定坏件所属工序。');
                Execution::require($matches->map(fn ($row) => Execution::captureMode($row, $material->tracking_type))->unique()->count() === 1,
                    '该物料有多种追溯采集方式，请指定坏件所属工序。');
            }
            $matched = $matches->first();
            $issueSteps = $cardless ? $matches->map(fn ($row) => $row['issue_step'] ?? null)->unique()->values() : collect();
            $issueStep = $cardless && $issueSteps->count() === 1 ? $issueSteps->first() : null;
            $voucher = $this->create($order, [$this->lineData($material, [
                'id' => $material->id, 'code' => $case->material_code, 'revision' => $case->material_revision, 'step' => $case->step_no,
                ...($issueStep !== null && (int) $issueStep !== (int) $case->step_no ? ['issue_step' => (int) $issueStep] : []),
                'supply_mode' => $matched['supply_mode'] ?? 'factory_bind',
                'tracking_type' => $matched['tracking_type'] ?? $material->tracking_type,
                'capture_mode' => $matched['capture_mode'] ?? $matched['tracking_type'] ?? $material->tracking_type,
                'requires_line_sign' => $matches->count() !== 1 || ($matched['requires_line_sign'] ?? true) !== false,
            ], $quantity)], $actor, [
                'voucher_type' => Voucher::EMERGENCY_REISSUE,
                'priority' => 'urgent',
                'execution_release_id' => $releaseId,
                'serial_unit_id' => $case->serial_unit_id,
                'bad_part_case_id' => $case->id,
                'notes' => $notes,
            ]);
            // Replenishing a lineside swap must preserve its installation and retest progress.
            $changes = ['emergency_voucher_id' => $voucher->id];
            if ($case->status === BadPartCase::QUARANTINED || ($cardless && $case->status === BadPartCase::CLOSED)) {
                $changes += ['status' => BadPartCase::REISSUE_REQUESTED, 'closed_by' => null, 'closed_at' => null];
            }
            $case->update($changes);

            return $voucher;
        });
    }

    public function batchIssue(Voucher $voucher, array $items, string $baseReference, User $issuer, ?Collection $issuedIds = null): Voucher
    {
        Execution::authorize($issuer, InspectionPermissions::RECEIVE);
        Execution::require($items !== [] && count($items) <= 100, '请提供 1 至 100 条待发料明细。');
        $baseReference = trim($baseReference);
        Execution::require($baseReference !== '' && mb_strlen($baseReference) <= 48, '请提供有效的批量发料凭据前缀（不超过 48 位）。');

        return app(LinesideWarehouseService::class)->transaction(function () use ($voucher, $items, $baseReference, $issuer, $issuedIds) {
            [, $voucher] = $this->lockVoucher($voucher, $issuer);
            Execution::require(! in_array($voucher->status, [Voucher::CLOSED, Voucher::CANCELLED], true), '该发料单已关闭或取消，无法发料。');
            $lines = Execution::lockForNoKeyUpdate($voucher->lines()->where('tenant_id', $issuer->tenant_id)->reorder('id'))->get()->keyBy('id');
            $this->prelockBatchIssueResources($lines, $items, $issuer->tenant_id);
            $batchIssuedIds = $issuedIds !== null ? collect() : null;
            foreach (array_values($items) as $index => $item) {
                $seq = $index + 1;
                $line = $lines->get((int) ($item['line_id'] ?? 0));
                Execution::require($line !== null, "第 {$seq} 项指定的发料单行不存在。");
                try {
                    $this->issueLine($voucher, $line, [
                        'lot' => $item['lot'] ?? null, 'quantity' => $item['quantity'] ?? null,
                        'reference' => $baseReference.'-'.$seq, 'substitute_approval_id' => $item['substitute_approval_id'] ?? null,
                        'serials' => $item['serials'] ?? [],
                    ], $issuer, $batchIssuedIds);
                } catch (ValidationException $exception) {
                    $message = collect($exception->errors())->flatten()->first();
                    $message = match ($message) {
                        'The issue quantity exceeds the outstanding voucher line quantity.' => '发料数量超过该行待发数量。',
                        'The scanned material and revision do not match the voucher line.' => '物料或版本与发料单行不符。',
                        'Enter a valid quantity with up to four decimal places.' => '请输入有效发料数量，最多保留四位小数。',
                        'The tagged dispatch reference exceeds 100 characters.' => '发料凭据过长，请缩短凭据前缀。',
                        default => $message,
                    };
                    throw ValidationException::withMessages(['execution' => "第 {$line->line_no} 行（{$line->material_code}）：".$message]);
                }
            }
            if ($issuedIds !== null && $batchIssuedIds !== null) {
                $batchIssuedIds->each(fn ($id) => $issuedIds->push($id));
            }

            return $voucher->refresh();
        }, 3);
    }

    /**
     * Pre-lock all materials, material_lots, and receiving_locations touched by a
     * batchIssue in strict global ascending ID order to prevent AB-BA deadlocks (R-05).
     */
    private function prelockBatchIssueResources(Collection $lines, array $items, ?int $tenantId): void
    {
        $lotCodes = array_values(array_unique(array_filter(
            array_map(fn ($item) => trim((string) ($item['lot'] ?? '')), $items),
            fn (string $code) => $code !== '',
        )));
        $matchedLots = $lotCodes === []
            ? collect()
            : MaterialLot::where('tenant_id', $tenantId)
                ->whereIn('lot_number', $lotCodes)
                ->get(['id', 'material_id', 'warehouse_id', 'inspection_id', 'extra_data']);

        $materialIds = collect($items)
            ->map(fn ($item) => $lines->get((int) ($item['line_id'] ?? 0))?->material_id)
            ->merge($matchedLots->pluck('material_id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values();
        if ($materialIds->isNotEmpty()) {
            Execution::lockForNoKeyUpdate(Material::where('tenant_id', $tenantId)->whereIntegerInRaw('id', $materialIds)->orderBy('id'))->get(['id']);
        }

        $lotIds = $matchedLots->pluck('id')->map(fn ($id) => (int) $id)->unique()->sort()->values();
        if ($lotIds->isNotEmpty()) {
            Execution::lockForNoKeyUpdate(MaterialLot::where('tenant_id', $tenantId)->whereIntegerInRaw('id', $lotIds)->orderBy('id'))->get(['id']);
        }

        if ($matchedLots->isNotEmpty()) {
            ['binIds' => $binIds] = MaterialHandoffService::resolveLotBinIds($matchedLots, $tenantId);
            $sortedBinIds = $binIds->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values();
            if ($sortedBinIds->isNotEmpty()) {
                Execution::lockForNoKeyUpdate(ReceivingLocation::where('tenant_id', $tenantId)->whereIntegerInRaw('id', $sortedBinIds)->orderBy('id'))->get(['id']);
            }
        }
    }

    public function issueLine(Voucher $voucher, VoucherLine $line, array $payload, User $issuer, ?Collection $issuedIds = null): VoucherLine
    {
        Execution::authorize($issuer, InspectionPermissions::RECEIVE);
        $quantity = $this->quantity($payload['quantity'] ?? null);
        $lotCode = trim((string) ($payload['lot'] ?? ''));
        $reference = trim((string) ($payload['reference'] ?? Str::ulid()));
        Execution::require($reference !== '', 'Provide a valid dispatch reference.');
        $approvalId = isset($payload['substitute_approval_id']) ? (int) $payload['substitute_approval_id'] : null;
        $serials = $payload['serials'] ?? [];
        Execution::require(is_array($serials), '请按列表录入零件序列号。');

        return app(LinesideWarehouseService::class)->transaction(function () use ($voucher, $line, $quantity, $lotCode, $reference, $approvalId, $serials, $issuer, $issuedIds) {
            [$order, $voucher] = $this->lockVoucher($voucher, $issuer);
            $line = Execution::lockForNoKeyUpdate($voucher->lines()->where('tenant_id', $issuer->tenant_id))->findOrFail($line->id);
            $reference = $voucher->voucher_no.'/'.$line->line_no.'/'.$reference;
            Execution::require(mb_strlen($reference) <= 100, 'The tagged dispatch reference exceeds 100 characters.');
            $prior = DB::table('execution_transfers')->where('work_order_id', $order->id)->where('reference', $reference)->first();
            if ($prior) {
                abort_unless($prior->voucher_line_id === $line->id, 409);
                $this->handoff->dispatch($order, $lotCode, $quantity, $reference, $issuer, $approvalId, $voucher->execution_release_id, $line);
                $lot = Execution::lockForNoKeyUpdate(MaterialLot::where('tenant_id', $issuer->tenant_id)->where('lot_number', $lotCode))->first();
                if ($lot) {
                    $this->registry->assertReplayMatches($lot, $prior->id, $serials);
                }

                return $line;
            }
            Execution::require(! in_array($voucher->status, [Voucher::CLOSED, Voucher::CANCELLED], true), 'This voucher is closed for issue.');
            $lot = $this->handoff->lockStockLot($order, $lotCode);
            $lotWarehouse = $lot->warehouse_id === null ? null : Warehouse::where('tenant_id', $issuer->tenant_id)
                ->active()->forIssuableMaterials()->find($lot->warehouse_id);
            Execution::require($lotWarehouse !== null, '该批次所在仓库不存在、已停用或不可发料。');
            $revision = $this->handoff->revision($lot);
            $approval = $approvalId === null ? null : $this->substitutes->match(
                $order, $voucher->execution_release_id, $approvalId, $lot->material_id, $revision, $line->step_no
            );
            Execution::require((int) ($approval->primary_material_id ?? $lot->material_id) === $line->material_id
                && ($approval ? $approval->primary_revision : $revision) === $line->material_revision,
                'The scanned material and revision do not match the voucher line.');
            $totals = $this->lineTotals($this->transfers($voucher)->where('t.voucher_line_id', $line->id)
                ->get(['t.*', 'a.primary_quantity', 'a.actual_quantity']));
            $equivalent = $this->substitutes->projectDecimilliunits($approval, MaterialHandoffService::decimilliunits($quantity));
            $issued = $totals['netIssued'];
            Execution::require($issued->plus($equivalent)->isLessThanOrEqualTo($this->requestedDecimilliunits($line)),
                'The issue quantity exceeds the outstanding voucher line quantity.');

            $lot->loadMissing('material');
            $toRegister = $this->registry->prepareForIssue($lot, $line, $quantity, $serials);
            // Existing vouchers and substitutes may predate the serialized subassembly rule.
            if (($lot->extra_data['source'] ?? null) === SemiFinishedStockService::SOURCE && ! $line->requires_line_sign) {
                $line->update(['requires_line_sign' => true]);
            }
            $transfer = $this->handoff->dispatch($order, $lotCode, $quantity, $reference, $issuer, $approvalId,
                $voucher->execution_release_id, $line->setRelation('voucher', $voucher),
                requiresSerial: $this->registry->requiresSerialRegistration($line, $lot));
            if ($toRegister !== []) {
                $this->registry->registerForIssue($lot, $line, $transfer->id, $revision, $toRegister);
            }
            $line->update([
                'linked_transfer_ids' => [...($line->linked_transfer_ids ?? []), $transfer->id],
                'linked_stock_document_ids' => [...($line->linked_stock_document_ids ?? []), $transfer->stock_document_id],
            ]);
            $voucher->fill(['issued_by' => $issuer->id, 'issued_at' => now()]);
            if ($line->requires_line_sign === false) {
                $this->handoff->autoSign($order, $transfer->id, $issuer);
                $voucher->fill(['received_by' => $issuer->id, 'received_at' => now()]);
            }
            if ($voucher->erp_sync_status === 'posted') {
                $voucher->fill(['erp_sync_status' => 'pending', 'erp_synced_at' => null]);
            }
            $this->refreshStatus($voucher);
            $issuedIds?->push($transfer->id);

            return $line->refresh();
        }, 3);
    }

    /**
     * Explicit selections are atomic. A whole voucher skips blocked lots, including
     * earlier receipts, without overwriting a shortage or a previous signer.
     */
    public function batchReceive(Voucher|Collection $selection, array $input, User $actor, ?Workstation $station = null): array
    {
        Execution::authorize($actor, Execution::MATERIAL_SIGN);
        $transferIds = isset($input['items']) ? array_column($input['items'], 'transfer_id') : ($input['transfer_ids'] ?? null);
        $lineIds = $input['line_ids'] ?? null;
        $targets = $selection instanceof Voucher ? collect([$selection]) : $selection;
        Execution::require($targets->isNotEmpty() && $transferIds !== [] && $lineIds !== [], '请选择有效的待签发料单或批次。');

        $warehouse = app(LinesideWarehouseService::class);

        return $warehouse->transaction(function () use ($targets, $actor, $station, $transferIds, $lineIds, $warehouse) {
            // A terminal selection may span orders. Acquire each lock class in ID order.
            $orders = $targets->pluck('work_order_id')->unique()->sort()->mapWithKeys(function ($id) use ($actor, $station) {
                $order = Execution::order($id, $actor);
                abort_if($station && (! $station->line_id || $order->line_id !== $station->line_id), 404);

                return [$id => $order];
            });
            $vouchers = Execution::lockForNoKeyUpdate(Voucher::where('tenant_id', $actor->tenant_id)->whereIn('work_order_id', $orders->keys())
                ->whereKey($targets->pluck('id')->all())->orderBy('id'))->get()->keyBy('id');
            abort_unless($vouchers->count() === $targets->count(), 404);
            abort_if($vouchers->whereIn('status', [Voucher::CANCELLED, Voucher::CLOSED])->isNotEmpty(), 409, '发料单已取消或关闭，无法签收。');
            $lines = Execution::lockForNoKeyUpdate(VoucherLine::where('tenant_id', $actor->tenant_id)->whereIn('voucher_id', $vouchers->keys())
                ->orderBy('id'))->get()->keyBy('id');
            Execution::require(! array_diff($lineIds ?? [], $lines->keys()->all()), '所选发料行不属于当前发料单。');
            $transfers = Execution::lockForNoKeyUpdate(DB::table('execution_transfers')->whereIn('work_order_id', $orders->keys())
                ->whereIn('voucher_line_id', $lineIds ?? $lines->keys())
                ->when($transferIds !== null, fn ($q) => $q->whereIn('id', $transferIds))
                ->orderBy('id'))->get();
            Execution::require($transferIds === null || count($transferIds) === $transfers->count(), '所选批次不存在或不属于当前发料单。');
            $lots = Execution::lockForNoKeyUpdate(MaterialLot::where('tenant_id', $actor->tenant_id)->whereIn('id', $transfers->pluck('material_lot_id')->unique())
                ->orderBy('id'))->get()->keyBy('id');
            $posted = StockDocument::where('tenant_id', $actor->tenant_id)->where('type', StockDocument::TYPE_MATERIAL_ISSUE)
                ->where('status', StockDocument::STATUS_POSTED)
                ->whereIn('id', $transfers->pluck('stock_document_id'))->pluck('work_order_id', 'id');
            $reasons = $this->receiptBlocks($transfers, $lines, $lots, $posted, $actor);
            $skipped = [];
            $signed = collect();
            foreach ($transfers as $row) {
                $line = $lines[$row->voucher_line_id];
                abort_unless($vouchers[$line->voucher_id]->work_order_id === $row->work_order_id, 404);
                $reason = $reasons[$row->id];
                if ($reason === null) {
                    $signed->push($row);

                    continue;
                }
                $lot = $lots->get($row->material_lot_id)?->lot_number;
                if ($transferIds !== null || ($lineIds !== null && ! $row->signed_at)) {
                    Execution::require(false, "第 {$line->line_no} 行批次 {$lot} 无法签收：{$reason}。");
                }
                $skipped[] = ['transfer_id' => $row->id, 'line_id' => $line->id, 'lot' => $lot, 'reason' => $reason];
            }
            Execution::require($signed->isNotEmpty(), '没有可签收的待签批次。'.implode('。', array_unique(array_column($skipped, 'reason'))));
            Execution::require(! array_diff($lineIds ?? [], $signed->pluck('voucher_line_id')->all()), '部分所选发料行没有可签收的待签批次，请刷新后重选。');

            // Copy the database decimal exactly and refresh each affected voucher only once.
            $ids = $signed->pluck('id')->all();
            $updated = DB::table('execution_transfers')->whereIn('id', $ids)->whereNull('signed_at')
                ->update(['received_qty' => DB::raw('quantity'), 'signed_by' => $actor->id, 'signed_at' => now()]);
            Execution::require($updated === count($ids), '部分批次已被签收，请刷新后重试。');
            foreach ($signed as $row) {
                $warehouse->transfer($orders[$row->work_order_id], $row->id, (string) $row->quantity, $actor);
            }
            foreach ($signed->unique(fn ($row) => $lines[$row->voucher_line_id]->voucher_id) as $row) {
                $this->syncTransfer($orders[$row->work_order_id], $row, $actor);
            }

            return ['signed_count' => count($ids), 'signed_transfer_ids' => $ids, 'skipped' => $skipped];
        }, 3);
    }

    /** The detail view previews the same checks that the batch applies under lock. */
    public function receiptBlocks(Collection $transfers, Collection $lines, Collection $lots, Collection $posted, User $actor): Collection
    {
        $stopped = MaterialLotStopService::stoppedLots()->whereIn('l.material_lot_id', $lots->keys())
            ->pluck('l.material_lot_id')->flip();

        return $transfers->mapWithKeys(function ($row) use ($lines, $lots, $posted, $stopped, $actor) {
            $lot = $lots->get($row->material_lot_id);
            $reason = match (true) {
                (bool) $row->auto_signed, $lines[$row->voucher_line_id]->requires_line_sign === false => '免签物料已自动签收',
                $row->signed_at !== null => '该批次已签收',
                $posted->get($row->stock_document_id) !== $row->work_order_id => '发料库存单据未过账或无效',
                default => $this->pendingReceiptBlock($row, $lot, $actor, $stopped->has($row->material_lot_id)),
            };

            return [$row->id => $reason];
        });
    }

    public function pendingReceiptBlock(object $row, ?MaterialLot $lot, User $actor, bool $stopped): ?string
    {
        return match (true) {
            $row->issued_by !== null && (int) $row->issued_by === $actor->id => '发料人与签收人不能为同一账号',
            ! $lot, ! in_array($lot->status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true),
            $stopped, $lot->isExpired() => '批次已冻结、停用、过期或未放行',
            $row->substitute_approval_id !== null && $row->actual_revision !== $this->handoff->revision($lot) => '实收物料版本与替代发料记录不符',
            default => null,
        };
    }

    public function receiveLine(Voucher $voucher, VoucherLine $line, array $payload, User $receiver): VoucherLine
    {
        Execution::authorize($receiver, Execution::MATERIAL_SIGN);
        $quantity = $this->quantity($payload['quantity'] ?? null, allowZero: true);

        return DB::transaction(function () use ($voucher, $line, $payload, $receiver, $quantity) {
            [$order, $voucher] = $this->lockVoucher($voucher, $receiver);
            $line = $voucher->lines()->where('tenant_id', $receiver->tenant_id)->lockForUpdate()->findOrFail($line->id);
            $transfers = DB::table('execution_transfers')->where('work_order_id', $order->id)->where('voucher_line_id', $line->id);
            $ids = (clone $transfers)->pluck('id')->all();
            $transferId = (int) ($payload['transfer_id'] ?? (count($ids) === 1 ? $ids[0] : 0));
            Execution::require(in_array($transferId, $ids, true), 'Select a transfer issued for this voucher line.');
            $transfer = $transfers->where('id', $transferId)->lockForUpdate()->firstOrFail();
            Execution::require($voucher->status !== Voucher::CANCELLED
                && ($voucher->status !== Voucher::CLOSED || $transfer->signed_at), 'This voucher is closed for receipt.');
            if (! $transfer->signed_at && $quantity < (float) $transfer->quantity) {
                $line->update(['discrepancy_reason' => trim((string) ($payload['discrepancy_reason'] ?? '')) ?: 'Received quantity is below the issued quantity.']);
            }
            $this->handoff->sign($order, $transferId, trim((string) ($payload['lot'] ?? '')), $quantity, $receiver);

            return $line->refresh();
        });
    }

    public function syncTransfer(WorkOrder $order, object $transfer, ?User $receiver = null): void
    {
        if (! $transfer->voucher_line_id) {
            return;
        }
        $line = VoucherLine::withTrashed()->where('tenant_id', $order->tenant_id)->findOrFail($transfer->voucher_line_id);
        $voucher = Voucher::where('tenant_id', $order->tenant_id)->where('work_order_id', $order->id)->lockForUpdate()->find($line->voucher_id);
        if ($voucher) {
            if ($receiver) {
                $voucher->fill(['received_by' => $receiver->id, 'received_at' => now()]);
            }
            $this->refreshStatus($voucher);
        }
    }

    public function stampErpVoucher(Voucher $voucher, array $payload, User $actor): Voucher
    {
        Execution::authorize($actor, InspectionPermissions::RECEIVE);
        $number = trim((string) ($payload['erp_voucher_no'] ?? ''));
        $status = $payload['erp_sync_status'] ?? 'posted';
        Execution::require(in_array($status, ['pending', 'posted', 'discrepancy', 'not_required'], true)
            && mb_strlen($number) <= 128 && ($status !== 'posted' || $number !== ''), 'Provide a valid ERP number and sync status.');

        return DB::transaction(function () use ($voucher, $payload, $actor, $number, $status) {
            [, $voucher] = $this->lockVoucher($voucher, $actor);
            Execution::require($voucher->status !== Voucher::CANCELLED, 'A cancelled voucher cannot be stamped.');
            if ($status === 'posted') {
                $documents = StockDocument::where('tenant_id', $actor->tenant_id)->where('work_order_id', $voucher->work_order_id)
                    ->whereIn('id', $this->transfers($voucher)->select('t.stock_document_id'))
                    ->where('type', StockDocument::TYPE_MATERIAL_ISSUE)->where('status', StockDocument::STATUS_POSTED)
                    ->orderBy('id')->lockForUpdate()->get();
                foreach ($documents as $document) {
                    $stamp = $document->voucher_erp_stamp;
                    if (blank($document->erp_reference) || ($document->erp_synced_at === null
                        && ($stamp['voucher_id'] ?? null) === $voucher->id && $document->erp_reference === ($stamp['reference'] ?? null))) {
                        StockDocument::whereKey($document->id)->update([
                            'erp_reference' => $number,
                            'voucher_erp_stamp' => Execution::json(['voucher_id' => $voucher->id, 'reference' => $number]),
                        ]);
                    }
                }
            }
            $voucher->update([
                'erp_voucher_no' => $number === '' ? null : $number,
                'erp_sync_status' => $status,
                'erp_synced_at' => $status === 'posted' ? now() : null,
                'erp_notes' => $payload['erp_notes'] ?? null,
            ]);

            return $voucher;
        });
    }

    public function closeVoucher(Voucher $voucher, User $actor, ?string $exceptionReason = null): Voucher
    {
        Execution::authorize($actor, InspectionPermissions::RECEIVE);

        return DB::transaction(function () use ($voucher, $actor, $exceptionReason) {
            [, $voucher] = $this->lockVoucher($voucher, $actor);
            if ($voucher->status !== Voucher::CLOSED) {
                Execution::require($voucher->status !== Voucher::CANCELLED, 'A cancelled voucher cannot be closed.');
                $balance = $this->refreshStatus($voucher);
                $emergency = $voucher->voucher_type === Voucher::EMERGENCY_REISSUE;
                $exception = $emergency && $balance['settled'] && ($balance['hasWriteOff'] || $balance['hasReturn'])
                    && in_array($voucher->status, [Voucher::DISCREPANCY, Voucher::RECEIVED, Voucher::ISSUED], true) && filled($exceptionReason);
                Execution::require($voucher->status === Voucher::RECEIVED
                    || (! $emergency && $balance['allIssued'] && $balance['settled']) || $exception,
                    '请先完成签收，或结清补发单退料、核销并填写放弃补发的原因。');
                if ($exception && $voucher->status !== Voucher::RECEIVED) {
                    $case = $voucher->badPartCase()->where('tenant_id', $actor->tenant_id)->where('emergency_voucher_id', $voucher->id)
                        ->where('work_order_id', $voucher->work_order_id)->lockForUpdate()->firstOrFail();
                    if ($case->isLinesideReplenishment()) {
                        if (! $this->hasNetIssuedMaterial($voucher)) {
                            $case->update(['emergency_voucher_id' => null]);
                        }
                    } elseif ($case->status !== BadPartCase::CANCELLED) {
                        Execution::require($case->status === BadPartCase::REISSUE_REQUESTED, '坏件单状态已变更，请核对后再关闭补发单。');
                        Execution::require(! $this->hasNetIssuedMaterial($voucher), '该紧急补发单仍有净发料余量，请先办结退料后再关闭并作废坏件单。');
                        $disposed = $case->serial_unit_id === null && $case->quarantine_disposition !== null;
                        $case->update($disposed ? [
                            'emergency_voucher_id' => null,
                            'status' => BadPartCase::CLOSED,
                            'closed_by' => $case->quarantine_disposed_by,
                            'closed_at' => $case->quarantine_disposed_at,
                        ] : [
                            'status' => BadPartCase::CANCELLED,
                            'closed_by' => $actor->id,
                            'closed_at' => now(),
                        ]);
                    }
                    $voucher->exception_reason = trim($exceptionReason);
                }
                $voucher->update(['status' => Voucher::CLOSED]);
            }

            return $voucher;
        });
    }

    public function cancelVoucher(Voucher $voucher, User $actor, string $reason): Voucher
    {
        abort_unless(Execution::can($actor, InspectionPermissions::RECEIVE)
            || Execution::can($actor, Execution::OPERATE)
            || Execution::can($actor, Execution::MATERIAL_SIGN), 403);
        Execution::require(trim($reason) !== '', 'Enter a cancellation reason.');

        return DB::transaction(function () use ($voucher, $actor, $reason) {
            [, $voucher] = $this->lockVoucher($voucher, $actor);
            if ($voucher->voucher_type === Voucher::AUTO_ON_RELEASE) {
                Execution::authorize($actor, InspectionPermissions::RECEIVE);
            }
            if ($voucher->status !== Voucher::CANCELLED) {
                Execution::require(! $this->hasIssuedMaterial($voucher),
                    'Material has already been issued for this voucher.');
                $voucher->update(['status' => Voucher::CANCELLED, 'cancelled_reason' => trim($reason)]);
                $case = $voucher->badPartCase()->where('tenant_id', $actor->tenant_id)->where('emergency_voucher_id', $voucher->id)
                    ->where('work_order_id', $voucher->work_order_id)->lockForUpdate()->first();
                if ($case?->status === BadPartCase::REISSUE_REQUESTED) {
                    $disposed = $case->serial_unit_id === null && $case->quarantine_disposition !== null;
                    $case->update([
                        'emergency_voucher_id' => null,
                        'status' => $disposed ? BadPartCase::CLOSED : BadPartCase::QUARANTINED,
                        ...($disposed ? ['closed_by' => $case->quarantine_disposed_by, 'closed_at' => $case->quarantine_disposed_at] : []),
                    ]);
                } elseif ($case?->isLinesideReplenishment()) {
                    $case->update(['emergency_voucher_id' => null]);
                }
            }

            return $voucher;
        });
    }

    private function lockReleaseVouchers(WorkOrder $order): Collection
    {
        return Voucher::where('tenant_id', $order->tenant_id)->where('work_order_id', $order->id)
            ->where('voucher_type', Voucher::AUTO_ON_RELEASE)
            ->whereIn('status', [Voucher::REQUESTED, Voucher::PICKING, Voucher::PARTIAL_RECEIVED, Voucher::ISSUED, Voucher::DISCREPANCY, Voucher::RECEIVED])
            ->orderBy('id')->lockForUpdate()->get();
    }

    /** The caller holds the work order lock in the plan cancellation transaction. */
    public function cancelUnissuedReleaseVouchers(WorkOrder $order, string $reason): void
    {
        foreach ($this->lockReleaseVouchers($order) as $voucher) {
            if (! $this->hasIssuedMaterial($voucher)) {
                $voucher->update([
                    'status' => Voucher::CANCELLED,
                    'cancelled_reason' => '随工单计划取消：'.$reason,
                ]);
            }
        }
        $this->adjustUnissuedReleaseVouchers($order, 0, $reason);
    }

    /** Match each voucher line to its locked BOM requirement in primary material units. */
    public function perUnitDecimilliunits(array $plan, Collection $lines): Collection
    {
        $bom = collect(Execution::directBom($plan))->groupBy('id');

        return $lines->keyBy('id')->map(function (VoucherLine $line) use ($bom): ?int {
            $matches = $bom->get($line->material_id, collect())->whereStrict('revision', $line->material_revision)
                ->when($line->step_no !== null, fn ($rows) => $rows->where('step', $line->step_no))
                ->filter(fn ($item) => $line->is_consumable ? ($item['supply_mode'] ?? null) === 'factory_consumable'
                    : Execution::requiresMaterialBinding($item));

            return $matches->isEmpty() ? null : $matches->sum(fn ($item) => MaterialHandoffService::decimilliunits($item['qty']));
        });
    }

    /** Called under the plan adjustment's order lock. Keep the original issue history intact. */
    public function adjustUnissuedReleaseVouchers(WorkOrder $order, int $newTarget, string $reason): void
    {
        foreach ($this->lockReleaseVouchers($order) as $voucher) {
            $lines = $voucher->lines()->where('tenant_id', $order->tenant_id)->lockForUpdate()->get();
            // A cancelled order has no remaining demand, even for legacy lines without a BOM match.
            $quantities = $newTarget === 0 ? null : $this->perUnitDecimilliunits(
                Execution::plan($voucher->execution_release_id ?? $order->execution_release_id), $lines
            );
            foreach ($lines as $line) {
                $perUnit = $newTarget === 0 ? 0 : $quantities->get($line->id);
                if ($perUnit === null) {
                    continue;
                }
                $desired = BigRational::of($perUnit)->multipliedBy($newTarget)->toScale(0, RoundingMode::Ceiling);
                if ($desired->isLessThan($this->requestedDecimilliunits($line))) {
                    $line->update(['qty_requested' => (string) $desired->withPointMovedLeft(4)]);
                }
            }
            $this->refreshStatus($voucher);
        }
    }

    public function hasNetIssuedMaterial(Voucher $voucher): bool
    {
        $rows = $this->transfers($voucher)->get(['t.*']);
        if ($rows->isEmpty()) {
            return $this->hasIssuedMaterial($voucher);
        }

        return $rows->contains(function ($row) {
            $amounts = $this->handoff->transferDecimilliunits($row);

            return $amounts['issued'] !== $amounts['written_off'] + $amounts['returned'];
        });
    }

    public function hasIssuedMaterial(Voucher $voucher): bool
    {
        return $this->transfers($voucher)->exists() || $voucher->lines()->withTrashed()->where('qty_issued', '>', 0)->exists();
    }

    public function listQueue(?int $tenantId, array $filters): array
    {
        $tenantId = $tenantId === 0 ? null : $tenantId;
        $query = Voucher::where('tenant_id', $tenantId);
        foreach (['warehouse_id', 'line_id', 'work_order_id', 'voucher_type'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        $active = [Voucher::REQUESTED, Voucher::PICKING, Voucher::ISSUED, Voucher::PARTIAL_RECEIVED, Voucher::DISCREPANCY];
        $pending = (clone $query)->whereIn('status', $active);
        $counts = [];
        foreach ([Voucher::REQUESTED, Voucher::PICKING, Voucher::ISSUED, Voucher::DISCREPANCY] as $status) {
            $counts[$status] = (clone $pending)->where('status', $status)->count();
        }
        $counts['urgent'] = (clone $pending)->where('priority', 'urgent')->count();
        $vouchers = $query->whereIn('status', (array) ($filters['status'] ?? $active))
            ->when(isset($filters['priority']), fn ($query) => $query->where('priority', $filters['priority']))
            ->with(['lines' => fn ($lines) => $lines->where('tenant_id', $tenantId)])
            ->orderByDesc('priority')->orderBy('requested_at')->orderBy('id')->get();

        return ['vouchers' => $vouchers, 'counts' => $counts];
    }

    public function lockVoucher(Voucher $voucher, User $actor): array
    {
        $order = Execution::order($voucher->work_order_id, $actor);
        $voucher = Execution::lockForNoKeyUpdate(Voucher::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id))->findOrFail($voucher->id);

        return [$order, $voucher];
    }

    private function create(WorkOrder $order, array $lines, ?User $actor, array $attributes): Voucher
    {
        $voucher = Voucher::create($attributes + [
            'tenant_id' => $order->tenant_id,
            'voucher_no' => 'ISS-'.now()->format('Ym').'-'.Str::ulid(),
            'work_order_id' => $order->id,
            'execution_release_id' => $order->execution_release_id,
            'line_id' => $order->line_id,
            'warehouse_id' => $order->line?->warehouse_id,
            'status' => Voucher::REQUESTED,
            'priority' => 'normal',
            'requested_by' => $actor?->id,
            'requested_at' => now(),
        ]);
        foreach (array_values($lines) as $index => $line) {
            $voucher->lines()->create($line + ['tenant_id' => $order->tenant_id, 'line_no' => $index + 1]);
        }

        return $voucher->load('lines');
    }

    private function lineData(?Material $material, array $row, float $quantity): array
    {
        $mode = $row['supply_mode'] ?? 'factory_bind';
        $tracking = Execution::lineTrackingType($row, $material?->tracking_type);

        $stepNo = $row['step'];
        $issueStepNo = isset($row['issue_step']) && (int) $row['issue_step'] !== (int) $stepNo
            ? (int) $row['issue_step']
            : null;

        return [
            'material_id' => $row['id'],
            'material_code' => $row['code'] ?? $material?->code,
            'material_name' => $row['name'] ?? $material?->name ?? $row['code'],
            'material_revision' => $row['revision'],
            'step_no' => $stepNo,
            'issue_step_no' => $issueStepNo,
            'uom' => $row['uom'] ?? $material?->unit_of_measure,
            'qty_requested' => $quantity,
            'supply_mode' => $mode,
            'tracking_type' => $tracking,
            'capture_mode' => $row['capture_mode'] ?? $tracking,
            'is_consumable' => $mode === 'factory_consumable',
            'requires_line_sign' => ($row['requires_line_sign'] ?? true) !== false
                || ($material?->is_manufactured && $mode === 'factory_bind' && ($row['capture_mode'] ?? $tracking) === 'serial'),
        ];
    }

    private function quantity(mixed $value, bool $allowZero = false): float
    {
        $quantity = is_numeric($value) ? (float) $value : NAN;
        Execution::require(is_finite($quantity) && $quantity >= ($allowZero ? 0 : 0.0001)
            && $quantity <= 99999999999.9999 && round($quantity, 4) === $quantity, 'Enter a valid quantity with up to four decimal places.');

        return $quantity;
    }

    private function transfers(Voucher $voucher): Builder
    {
        return DB::table('execution_transfers as t')->join('execution_material_voucher_lines as l', 'l.id', '=', 't.voucher_line_id')
            ->leftJoin('execution_substitute_approvals as a', 'a.id', '=', 't.substitute_approval_id')
            ->where('t.work_order_id', $voucher->work_order_id)->where('l.tenant_id', $voucher->tenant_id)->where('l.voucher_id', $voucher->id);
    }

    /** Present write-offs in the primary BOM units used by the voucher line. */
    public function writtenOffQuantities(Voucher $voucher): Collection
    {
        return $this->transfers($voucher)->where('t.written_off_qty', '>', 0)
            ->get(['t.voucher_line_id', 't.written_off_qty', 't.substitute_approval_id', 'a.primary_quantity', 'a.actual_quantity'])
            ->groupBy('voucher_line_id')->map(function ($rows) {
                $total = $rows->reduce(fn (BigRational $sum, $row) => $sum->plus($this->substitutes->projectDecimilliunits(
                    $row->substitute_approval_id ? $row : null, MaterialHandoffService::decimilliunits($row->written_off_qty)
                ))->simplified(), BigRational::zero());

                return (string) $total->dividedBy(10000)->toScale(4, RoundingMode::HalfUp);
            });
    }

    /** Net quantities in primary BOM units for the production request picker. */
    public function issuedForOrders(User $actor, Collection $orders): Collection
    {
        return DB::table('execution_transfers as t')
            ->join('execution_material_voucher_lines as l', 'l.id', '=', 't.voucher_line_id')
            ->join('execution_material_vouchers as v', 'v.id', '=', 'l.voucher_id')
            ->leftJoin('execution_substitute_approvals as a', 'a.id', '=', 't.substitute_approval_id')
            ->where('v.tenant_id', $actor->tenant_id)->where('l.tenant_id', $actor->tenant_id)
            ->whereNull('v.deleted_at')->whereNull('l.deleted_at')->whereColumn('t.work_order_id', 'v.work_order_id')
            ->whereIn('t.work_order_id', $orders->pluck('id'))->whereIn('t.release_id', $orders->pluck('execution_release_id'))
            ->get(['t.*', 'l.material_id', 'l.material_revision', 'l.step_no', 'a.primary_quantity', 'a.actual_quantity'])
            ->groupBy('work_order_id')->map(function ($rows) {
                return $rows
                    ->groupBy(fn ($row) => Execution::json([$row->material_id, $row->material_revision, $row->step_no]))
                    ->map(function ($group) {
                        $row = $group->first();

                        return [
                            'material_id' => $row->material_id, 'material_revision' => $row->material_revision, 'step_no' => $row->step_no,
                            'issued_qty' => (string) $this->lineTotals($group)['netIssued']->dividedBy(10000)->toScale(4, RoundingMode::HalfUp),
                        ];
                    })->values();
            });
    }

    private function requestedDecimilliunits(VoucherLine $line): BigDecimal
    {
        return BigDecimal::of($line->qty_requested)->withPointMovedRight(4);
    }

    private function lineTotals(Collection $transfers): array
    {
        $issued = $netIssued = $received = $returned = $shortage = BigRational::zero();
        $hasSigned = $hasWriteOff = $hasReturn = false;
        $settled = true;
        foreach ($transfers as $transfer) {
            $amounts = $this->handoff->transferDecimilliunits($transfer);
            $signed = $amounts['initial_received'] !== null;
            $approval = $transfer->substitute_approval_id ? $transfer : null;
            $project = fn (int $decimilliunits) => $this->substitutes->projectDecimilliunits($approval, $decimilliunits);
            $issued = $issued->plus($project($amounts['issued']))->simplified();
            $netIssued = $netIssued->plus($project($amounts['issued'] - $amounts['written_off'] - $amounts['returned']))->simplified();
            $received = $received->plus($project($amounts['received']))->simplified();
            $returned = $returned->plus($project($amounts['returned']))->simplified();
            if ($signed) {
                $shortage = $shortage->plus($project($amounts['issued'] - $amounts['received']))->simplified();
            }
            $hasSigned = $hasSigned || $signed;
            $settled = $settled && $signed && $amounts['pending'] === 0;
            $hasWriteOff = $hasWriteOff || $amounts['written_off'] > 0;
            $hasReturn = $hasReturn || $amounts['returned'] > 0;
        }

        return compact('issued', 'netIssued', 'received', 'returned', 'shortage', 'hasSigned', 'settled', 'hasWriteOff', 'hasReturn');
    }

    public function refreshStatus(Voucher $voucher): array
    {
        $lines = $voucher->lines()->withTrashed()->where('tenant_id', $voucher->tenant_id)->get();
        $transfers = $this->transfers($voucher)->get(['t.*', 'a.primary_quantity', 'a.actual_quantity'])->groupBy('voucher_line_id');
        $emergency = $voucher->voucher_type === Voucher::EMERGENCY_REISSUE;
        $allIssued = $lines->isNotEmpty();
        $hasDemand = $hasSigned = $hasShortage = $hasWriteOff = $hasReturn = false;
        $settled = $fullyReceived = true;
        foreach ($lines as $line) {
            $totals = $this->lineTotals($transfers->get($line->id, collect()));
            $requested = $this->requestedDecimilliunits($line);
            $hasDemand = $hasDemand || $requested->isPositive();
            $shortage = $totals['shortage'];
            if (! $emergency && $totals['hasWriteOff']) {
                $shortage = BigRational::max(0, BigRational::min($shortage,
                    BigRational::of($requested)->minus($totals['received'])->plus($totals['returned'])));
            }
            if ($emergency) {
                $remaining = BigRational::of($requested)->minus($totals['received'])->plus($totals['returned']);
                $fullyReceived = $fullyReceived && $remaining->isZero();
                $shortage = BigRational::max(0, BigRational::min($remaining, $shortage->plus($totals['returned'])));
            }
            $display = fn (BigRational $amount) => (string) $amount->dividedBy(10000)->toScale(4, RoundingMode::HalfUp);
            $line->fill([
                'qty_issued' => $display($totals['issued']),
                'qty_received' => $display($totals['received']),
                'qty_returned' => $display($totals['returned']),
                'qty_discrepancy' => $display($shortage),
            ]);
            if ($shortage->isPositive() && ! $line->discrepancy_reason) {
                $line->discrepancy_reason = 'Received quantity is below the issued quantity.';
            }
            $line->save();
            $hasShortage = $hasShortage || $shortage->isPositive();
            $allIssued = $allIssued && $totals[$emergency ? 'netIssued' : 'issued']->isGreaterThanOrEqualTo($requested);
            $settled = $settled && $totals['settled'];
            $hasSigned = $hasSigned || $totals['hasSigned'];
            $hasWriteOff = $hasWriteOff || $totals['hasWriteOff'];
            $hasReturn = $hasReturn || $totals['hasReturn'];
        }

        $balance = compact('allIssued', 'settled', 'hasWriteOff', 'hasReturn');
        if (in_array($voucher->status, [Voucher::CLOSED, Voucher::CANCELLED], true)) {
            return $balance;
        }
        $voucher->status = match (true) {
            $hasShortage => Voucher::DISCREPANCY,
            $allIssued && $settled && $fullyReceived => Voucher::RECEIVED,
            $hasSigned => Voucher::PARTIAL_RECEIVED,
            // Cancelling the remaining demand does not complete a partial dispatch in transit.
            ! $hasDemand && $voucher->status === Voucher::PICKING => Voucher::PICKING,
            $allIssued => Voucher::ISSUED,
            $transfers->isNotEmpty() => Voucher::PICKING,
            default => Voucher::REQUESTED,
        };
        $voucher->save();
        if ($emergency) {
            // Reinstalled and closed cases can receive stock for the lineside pool without changing state.
            $case = $voucher->badPartCase()->where('tenant_id', $voucher->tenant_id)->where('emergency_voucher_id', $voucher->id)
                ->whereIn('status', [BadPartCase::REISSUE_REQUESTED, BadPartCase::REISSUED])->lockForUpdate()->first();
            if ($case && $case->status === BadPartCase::REISSUE_REQUESTED && $voucher->status === Voucher::RECEIVED) {
                $close = $case->serial_unit_id === null && $case->quarantine_disposition !== null;
                $case->update([
                    'status' => $close ? BadPartCase::CLOSED : BadPartCase::REISSUED,
                    'replacement_binding_after_id' => $case->serial_unit_id === null ? 0 : (SerialUnitComponent::where('tenant_id', $case->tenant_id)
                        ->where('serial_unit_id', $case->serial_unit_id)->max('id') ?? 0),
                    ...($close ? ['closed_at' => now(), 'closed_by' => $case->quarantine_disposed_by] : []),
                ]);
            } elseif ($case && $case->status === BadPartCase::REISSUED && $voucher->status !== Voucher::RECEIVED) {
                $case->update(['status' => BadPartCase::REISSUE_REQUESTED]);
            }
        }

        return $balance;
    }
}
