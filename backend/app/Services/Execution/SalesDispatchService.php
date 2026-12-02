<?php

namespace App\Services\Execution;

use App\Models\Pallet;
use App\Models\SerialUnit;
use App\Models\Shipment;
use App\Models\StockDocument;
use App\Models\UnitCarton;
use App\Models\User;
use App\Services\Logistics\ShipmentLoadingService;
use App\Services\Warehouse\StockDocumentService;
use Illuminate\Support\Facades\DB;

class SalesDispatchService
{
    public function create(string $number, string $salesOrder, array $rows, User $actor): Shipment
    {
        Execution::authorize($actor, Execution::SHIP);
        $entries = [];
        $containers = [];
        $counts = [];
        $customer = null;
        $lines = DB::table('execution_sales_lines')->where('tenant_key', $actor->tenant_id ?? 0)->where('order_no', $salesOrder)
            ->where('active', true)->orderBy('id')->lockForUpdate()->get()->keyBy('line_no');
        if ($existing = Shipment::where('tenant_id', $actor->tenant_id)->where('shipment_no', $number)->lockForUpdate()->first()) {
            $previous = DB::table('execution_dispatch_units as d')->join('execution_sales_lines as s', 's.id', '=', 'd.sales_line_id')
                ->join('execution_cards as c', 'c.id', '=', 'd.card_id')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
                ->where('d.shipment_id', $existing->id)->get(['s.line_no', 'u.serial_no'])->map(fn ($r) => [$r->line_no, $r->serial_no])->all();
            $sent = array_map(fn ($r) => [$r['line'], $r['serial']], $rows);
            sort($previous);
            sort($sent);
            Execution::require($existing->erp_reference === $salesOrder && $previous === $sent, '发运单号已被其他清单占用。');

            return $existing;
        }
        foreach ($rows as $row) {
            $line = $lines->get($row['line']);
            Execution::require((bool) $line, 'ERP 快照中没有该销售单的有效行。');
            $unit = Execution::unit($row['serial'], $actor);
            app(FinishedGoodsService::class)->assertStored($unit);
            $card = Execution::card($unit);
            $plan = Execution::plan($card->release_id);
            Execution::require($unit->serial_no === $row['serial'] && $unit->workOrder->product_type_id === $line->product_type_id
                && $plan['revision'] === $line->revision && ($customer === null || $customer === $line->customer_code)
                && (! $unit->workOrder->customer_order_no || $unit->workOrder->customer_order_no === $salesOrder),
                '整机成品编号、产品版本、工单销售单号或客户与销售行不符。');
            $customer = $line->customer_code;
            Execution::require(! isset($entries[$card->id]) && ! DB::table('execution_dispatch_units')->where('card_id', $card->id)->exists(), '同一 SN 已列入发运计划。');
            $pallet = $unit->pallet ?? $unit->carton?->pallet;
            $carton = $unit->carton;
            Execution::require((bool) ($pallet || $carton), '请先装托或装箱。');
            $container = $pallet ? ['unit_type' => 'pallet', 'identifier' => $pallet->pallet_no] : ['unit_type' => 'carton', 'identifier' => $carton->carton_no];
            $containers[$container['unit_type'].'/'.$container['identifier']] = $container;
            $entries[$card->id] = ['sales_line_id' => $line->id, 'card_id' => $card->id];
            $counts[$line->id] = ($counts[$line->id] ?? 0) + 1;
        }
        foreach ($lines as $line) {
            $reserved = DB::table('execution_dispatch_units')->where('sales_line_id', $line->id)->count();
            Execution::require($reserved + ($counts[$line->id] ?? 0) <= $line->quantity, '发运数量超过销售行可发数量。');
        }
        $shipment = app(ShipmentLoadingService::class)->create(['shipment_no' => $number, 'erp_reference' => $salesOrder, 'destination' => $customer], array_values($containers), $actor);
        foreach ($entries as $entry) {
            DB::table('execution_dispatch_units')->insert([...$entry, 'shipment_id' => $shipment->id]);
        }

        return $shipment;
    }

    private function units(?Pallet $pallet, ?UnitCarton $carton)
    {
        return SerialUnit::where('status', '!=', SerialUnit::STATUS_SCRAPPED)
            ->when($pallet, fn ($q) => $q->where(fn ($where) => $where->where('pallet_id', $pallet->id)
                ->orWhereIn('carton_id', UnitCarton::where('pallet_id', $pallet->id)->select('id'))))
            ->when(! $pallet, fn ($q) => $q->where('carton_id', $carton->id))->orderBy('id')->get();
    }

