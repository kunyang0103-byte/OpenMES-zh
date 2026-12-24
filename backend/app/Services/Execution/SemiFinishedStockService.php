<?php

namespace App\Services\Execution;

use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Warehouse\StockDocumentService;
use App\Support\InspectionPermissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SemiFinishedStockService
{
    public const SOURCE = 'semi_finished_receipt';

    public const RECEIPTS = 'execution_semi_finished_receipts';

    public static function authorized(?User $actor): bool
    {
        return $actor && (Execution::can($actor, Execution::OPERATE) || Execution::can($actor, InspectionPermissions::RECEIVE));
    }

    public static function stored(int $cardId): bool
    {
        return DB::table(self::RECEIPTS)->where('card_id', $cardId)->exists();
    }

    /** Replays are only valid until the original receipt is reversed, even if the SN is received again. */
    public static function assertCurrentReceipt(User $actor, int $unitId, array $receipt): void
    {
        abort_unless(self::authorized($actor), 403);
        abort_unless(DB::table(self::RECEIPTS.' as r')->join('execution_cards as c', 'c.id', '=', 'r.card_id')
            ->where('r.tenant_key', $actor->tenant_id ?? 0)->where('r.serial_unit_id', $unitId)
            ->whereColumn('c.serial_unit_id', 'r.serial_unit_id')->whereColumn('c.work_order_id', 'r.work_order_id')
            ->where('r.stock_document_id', $receipt['document']['id'])->where('r.location_id', $receipt['location']['id'])->exists(), 404);
    }

    public function locations(User $actor, bool $lock = false): Builder
    {
        return ReceivingLocation::where('receiving_locations.tenant_id', $actor->tenant_id)
            ->where('receiving_locations.is_active', true)->where('receiving_locations.is_quarantine', false)
            ->whereHas('warehouse', fn ($q) => $q->where('tenant_id', $actor->tenant_id)->active()->forSemiFinished()
                ->when($lock, fn ($q) => $q->sharedLock()))
            ->when($lock, fn ($q) => Execution::lockForNoKeyUpdate($q));
    }

    public function locationOptions(User $actor): Collection
    {
        return $this->locations($actor)
            ->join('warehouses as w', 'w.id', '=', 'receiving_locations.warehouse_id')
            ->orderByDesc('w.is_default')->orderBy('receiving_locations.code')->orderBy('receiving_locations.id')
            ->withCasts(['warehouse_is_default' => 'boolean'])
            ->get(['receiving_locations.id', 'receiving_locations.code', 'receiving_locations.name',
                'w.id as warehouse_id', 'w.code as warehouse_code', 'w.name as warehouse_name', 'w.is_default as warehouse_is_default']);
    }

    public function resolveMaterial(WorkOrder $order, bool $lock = false): ?Material
    {
        $template = $order->productRevision?->process_template_id ?? $order->process_snapshot['template_id'] ?? null;
        $query = Material::where('tenant_id', $order->tenant_id)->active()->manufactured()
            ->whereHas('producingTemplate', fn ($q) => $q->where('tenant_id', $order->tenant_id))
            ->when($lock, fn ($q) => Execution::lockForNoKeyUpdate($q))->orderBy('id');
        $matches = $template ? (clone $query)->where('producing_process_template_id', $template)->limit(2)->get() : collect();
        if ($matches->isEmpty() && $order->product_type_id) {
            $matches = $query->whereHas('producingTemplate', fn ($q) => $q->where('product_type_id', $order->product_type_id))
                ->limit(2)->get();
        }
        Execution::require($matches->count() <= 1, '该产品关联了多个启用的自制半成品物料，请先核对生产工艺模板。');

        return $matches->first();
    }

    /** A card keeps its release even when engineering changes the rest of the order. */
    private function productionOrder(WorkOrder $order, object $card): WorkOrder
    {
        if ($card->release_id === $order->execution_release_id) {
            return $order;
        }
        $release = DB::table('execution_releases')->where('work_order_id', $order->id)->where('id', $card->release_id)->firstOrFail();
        $source = clone $order;
        $source->product_revision_id = $release->product_revision_id;
        $source->unsetRelation('productRevision');

        return $source;
    }

    private function readyMaterial(SerialUnit $unit, object $card, array $plan, WorkOrder $order, bool $lock): Material
    {
        Execution::require($order->id === $card->work_order_id && $order->tenant_id === $unit->tenant_id
            && $order->id === $unit->work_order_id && $card->serial_unit_id === $unit->id, '工单与逐台记录不一致。');
        Execution::require(($plan['end_mode'] ?? null) === 'semi_finished', '当前路线不办理半成品入库。');
        Execution::require(! PreassemblyInventory::isBranchOrder($order->id), '支线预装件须通过预装交接办理入库。');
        Execution::require(filled($unit->serial_no), '请先绑定半成品正式 SN。');
        Execution::require($card->completed_at !== null && Execution::pendingSteps($card, $plan) === [], '请先完成半成品全部工序。');
        Execution::require(empty($plan['fqc']) || $card->fqc_at !== null, '请先完成半成品 FQC 放行。');
        Execution::require(! DB::table('execution_stock_units')->where('card_id', $card->id)->exists(), '该台已有成品入库记录。');
        Execution::require(! $unit->installedIn()->installed()->exists(), '该半成品已经安装，不能重复入库。');
        Execution::eligible($unit, $card);
        Execution::require(empty($unit->extra_data['hold']), '该半成品已冻结。');
        UnitShortageService::assertNoOpenShortages($unit);
        BadPartWorkflowService::assertNoOpenCases($unit);
        if (RouteRequirements::packStep($plan)) {
            app(FinishedGoodsService::class)->requireSealedPackage($unit);
        }
        $material = $this->resolveMaterial($order, $lock);
        Execution::require($material?->tracking_type === 'serial', '请在物料主数据中关联已启用、按序列号追踪的自制半成品和生产工艺模板。');

        return $material;
    }

    public function canStore(SerialUnit $unit, object $card, array $plan, ?WorkOrder $order = null): array
    {
        $result = ['eligible' => false, 'stored' => false, 'material' => null, 'receipt' => null, 'reason' => null];
        if (($plan['end_mode'] ?? null) !== 'semi_finished') {
            return $result;
        }
        if ($receipt = $this->receipt($unit, $card)) {
            return array_replace($result, ['stored' => true, 'receipt' => $receipt, 'material' => $receipt['material']]);
        }
        try {
            $order ??= $unit->workOrder;
            $material = $this->readyMaterial($unit, $card, $plan, $this->productionOrder($order, $card), false);
            $result['material'] = $material->only('id', 'code', 'name');
            $result['eligible'] = true;
        } catch (ValidationException $exception) {
            $result['reason'] = collect($exception->errors())->flatten()->first();
        }

        return $result;
    }

    public function store(SerialUnit $unit, string $binCode, User $actor, ?int $station = null): array
    {
        abort_unless(self::authorized($actor), 403);
        abort_unless($unit->work_order_id && $unit->tenant_id === $actor->tenant_id, 404);

        return DB::transaction(function () use ($unit, $binCode, $actor, $station) {
            $order = Execution::order($unit->work_order_id, $actor, lock: true, shiftSupport: true);
            $unit = Execution::lockForNoKeyUpdate(SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id))
                ->findOrFail($unit->id);
            $unit->setRelation('workOrder', $order);
            $card = Execution::card($unit, lock: true);
            $locationPreview = $this->locations($actor, lock: false)->where('code', trim($binCode))->first();
            Execution::require($locationPreview !== null, '请扫描已启用的半成品仓非隔离库位。');
            if ($receipt = $this->receipt($unit, $card)) {
                Execution::require($receipt['location']['id'] === $locationPreview->id, '该半成品已在其他库位入库。');

                return $receipt;
            }

            // Follow global warehouse lock order: work_orders -> materials -> material_lots -> receiving_locations.
            $plan = Execution::plan($card->release_id);
            $source = $this->productionOrder($order, $card);
            $material = $this->readyMaterial($unit, $card, $plan, $source, true);
            app(UnitProductionService::class)->verifyFinalAssembly($unit, $plan);
            $revision = $source->productRevision?->revision_code ?? $source->process_snapshot['revision']['revision_code'] ?? null;
            $lot = $this->lot($source, $material, $locationPreview, $revision, $actor);
            $location = $this->locations($actor, lock: true)->whereKey($locationPreview->id)->first();
            Execution::require($location !== null && $location->warehouse_id === $locationPreview->warehouse_id, '请扫描已启用的半成品仓非隔离库位。');
            $stock = app(StockDocumentService::class);
            $document = $stock->createDraft([
                'tenant_id' => $order->tenant_id, 'type' => StockDocument::TYPE_MATERIAL_RECEIPT,
                'warehouse_id' => $location->warehouse_id, 'work_order_id' => $order->id,
                'lines' => [['material_id' => $material->id, 'material_lot_id' => $lot->id, 'lot_number' => $lot->lot_number,
                    'quantity' => 1, 'unit_of_measure' => $material->unit_of_measure]],
            ], $actor);

            // Posting checks this link before it moves any warehouse, lot or global balance.
            DB::table(self::RECEIPTS)->insert([
                'tenant_key' => $order->tenant_id ?? 0, 'card_id' => $card->id, 'serial_unit_id' => $unit->id,
                'work_order_id' => $order->id, 'material_id' => $material->id, 'material_lot_id' => $lot->id,
                'stock_document_id' => $document->id, 'location_id' => $location->id, 'received_by' => $actor->id,
                'received_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $stock->post($document, $actor);
            $lot->refresh();
            $lot->update(['quantity_received' => round((float) $lot->quantity_received + 1, 4),
                'status' => $lot->quantity_available > 0 ? MaterialLot::STATUS_RELEASED : $lot->status]);
            $unit->update(['material_id' => $material->id, 'status' => SerialUnit::STATUS_COMPLETED,
                'extra_data' => [...($unit->extra_data ?? []), 'received_lot_id' => $lot->id,
                    'revision' => $revision, 'semi_finished_location_id' => $location->id]]);
            Execution::event($unit, $actor, 'semi_finished_stock_received', ['document' => $document->document_no,
                'lot' => $lot->lot_number, 'location' => $location->code, 'material' => $material->code], $station);

            return $this->receipt($unit, $card);
        }, 3);
    }

    private function lot(WorkOrder $order, Material $material, ReceivingLocation $location, ?string $revision, User $actor): MaterialLot
    {
        $lot = Execution::lockForNoKeyUpdate(MaterialLot::where('tenant_id', $order->tenant_id)->where('material_id', $material->id)
            ->where('extra_data->source', self::SOURCE)->where('extra_data->source_work_order_id', $order->id)
            ->where('extra_data->receiving_location_id', $location->id)->where('extra_data->product_revision_id', $order->product_revision_id))
            ->first();
        if ($lot) {
            Execution::require($lot->warehouse_id === $location->warehouse_id && ($lot->extra_data['revision'] ?? null) === $revision,
                '原批次的仓库或版本与当前半成品不一致。');
            try {
                $lot->assertUsableForProduction(allowConsumed: true);
            } catch (\DomainException $exception) {
                Execution::require(false, $exception->getMessage());
            }

            return $lot;
        }

        $base = 'SF-'.$order->order_no;
        $bin = mb_substr($location->code, 0, 48);
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $suffix = $attempt === 0 ? '' : '-'.$bin.($attempt > 1 ? '-'.$attempt : '');
            $number = mb_substr($base, 0, 100 - mb_strlen($suffix)).$suffix;
            if (MaterialLot::withTrashed()->where('tenant_id', $order->tenant_id)->where('lot_number', $number)->exists()) {
                continue;
            }
            try {
                // A savepoint keeps PostgreSQL usable if a concurrent receipt claims the number.
                return DB::transaction(fn () => MaterialLot::create([
                    'tenant_id' => $order->tenant_id, 'lot_number' => $number, 'material_id' => $material->id,
                    'warehouse_id' => $location->warehouse_id, 'unit_of_measure' => $material->unit_of_measure,
                    'quantity_received' => 0, 'quantity_available' => 0, 'status' => MaterialLot::STATUS_RELEASED,
                    'received_at' => now(), 'created_by_id' => $actor->id,
                    'extra_data' => ['source' => self::SOURCE, 'source_work_order_id' => $order->id,
                        'receiving_location_id' => $location->id, 'revision' => $revision, 'product_revision_id' => $order->product_revision_id],
                ]));
            } catch (UniqueConstraintViolationException) {
                continue;
            }
        }

        throw ValidationException::withMessages(['execution' => '未能分配半成品批次号，请核对工单号和库位。']);
    }

    /** Return false only for a receipt from another workflow (for example a line-side return). */
    public function validatesReceipt(StockDocument $document): bool
    {
        $receipts = DB::table(self::RECEIPTS)->where('stock_document_id', $document->id)->get();
        if ($receipts->isEmpty()) {
            return false;
        }
        $this->assertLines($document, $receipts);

        return true;
    }

    private function assertLines(StockDocument $document, Collection $receipts): void
    {
        $key = fn ($row) => $row->material_id.':'.$row->material_lot_id;
        $counts = $receipts->countBy($key);
        $groups = $document->lines->groupBy($key);
        Execution::require($document->type === StockDocument::TYPE_MATERIAL_RECEIPT
            && $receipts->every(fn ($row) => $row->tenant_key === ($document->tenant_id ?? 0) && $row->work_order_id === $document->work_order_id)
            && (float) $receipts->count() === (float) $document->lines->sum('quantity')
            && $groups->count() === $counts->count()
            && $groups->every(fn ($lines, $group) => $counts->has($group) && (float) $counts[$group] === (float) $lines->sum('quantity'))
            && $document->lines->every(fn ($line) => ! $line->booked_at_source && $line->quantity > 0),
            '半成品入库单的工单、物料、批次和数量须与逐台入库记录一致。');
    }

    /** StockDocumentService owns the transaction and reverses available stock after this check. */
    public function reverse(StockDocument $document, ?User $actor): void
    {
        $receipts = DB::table(self::RECEIPTS)->where('stock_document_id', $document->id)->orderBy('serial_unit_id')->lockForUpdate()->get();
        if ($receipts->isEmpty()) {
            return;
        }
        $this->assertLines($document, $receipts);
        $units = Execution::lockForNoKeyUpdate(SerialUnit::where('tenant_id', $document->tenant_id)->where('work_order_id', $document->work_order_id)
            ->whereIn('id', $receipts->pluck('serial_unit_id'))->orderBy('id'))->get()->keyBy('id');
        Execution::require($units->count() === $receipts->count()
            && ! SerialUnitComponent::whereIn('component_serial_unit_id', $units->keys())->exists(), '已安装到上级设备的半成品不能冲销入库。');

        // Match normal posting order, including the material lock before the lot lock.
        $materials = Execution::lockForNoKeyUpdate(Material::where('tenant_id', $document->tenant_id)->whereIn('id', $receipts->pluck('material_id'))
            ->orderBy('id'))->get()->keyBy('id');
        $lots = Execution::lockForNoKeyUpdate(MaterialLot::where('tenant_id', $document->tenant_id)->where('warehouse_id', $document->warehouse_id)
            ->whereIn('id', $receipts->pluck('material_lot_id'))->orderBy('id'))->get()->keyBy('id');
        // A blocked serial contributes nothing to the pool. It may still need a receipt reversal for rework.
        $registry = app(LotSerialRegistry::class);
        $pools = $registry->poolsForLots($document->tenant_id, $lots, excludeUnitIds: $units->modelKeys());
        foreach ($receipts->groupBy('material_lot_id') as $id => $rows) {
            $lot = $lots->get($id);
            $quantity = $rows->count();
            Execution::require($lot && $materials->has($lot->material_id)
                && (float) $lot->quantity_received >= $quantity && (float) $lot->quantity_available >= $quantity
                && ($pools[$id]['serial_deficit'] ?? null) === 0, '半成品批次已发料或可用数量不足，不能冲销入库。');
            $lot->update(['quantity_received' => round((float) $lot->quantity_received - $quantity, 4)]);
        }
        foreach ($receipts as $receipt) {
            $unit = $units[$receipt->serial_unit_id];
            $extra = $unit->extra_data;
            Execution::require(! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true) && $receipt->material_id === $unit->material_id
                && $receipt->material_lot_id === ($extra['received_lot_id'] ?? null)
                && $lots[$receipt->material_lot_id]->material_id === $unit->material_id
                && ! $registry->isQuarantined($unit), '半成品状态或批次已改变，不能冲销入库。');
            unset($extra['received_lot_id'], $extra['semi_finished_location_id']);
            $status = $unit->status === SerialUnit::STATUS_BLOCKED ? SerialUnit::STATUS_BLOCKED : SerialUnit::STATUS_IN_PRODUCTION;
            $unit->update(['material_id' => null, 'status' => $status, 'extra_data' => $extra]);
            if ($actor) {
                Execution::event($unit, $actor, 'semi_finished_receipt_reversed', ['document' => $document->document_no,
                    'lot' => $lots[$receipt->material_lot_id]->lot_number, 'material' => $materials[$receipt->material_id]->code]);
            }
        }
        DB::table(self::RECEIPTS)->where('stock_document_id', $document->id)->delete();
    }

    private function receipt(SerialUnit $unit, object $card): ?array
    {
        $row = DB::table(self::RECEIPTS.' as r')
            ->join('stock_documents as d', 'd.id', '=', 'r.stock_document_id')
            ->join('material_lots as l', 'l.id', '=', 'r.material_lot_id')
            ->join('materials as m', 'm.id', '=', 'r.material_id')
            ->join('receiving_locations as b', 'b.id', '=', 'r.location_id')
            ->join('warehouses as w', 'w.id', '=', 'd.warehouse_id')->where('w.tenant_id', $unit->tenant_id)
            ->where('d.tenant_id', $unit->tenant_id)->where('l.tenant_id', $unit->tenant_id)
            ->where('m.tenant_id', $unit->tenant_id)->where('b.tenant_id', $unit->tenant_id)
            ->where('r.card_id', $card->id)->where('r.serial_unit_id', $unit->id)->where('r.tenant_key', $unit->tenant_id ?? 0)
            ->first(['r.*', 'd.document_no', 'd.status', 'l.lot_number', 'm.code as material_code', 'm.name as material_name',
                'w.id as warehouse_id', 'w.code as warehouse_code', 'w.name as warehouse_name',
                'b.code as bin_code', 'b.name as bin_name']);
        if (! $row) {
            return null;
        }

        return [
            'id' => $row->id, 'received_at' => Carbon::parse($row->received_at)->toISOString(),
            'document' => ['id' => $row->stock_document_id, 'document_no' => $row->document_no, 'status' => $row->status],
            'lot' => ['id' => $row->material_lot_id, 'lot_number' => $row->lot_number],
            'material' => ['id' => $row->material_id, 'code' => $row->material_code, 'name' => $row->material_name],
            'warehouse' => ['id' => $row->warehouse_id, 'code' => $row->warehouse_code, 'name' => $row->warehouse_name],
            'location' => ['id' => $row->location_id, 'code' => $row->bin_code, 'name' => $row->bin_name],
            'unit' => $unit->only('id', 'serial_no', 'status', 'work_order_id'),
        ];
    }
}
