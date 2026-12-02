<?php

namespace App\Services\Execution;

use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\StockDocument;
use App\Models\User;
use App\Services\Warehouse\StockDocumentService;
use App\Support\InspectionPermissions;
use Illuminate\Support\Facades\DB;

class FinishedGoodsService
{
    public function store(SerialUnit $unit, string $binCode, User $actor): StockDocument
    {
        Execution::authorize($actor, InspectionPermissions::RECEIVE);
        $card = Execution::card($unit);
        Execution::eligible($unit, $card);
        Execution::require($unit->serial_no && $card->fqc_at && $card->completed_at, '请先完成逐台 FQC 签放行。');
        $location = ReceivingLocation::where('tenant_id', $actor->tenant_id)->where('code', $binCode)->where('is_active', true)->first();
        Execution::require($location?->warehouse?->is_active && $location->warehouse->acceptsProducts(), '请扫描已启用的成品库位。');
        $exists = DB::table('execution_stock_units')->where('card_id', $card->id)->first();
        if ($exists) {
            Execution::require($exists->location_id === $location->id, '该台已在其他库位上架。');

            return StockDocument::findOrFail($exists->stock_document_id);
        }
        $stock = app(StockDocumentService::class);
        $doc = $stock->createDraft(['type' => StockDocument::TYPE_PRODUCT_RECEIPT, 'warehouse_id' => $location->warehouse_id,
            'work_order_id' => $unit->work_order_id, 'lines' => [['product_type_id' => $unit->workOrder->product_type_id, 'quantity' => 1, 'unit_of_measure' => 'pcs']]], $actor);
        DB::table('execution_stock_units')->insert(['card_id' => $card->id, 'stock_document_id' => $doc->id, 'location_id' => $location->id]);
        $stock->post($doc, $actor);
        Execution::event($unit, $actor, 'finished_stock_received', ['document' => $doc->document_no, 'location' => $location->code]);

        return $doc;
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
        $order->newQuery()->whereKey($order->id)->lockForUpdate()->firstOrFail();
        $units = DB::table('execution_stock_units as u')->join('execution_cards as c', 'c.id', '=', 'u.card_id')
            ->where('u.stock_document_id', $document->id)->select('c.*', 'u.location_id')->get();
        Execution::require($units->isNotEmpty() && $document->lines->every(fn ($l) => $l->product_type_id === $order->product_type_id)
            && (float) $document->lines->sum('quantity') === (float) $units->count(), '成品单数量必须逐台对应已签放行的 SN。');
        foreach ($units as $card) {
            $unit = SerialUnit::lockForUpdate()->findOrFail($card->serial_unit_id);
            Execution::eligible($unit, $card);
            app(UnitProductionService::class)->verifyFinalAssembly($unit, Execution::plan($card->release_id));
            Execution::require($card->work_order_id === $order->id && $card->fqc_at && $card->completed_at && $unit->serial_no
                && ReceivingLocation::whereKey($card->location_id)->where('warehouse_id', $document->warehouse_id)->exists(), 'FQC 放行或收货库位不符。');
        }
    }

    public function assertStored(SerialUnit $unit): void
    {
        $card = Execution::card($unit);
        Execution::eligible($unit, $card);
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
            && ! DB::table('execution_returns')->where('stock_document_id',$document->id)->exists(), '关联逐台业务的出库或退料单须从原业务办理。');
    }
}