    public function assertShippingDocument(?Pallet $pallet, ?UnitCarton $carton): void
    {
        foreach ($this->units($pallet, $carton) as $unit) {
            if (! $unit->workOrder?->execution_release_id) {
                continue;
            }
            $card = Execution::card($unit);
            Execution::require(DB::table('execution_dispatch_units as d')->join('stock_documents as s', 's.id', '=', 'd.issue_document_id')
                ->where('d.card_id', $card->id)->where('s.status', StockDocument::STATUS_POSTED)->exists(),
                '受控托盘或箱须通过销售发运清单确认装车。');
        }
    }

    public function reason(Shipment $shipment, ?Pallet $pallet, ?UnitCarton $carton): ?string
    {
        if (! $pallet && ! $carton) {
            return null;
        }
        $units = $this->units($pallet, $carton);
        $manifest = DB::table('execution_dispatch_units')->where('shipment_id', $shipment->id);
        $managed = $manifest->exists();
        if (! $managed && ! $units->contains(fn ($u) => $u->workOrder?->execution_release_id)) {
            return null;
        }
        if (! $managed || $units->isEmpty()) {
            return '受控整机必须通过已关联 ERP 销售单的发运清单装车。';
        }
        foreach ($units as $unit) {
            $card = DB::table('execution_cards')->where('serial_unit_id', $unit->id)->first();
            if (! $card || ! (clone $manifest)->where('card_id', $card->id)->exists()) {
                return '托盘或箱内存在不属于本次发运清单的整机。';
            }
            try {
                app(FinishedGoodsService::class)->assertStored($unit);
            } catch (\Illuminate\Validation\ValidationException $e) {
                return collect($e->errors())->flatten()->first();
            }
        }

        return null;
    }

    public function issue(Shipment $shipment, $loaded, User $actor): void
    {
        $rows = DB::table('execution_dispatch_units as d')->join('execution_cards as c', 'c.id', '=', 'd.card_id')
            ->join('execution_stock_units as s', 's.card_id', '=', 'c.id')->join('receiving_locations as l', 'l.id', '=', 's.location_id')
            ->join('execution_sales_lines as sl', 'sl.id', '=', 'd.sales_line_id')
            ->where('d.shipment_id', $shipment->id)->select('c.serial_unit_id', 'c.work_order_id', 'l.warehouse_id', 'sl.active', 'd.id')->get();
        if (! $rows->count()) {
            Execution::require(! DB::table('execution_dispatch_units')->where('shipment_id', $shipment->id)->exists(), '清单内缺少有效在库整机。');

            return;
        }
        $salesIds = DB::table('execution_dispatch_units')->where('shipment_id', $shipment->id)->distinct()->pluck('sales_line_id');
        $sales = DB::table('execution_sales_lines')->whereIn('id', $salesIds)->orderBy('id')->lockForUpdate()->get();
        foreach ($sales as $line) {
            Execution::require($line->active && $line->order_no === $shipment->erp_reference &&
                DB::table('execution_dispatch_units')->where('sales_line_id', $line->id)->count() <= $line->quantity,
                'ERP 销售行已关闭、变更或可发数量不足。');
        }
        Execution::authorize($actor, Execution::SHIP);
        $actual = collect();
        foreach ($loaded as $item) {
            $actual = $actual->merge($this->units($item->unit_type === 'pallet' ? $item->pallet : null, $item->unit_type === 'carton' ? $item->carton : null)->pluck('id'));
        }
        Execution::require($actual->unique()->sort()->values()->all() === $rows->pluck('serial_unit_id')->sort()->values()->all()
            && $rows->every(fn ($r) => (bool) $r->active), '实际装车 SN 必须与有效销售发运清单完全一致。');
        foreach ($rows->groupBy(fn ($r) => $r->work_order_id.':'.$r->warehouse_id) as $group) {
            $first = $group->first();
            $order = Execution::order($first->work_order_id, $actor);
            $stock = app(StockDocumentService::class);
            $doc = $stock->createDraft(['type' => StockDocument::TYPE_PRODUCT_ISSUE, 'warehouse_id' => $first->warehouse_id, 'work_order_id' => $order->id,
                'notes' => $shipment->shipment_no, 'lines' => [['product_type_id' => $order->product_type_id, 'quantity' => $group->count(), 'unit_of_measure' => 'pcs']]], $actor);
            DB::table('execution_dispatch_units')->whereIn('id', $group->pluck('id'))->update(['issue_document_id' => $doc->id]);
            $stock->post($doc,$actor);
        }
    }
}
