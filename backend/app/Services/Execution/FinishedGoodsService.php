<?php

namespace App\Services\Execution;

use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\StockDocument;
use App\Models\User;
use App\Services\Warehouse\StockDocumentService;
use App\Support\InspectionPermissions;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FinishedGoodsService
{
    public function lockPackage(SerialUnit $unit, User $actor): Collection
    {
        Execution::order($unit->work_order_id, $actor, lock: true);
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $unit->work_order_id)->findOrFail($unit->id);
        $pallet = $unit->pallet_id ?? $unit->carton?->pallet_id;

        return SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $unit->work_order_id)
            ->where(function ($members) use ($unit, $pallet) {
                $members->whereKey($unit->id);
                if ($unit->carton_id !== null) {
                    $members->orWhere('carton_id', $unit->carton_id);
                }
                if ($pallet !== null) {
                    $members->orWhere('pallet_id', $pallet)->orWhereHas('carton', fn ($cartons) => $cartons->where('pallet_id', $pallet));
                }
            })->orderBy('id')->lockForUpdate()->get();
    }

    public function storePackage(SerialUnit $unit, string $binCode, User $actor, array $checks = [], array $records = [], array $feeders = [], ?int $station = null): StockDocument
    {
        return DB::transaction(function () use ($unit, $binCode, $actor, $checks, $records, $feeders, $station) {
            $members = $this->lockPackage($unit, $actor);
            $blocked = [];
            $pending = [];
            foreach ($members as $member) {
                try {
                    $card = Execution::card($member);
                    if (DB::table('execution_stock_units')->where('card_id', $card->id)->exists()) {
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
        $packing = RouteRequirements::packStep(Execution::plan($card->release_id));
        $station = $this->authorizeStorage($unit, $card, $packing, $actor, $station);
        Execution::require(! PreassemblyInventory::isBranchOrder($card->work_order_id), '支线预装件须通过预装交接办理入库。');
        Execution::eligible($unit, $card);
        BadPartWorkflowService::assertNoOpenCases($unit);
        Execution::require($unit->serial_no && $card->fqc_at && ($packing || $card->completed_at), '请先完成逐台 FQC 签放行。');
        $location = ReceivingLocation::where('tenant_id', $actor->tenant_id)->where('code', $binCode)->where('is_active', true)->first();
        Execution::require($location?->warehouse?->is_active && $location->warehouse->acceptsProducts(), '请扫描已启用的成品库位。');
        $exists = DB::table('execution_stock_units')->where('card_id', $card->id)->first();
        if ($exists) {
            Execution::require($exists->location_id === $location->id, '该台已在其他库位上架。');

            return StockDocument::findOrFail($exists->stock_document_id);
        }
        if ($packing) {
            $this->requireSealedPackage($unit);
            app(UnitProductionService::class)->finish($unit, $packing['number'], $station ?? $packing['station'], $checks, $actor, $feeders, $records, true);
        }
        $stock = app(StockDocumentService::class);
        $doc = $stock->createDraft(['type' => StockDocument::TYPE_PRODUCT_RECEIPT, 'warehouse_id' => $location->warehouse_id,
            'work_order_id' => $unit->work_order_id, 'lines' => [['product_type_id' => $unit->workOrder->product_type_id, 'quantity' => 1, 'unit_of_measure' => 'pcs']]], $actor);
        DB::table('execution_stock_units')->insert(['card_id' => $card->id, 'stock_document_id' => $doc->id, 'location_id' => $location->id]);
        $stock->post($doc, $actor);
        Execution::event($unit, $actor, 'finished_stock_received', ['document' => $doc->document_no, 'location' => $location->code]);

        return $doc;
    }

    public function authorizeStorage(SerialUnit $unit, object $card, ?array $packing, User $actor, ?int $station): ?int
    {
        if ($packing && Execution::can($actor, Execution::OPERATE)) {
            return app(StationAssignments::class)->at($unit, $card, $packing, $actor, $station);
        }
        Execution::authorize($actor, InspectionPermissions::RECEIVE);

        return $station;
    }

    public function validateDocument(StockDocument $document): void
    {
        $order = $document->workOrder;
        if ($document->isMaterialDocument()) {
            if ($order?->execution_release_id) {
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
        $order->newQuery()->whereKey($order->id)->lockForUpdate()->firstOrFail();
        $units = DB::table('execution_stock_units as u')->join('execution_cards as c', 'c.id', '=', 'u.card_id')
            ->where('u.stock_document_id', $document->id)->select('c.*', 'u.location_id')->get();
        Execution::require($units->isNotEmpty() && $document->lines->every(fn ($l) => $l->product_type_id === $order->product_type_id)
            && (float) $document->lines->sum('quantity') === (float) $units->count(), '成品单数量必须逐台对应已签放行的 SN。');
        foreach ($units as $card) {
            $unit = SerialUnit::lockForUpdate()->findOrFail($card->serial_unit_id);
            Execution::eligible($unit, $card);
            BadPartWorkflowService::assertNoOpenCases($unit);
            $plan = Execution::plan($card->release_id);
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

    public function assertStored(SerialUnit $unit): void
    {
        $card = Execution::card($unit);
        Execution::require(! PreassemblyInventory::isBranchOrder($card->work_order_id), '支线预装件通过通用预装流程并入主线。');
        Execution::eligible($unit, $card);
        BadPartWorkflowService::assertNoOpenCases($unit);
        app(UnitProductionService::class)->verifyFinalAssembly($unit, Execution::plan($card->release_id));
        Execution::require($card->fqc_at && DB::table('execution_stock_units as u')->join('stock_documents as d', 'd.id', '=', 'u.stock_document_id')
            ->where('u.card_id', $card->id)->where('d.status', StockDocument::STATUS_POSTED)->exists(), '整机须已签放行并完成成品入库。');
    }

    public function reverse(StockDocument $document): void
    {
        $rows = DB::table('execution_stock_units')->where('stock_document_id', $document->id)->get();
        foreach ($rows as $row) {
            $card = DB::table('execution_cards')->where('id', $row->card_id)->firstOrFail();
            $unit = SerialUnit::lockForUpdate()->findOrFail($card->serial_unit_id);
            Execution::require(! $unit->packed_at && $unit->status !== SerialUnit::STATUS_SHIPPED, '已包装或发运的整机不能直接撤销成品入库。');
        }
        DB::table('execution_stock_units')->where('stock_document_id', $document->id)->delete();
        Execution::require(! \App\Models\PurchaseReceipt::where('stock_document_id', $document->id)->exists(), '采购收货上架单不能脱离原收货记录单独冲销。');
        Execution::require(! DB::table('execution_dispatch_units')->where('issue_document_id', $document->id)->exists()
            && ! DB::table('execution_transfers')->where('stock_document_id', $document->id)->exists()
            && ! DB::table('execution_returns')->where('stock_document_id', $document->id)->exists(), '关联逐台业务的出库或退料单须从原业务办理。');
    }
}
