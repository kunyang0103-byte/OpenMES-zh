<?php

namespace App\Services\Execution;

use App\Enums\PalletStatus;
use App\Models\Pallet;
use App\Models\PurchaseReceipt;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\StockDocument;
use App\Models\UnitCarton;
use App\Models\User;
use App\Services\Packaging\UnitPackingService;
use App\Services\Warehouse\StockDocumentService;
use App\Support\InspectionPermissions;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FinishedGoodsService
{
    public function lockPackage(SerialUnit $unit, User $actor): Collection
    {
        Execution::order($unit->work_order_id, $actor, lock: true, shiftSupport: true);
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $unit->work_order_id)->findOrFail($unit->id);
        $pallet = $unit->pallet_id ?? $unit->carton?->pallet_id;
        if ($unit->carton_id || $pallet) {
            UnitCarton::where('tenant_id', $actor->tenant_id)
                ->where(function ($cartons) use ($unit, $pallet) {
                    if ($unit->carton_id) {
                        $cartons->orWhere('id', $unit->carton_id);
                    }
                    if ($pallet) {
                        $cartons->orWhere('pallet_id', $pallet);
                    }
                })->orderBy('id')->lockForUpdate()->get(['id']);
        }
        if ($pallet) {
            Pallet::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($pallet);
        }

        return Execution::lockForNoKeyUpdate(SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $unit->work_order_id)
            ->where(function ($members) use ($unit, $pallet) {
                $members->whereKey($unit->id);
                if ($unit->carton_id !== null) {
                    $members->orWhere('carton_id', $unit->carton_id);
                }
                if ($pallet !== null) {
                    $members->orWhere('pallet_id', $pallet)->orWhereHas('carton', fn ($cartons) => $cartons->where('pallet_id', $pallet));
                }
            })->orderBy('id'))->get();
    }

    public function storePackage(SerialUnit $unit, string $binCode, User $actor, array $checks = [], array $records = [], array $feeders = [], ?int $station = null): StockDocument
    {
        return DB::transaction(function () use ($unit, $binCode, $actor, $checks, $records, $feeders, $station) {
            $members = $this->lockPackage($unit, $actor);
            $location = $this->finishedLocation($binCode, $actor);
            $stored = DB::table('execution_stock_units as s')->join('execution_cards as c', 'c.id', '=', 's.card_id')
                ->whereIn('c.serial_unit_id', $members->modelKeys())->pluck('s.location_id', 'c.serial_unit_id');
            Execution::require($stored->every(fn ($id) => $id === $location->id), '同箱或同托整机已在其他库位上架，请使用相同的成品库位。');
            $blocked = [];
            $pending = [];
            foreach ($members as $member) {
                try {
                    $card = Execution::card($member);
                    if ($stored->has($member->id)) {
                        app(UnitShortageService::class)->assertNoOpenShortages($member);
                        continue;
                    }
                    Execution::require($card->work_order_id === $unit->work_order_id && $card->fqc_at && empty($member->extra_data['hold']),
                        '尚未放行或存在冻结。');
                    $packing = $this->assertPackable($member);
                    $this->requireSealedPackage($member);
                    $this->authorizeStorage($member, $card, $packing, $actor, $station);
                    $pending[] = $member;
                } catch (ValidationException $exception) {
                    $blocked[] = ($member->serial_no ?? $member->psn).'（'.collect($exception->errors())->flatten()->first().'）';
                }
            }
            Execution::require($blocked === [], '同箱或同托设备尚未就绪，无法入库。阻断 SN：'.implode('、', $blocked));
            $document = null;
            foreach ($pending as $member) {
                $posted = $this->store($member, $binCode, $actor, $checks, $records, $feeders, $station);
                if ($member->id === $unit->id) {
                    $document = $posted;
                }
            }

            return $document ?? $this->store($members->find($unit->id), $binCode, $actor, $checks, $records, $feeders, $station);
        }, 3);
    }

    public function store(SerialUnit $unit, string $binCode, User $actor, array $checks = [], array $records = [], array $feeders = [], ?int $station = null): StockDocument
    {
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        Execution::require(($plan['end_mode'] ?? null) !== 'semi_finished', '半成品须扫描半成品仓库位码入库。');
        $packing = RouteRequirements::packStep($plan);
        $station = $this->authorizeStorage($unit, $card, $packing, $actor, $station);
        app(UnitShortageService::class)->assertNoOpenShortages($unit);
        Execution::require(! PreassemblyInventory::isBranchOrder($card->work_order_id), '支线预装件须通过预装交接办理入库。');
        Execution::eligible($unit, $card);
        BadPartWorkflowService::assertNoOpenCases($unit);
        Execution::require($unit->serial_no && $card->fqc_at && ($packing || $card->completed_at), '请先完成逐台 FQC 签放行。');
        $location = $this->finishedLocation($binCode, $actor);
        $exists = DB::table('execution_stock_units')->where('card_id', $card->id)->first();
        if ($exists) {
            Execution::require($exists->location_id === $location->id, '该台已在其他库位上架。');

            return StockDocument::findOrFail($exists->stock_document_id);
        }
        if ($packing) {
            $this->requireSealedPackage($unit);
            $station ??= $packing['station'] ?? $packing['stations'][0] ?? null;
            Execution::require($station !== null, '请先选择包装工位。');
            app(UnitProductionService::class)->finish($unit, $packing['number'], $station, $checks, $actor, $feeders, $records, true, shiftSupport: true);
        }
        $stock = app(StockDocumentService::class);
        $doc = $stock->createDraft(['type' => StockDocument::TYPE_PRODUCT_RECEIPT, 'warehouse_id' => $location->warehouse_id,
            'work_order_id' => $unit->work_order_id, 'lines' => [['product_type_id' => $unit->workOrder->product_type_id, 'quantity' => 1, 'unit_of_measure' => 'pcs']]], $actor);
        DB::table('execution_stock_units')->insert(['card_id' => $card->id, 'stock_document_id' => $doc->id, 'location_id' => $location->id]);
        $stock->post($doc, $actor);
        Execution::event($unit, $actor, 'finished_stock_received', ['document' => $doc->document_no, 'location' => $location->code]);

        return $doc;
    }

    private function finishedLocation(string $binCode, User $actor): ReceivingLocation
    {
        $location = ReceivingLocation::where('tenant_id', $actor->tenant_id)->where('code', $binCode)->where('is_active', true)->first();
        Execution::require($location?->warehouse?->is_active && ! $location->is_quarantine
            && $location->warehouse->tenant_id === $actor->tenant_id && $location->warehouse->acceptsProducts(), '请扫描已启用的成品库位。');

        return $location;
    }

    public function authorizeStorage(SerialUnit $unit, object $card, ?array $packing, User $actor, ?int $station): ?int
    {
        if ($packing && Execution::can($actor, Execution::OPERATE)) {
            return app(StationAssignments::class)->at($unit, $card, $packing, $actor, $station, shiftSupport: true);
        }
        Execution::authorize($actor, InspectionPermissions::RECEIVE);

        return $station;
    }

    public function validateDocument(StockDocument $document): void
    {
        $order = $document->workOrder;
        if ($document->isMaterialDocument()) {
            if ($order?->execution_release_id) {
                if ($document->type === StockDocument::TYPE_MATERIAL_RECEIPT && app(SemiFinishedStockService::class)->validatesReceipt($document)) {
                    return;
                }
                $source = $document->type === StockDocument::TYPE_MATERIAL_ISSUE ? 'execution_transfers' : 'execution_returns';
                Execution::require(DB::table($source)->where('stock_document_id', $document->id)->exists(), '受控工单的领退料须有扫码交接或退料记录。');
            }

            return;
        }
        if ($document->type === StockDocument::TYPE_PRODUCT_ISSUE) {
            $controlled = $order?->execution_release_id || $document->lines->contains(fn ($row) => ReleaseService::managedProduct($row->product_type_id));
            if ($controlled) {
                $count = DB::table('execution_dispatch_units')->where('issue_document_id', $document->id)->count();
                Execution::require($count > 0 && (float) $count === (float) $document->lines->sum('quantity'), '受控成品出库必须逐台关联销售装车确认。');
            }

            return;
        }
        $managed = $document->lines->contains(fn ($row) => ReleaseService::managedProduct($row->product_type_id));
        if (! $order?->execution_release_id && ! $managed) {
            return;
        }
        Execution::require($order && $order->execution_release_id, '受控成品入库必须绑定生产工单和逐台签放行记录。');
        Execution::require(! PreassemblyInventory::isBranchOrder($order->id), '支线预装件须通过预装交接办理入库。');
        Execution::lockForNoKeyUpdate($order->newQuery()->whereKey($order->id))->firstOrFail();
        $units = DB::table('execution_stock_units as u')->join('execution_cards as c', 'c.id', '=', 'u.card_id')
            ->where('u.stock_document_id', $document->id)->select('c.*', 'u.location_id')->get();
        Execution::require($units->isNotEmpty() && $document->lines->every(fn ($l) => $l->product_type_id === $order->product_type_id)
            && (float) $document->lines->sum('quantity') === (float) $units->count(), '成品单数量必须逐台对应已签放行的 SN。');
        foreach ($units as $card) {
            $unit = Execution::lockForNoKeyUpdate(SerialUnit::query())->findOrFail($card->serial_unit_id);
            Execution::eligible($unit, $card);
            BadPartWorkflowService::assertNoOpenCases($unit);
            $plan = Execution::plan($card->release_id);
            Execution::require(($plan['end_mode'] ?? null) !== 'semi_finished', '半成品不能办理成品入库。');
            app(UnitProductionService::class)->verifyFinalAssembly($unit, $plan);
            if (RouteRequirements::packStep($plan)) {
                $this->requireSealedPackage($unit);
            }
            Execution::require($card->work_order_id === $order->id && $card->fqc_at && $card->completed_at && $unit->serial_no
                && ReceivingLocation::whereKey($card->location_id)->where('warehouse_id', $document->warehouse_id)->exists(), 'FQC 放行或收货库位不符。');
        }
    }

    public function assertPackable(SerialUnit $unit): ?array
    {
        app(UnitShortageService::class)->assertNoOpenShortages($unit);
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $packing = RouteRequirements::packStep($plan);
        if (! $packing) {
            $this->assertStored($unit);

            return null;
        }
        Execution::eligible($unit, $card);
        BadPartWorkflowService::assertNoOpenCases($unit);
        $pending = Execution::pendingSteps($card, $plan);
        $complete = $pending === [] && $card->completed_at;
        $ready = array_column($pending, 'number') === [$packing['number']] && Execution::readyStep($card, $plan, $packing['number']) !== null;
        Execution::require($card->fqc_at && $unit->serial_no && ($complete || $ready), '包装前须完成外观检验、成品编号绑定和质量签放行。');
        if ($ready) {
            app(StationActionSequence::class)->assertReady($unit, $card, $packing, 'pack_to_stock');
        }
        app(UnitProductionService::class)->verifyFinalAssembly($unit, $plan);

        return $packing;
    }

    /** Keep legacy loose receipts visible and recoverable without creating new loose receipts. */
    public function packageStatus(SerialUnit $unit): array
    {
        $unit->loadMissing('pallet', 'carton.pallet');
        $carton = $unit->carton;
        $pallet = $unit->pallet ?? $carton?->pallet;
        $state = match (true) {
            $unit->status === SerialUnit::STATUS_SHIPPED => 'shipped',
            ! $unit->packed_at || (! $pallet && ! $carton) => 'unassigned',
            $carton?->isOpen() || $pallet?->isOpen() => 'open',
            default => 'sealed',
        };

        return ['state' => $state, 'pallet' => $pallet?->pallet_no, 'carton' => $carton?->carton_no,
            'pallet_id' => $pallet?->id, 'carton_id' => $carton?->id, 'carton_open' => $carton?->isOpen() ?? false];
    }

    public function requireSealedPackage(SerialUnit $unit): array
    {
        $package = $this->packageStatus($unit);
        Execution::require($package['state'] !== 'unassigned', '请先扫描整机装箱或装托。');
        Execution::require($package['state'] === 'sealed', '请先封箱或封托，再确认成品入库或发运。');

        return $package;
    }

    public function requireDispatchPackage(SerialUnit $unit): array
    {
        $package = $this->requireSealedPackage($unit);
        $pallet = $unit->pallet ?? $unit->carton?->pallet;
        Execution::require(! $pallet || $pallet->quality_status === Pallet::QUALITY_PASS, '托盘尚未通过质量放行，禁止发运。');
        Execution::require($pallet?->status !== PalletStatus::Shipped && ! $unit->carton?->isShipped(), '容器已发运，禁止重复装车。');
        Execution::require($unit->carton?->status !== UnitCarton::STATUS_CANCELLED, '包装箱已作废，禁止装车发运。');

        return $package;
    }

    public function assertStored(SerialUnit $unit): void
    {
        Execution::require($unit->status !== SerialUnit::STATUS_SCRAPPED, '整机已报废，禁止发运。');
        UnitShortageService::assertNoOpenShortages($unit);
        $card = Execution::card($unit);
        Execution::require(! PreassemblyInventory::isBranchOrder($card->work_order_id), '支线预装件通过通用预装流程并入主线。');
        Execution::eligible($unit, $card);
        BadPartWorkflowService::assertNoOpenCases($unit);
        app(UnitProductionService::class)->verifyFinalAssembly($unit, Execution::plan($card->release_id));
        Execution::require($card->fqc_at && DB::table('execution_stock_units as u')->join('stock_documents as d', 'd.id', '=', 'u.stock_document_id')
            ->where('u.card_id', $card->id)->where('d.status', StockDocument::STATUS_POSTED)->exists(), '整机须已签放行并完成成品入库。');
    }

    public function deletePallet(Pallet $pallet): void
    {
        DB::transaction(function () use ($pallet) {
            $locked = Pallet::whereKey($pallet->id)->lockForUpdate()->firstOrFail();
            Execution::require($locked->status !== PalletStatus::Shipped && ! $locked->shipped_at, '已发运托盘不能删除。');
            Execution::require(! app(UnitPackingService::class)->isLoaded(null, $locked), '托盘已装车，请先卸车。');
            Execution::require(! $locked->cartons()->exists() && ! $locked->units()->exists(), '托盘仍有包装箱或整机，请先移出。');
            $locked->delete();
        });
    }

    public function reverse(StockDocument $document, ?User $actor = null): void
    {
        if ($document->type === StockDocument::TYPE_MATERIAL_RECEIPT) {
            Execution::require(! DB::table('opening_stock_counts')->where('stock_document_id', $document->id)->exists()
                && ! DB::table('execution_erp_inbound_links')->where('stock_document_id', $document->id)->exists()
                && ! DB::table('execution_component_recoveries')->where('stock_document_id', $document->id)->exists(),
                '期初、ERP 或回收件入库单须从原业务办理，不能单独冲销。');
            app(SemiFinishedStockService::class)->reverse($document, $actor);
        }
        $this->assertReversibleUnits($document);
        DB::table('execution_stock_units')->where('stock_document_id', $document->id)->delete();
        Execution::require(! PurchaseReceipt::where('stock_document_id', $document->id)->exists(), '采购收货上架单不能脱离原收货记录单独冲销。');
        Execution::require(! DB::table('execution_dispatch_units')->where('issue_document_id', $document->id)->exists()
            && ! DB::table('execution_transfers')->where('stock_document_id', $document->id)->exists()
            && ! DB::table('execution_returns')->where('stock_document_id', $document->id)->exists(), '关联逐台业务的出库或退料单须从原业务办理。');
    }

    private function assertReversibleUnits(StockDocument $document): void
    {
        $cardIds = DB::table('execution_stock_units')->where('stock_document_id', $document->id)->orderBy('card_id')->pluck('card_id');
        if ($cardIds->isEmpty()) {
            return;
        }
        $cards = DB::table('execution_cards')->whereIn('id', $cardIds)->orderBy('id')->get(['work_order_id', 'serial_unit_id']);
        abort_unless($cards->count() === $cardIds->count(), 404);
        $unitIds = $cards->pluck('serial_unit_id')->unique();
        $units = SerialUnit::where('tenant_id', $document->tenant_id)->whereIn('id', $unitIds)->orderBy('id');
        $snapshots = (clone $units)->get(['id', 'carton_id', 'pallet_id'])->keyBy('id');

        // Lock each level for the entire receipt before moving on to the next level.
        $cartonIds = $snapshots->pluck('carton_id')->filter()->unique();
        $cartons = UnitCarton::where('tenant_id', $document->tenant_id)->whereIn('id', $cartonIds)
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $palletIds = $snapshots->pluck('pallet_id')->concat($cartons->pluck('pallet_id'))->filter()->unique();
        $pallets = Pallet::where('tenant_id', $document->tenant_id)->whereIn('id', $palletIds)
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $locked = Execution::lockForNoKeyUpdate($units)->get()->keyBy('id');
        Execution::require(! DB::table('execution_dispatch_units')->whereIn('card_id', $cardIds)->exists(),
            '成品已关联发运单，请先取消发运单再撤销入库。');
        $packing = app(UnitPackingService::class);
        foreach ($cards as $card) {
            $unit = $locked->get($card->serial_unit_id);
            $snapshot = $snapshots->get($card->serial_unit_id);
            abort_unless($unit && $snapshot && $unit->work_order_id === $card->work_order_id, 404);
            $carton = $cartons->get($unit->carton_id);
            $palletId = $unit->pallet_id ?? $carton?->pallet_id;
            $pallet = $pallets->get($palletId);
            Execution::require($unit->carton_id === $snapshot->carton_id && $unit->pallet_id === $snapshot->pallet_id
                && (! $carton?->pallet_id || $carton->pallet_id === $palletId), '包装容器已变更，请刷新后重试。');
            abort_if(($unit->carton_id && ! $carton) || ($palletId && ! $pallet), 404);
            Execution::require($unit->status !== SerialUnit::STATUS_SHIPPED && ! $unit->shipped_at
                && ! $carton?->isShipped() && $pallet?->status !== PalletStatus::Shipped, '已发运的整机不能撤销成品入库。');
            Execution::require(! $packing->isLoaded($carton, $pallet), '请先从发运装车单卸下后再撤销成品入库。');
        }
    }
}
