<?php

namespace App\Services\Execution;

use App\Enums\ShipmentStatus;
use App\Models\Pallet;
use App\Models\SerialUnit;
use App\Models\Shipment;
use App\Models\StockDocument;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Logistics\ShipmentLoadingService;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Warehouse\StockDocumentService;
use App\Support\Integration\ShipmentPresenter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SalesDispatchService
{
    public function create(string $number, string $salesOrder, array $rows, User $actor, array $logistics = []): Shipment
    {
        Execution::authorize($actor, Execution::SHIP);

        return DB::transaction(fn () => $this->createLocked($number, $salesOrder, $rows, $actor, $logistics), attempts: 3);
    }

    private function createLocked(string $number, string $salesOrder, array $rows, User $actor, array $logistics): Shipment
    {
        $entries = [];
        $containers = [];
        $containerUnits = [];
        $counts = [];
        $customer = null;
        if ($existing = Shipment::where('tenant_id', $actor->tenant_id)->where('shipment_no', $number)->lockForUpdate()->first()) {
            $this->authorizeShipmentOrders($existing, $actor);
            $previous = DB::table('execution_dispatch_units as d')->join('execution_sales_lines as s', 's.id', '=', 'd.sales_line_id')
                ->join('execution_cards as c', 'c.id', '=', 'd.card_id')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
                ->where('d.shipment_id', $existing->id)->get(['s.line_no', 'u.serial_no'])->map(fn ($r) => [$r->line_no, $r->serial_no])->all();
            $sent = array_map(fn ($r) => [$r['line'], $r['serial']], $rows);
            sort($previous);
            sort($sent);
            $sentLogistics = array_merge(array_fill_keys(Shipment::LOGISTICS_FIELDS, null), self::logisticsFields($logistics));
            $existingLogistics = Arr::only($existing->attributesToArray(), Shipment::LOGISTICS_FIELDS);
            ksort($sentLogistics);
            ksort($existingLogistics);
            Execution::require($existing->erp_reference === $salesOrder && $previous === $sent && $existingLogistics === $sentLogistics,
                '发运单号已被其他清单占用。');

            return $existing;
        }
        // Match confirmation: shipment (on replay), orders, sales lines, cartons, pallets, units.
        $requested = SerialUnit::where('tenant_id', $actor->tenant_id)->whereIn('serial_no', array_column($rows, 'serial'))
            ->get()->keyBy('serial_no');
        $orderIds = $requested->pluck('work_order_id')->unique();
        Execution::require(! $orderIds->containsStrict(null), '请扫描有效的成品 SN。');
        $orders = WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor)->whereIn('id', $orderIds)->orderBy('id');
        abort_unless(Execution::lockForNoKeyUpdate($orders)->get(['id'])->count() === $orderIds->count(), 404);
        $lines = DB::table('execution_sales_lines')->where('tenant_key', $actor->tenant_id ?? 0)->where('order_no', $salesOrder)
            ->where('active', true)->orderBy('id')->lockForUpdate()->get()->keyBy('line_no');
        $cartons = UnitCarton::whereIn('id', $requested->pluck('carton_id')->filter())->orderBy('id')->lockForUpdate()->get();
        Pallet::whereIn('id', $requested->pluck('pallet_id')->concat($cartons->pluck('pallet_id'))->filter())
            ->orderBy('id')->lockForUpdate()->get();
        $locked = SerialUnit::where('tenant_id', $actor->tenant_id)->whereIn('id', $requested->pluck('id'))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('serial_no');
        foreach ($rows as $row) {
            $line = $lines->get($row['line']);
            Execution::require((bool) $line, 'ERP 快照中没有该销售单的有效行。');
            $unit = $locked->get($row['serial']);
            $original = $requested->get($row['serial']);
            Execution::require($unit && $original && $unit->id === $original->id && $unit->work_order_id === $original->work_order_id
                && $unit->carton_id === $original->carton_id && $unit->pallet_id === $original->pallet_id, '请扫描有效的成品 SN。');
            app(FinishedGoodsService::class)->assertStored($unit);
            BadPartWorkflowService::assertNoOpenCases($unit);
            $card = Execution::card($unit);
            $plan = Execution::plan($card->release_id);
            Execution::require($unit->serial_no === $row['serial'] && $unit->workOrder->product_type_id === $line->product_type_id
                && $plan['revision'] === $line->revision && ($customer === null || $customer === $line->customer_code)
                && (! $unit->workOrder->customer_order_no || $unit->workOrder->customer_order_no === $salesOrder)
                && (! $unit->workOrder->execution_sales_line_id || (int) $unit->workOrder->execution_sales_line_id === (int) $line->id),
                '整机成品编号、产品版本、工单销售单号或客户与销售行不符。');
            $customer = $line->customer_code;
            Execution::require(! isset($entries[$card->id]) && ! DB::table('execution_dispatch_units')->where('card_id', $card->id)->exists(), '同一 SN 已列入发运计划。');
            $pallet = $unit->pallet ?? $unit->carton?->pallet;
            $carton = $unit->carton;
            $package = app(FinishedGoodsService::class)->requireDispatchPackage($unit);
            $container = $this->container($package);
            $key = $container['unit_type'].'/'.$container['identifier'];
            if (! isset($containers[$key])) {
                $containers[$key] = $container;
                $members = $this->units($pallet, $carton, lock: true);
                $this->assertNoScrap($members);
                $containerUnits[$key] = $members->pluck('id')->all();
            }
            $entries[$card->id] = ['sales_line_id' => $line->id, 'card_id' => $card->id, 'serial_unit_id' => $unit->id];
            $counts[$line->id] = ($counts[$line->id] ?? 0) + 1;
        }
        $expected = collect($containerUnits)->flatten()->unique()->sort()->values()->all();
        $selected = collect(array_column($entries, 'serial_unit_id'))->sort()->values()->all();
        Execution::require($expected === $selected, '请扫描实际发运的整箱或整托，清单须包含容器内的全部整机。');
        foreach ($lines->whereIn('id', array_keys($counts)) as $line) {
            $reserved = DB::table('execution_dispatch_units')->where('sales_line_id', $line->id)->count();
            Execution::require($reserved + ($counts[$line->id] ?? 0) <= $line->quantity, '发运数量超过销售行可发数量。');
        }
        $shipment = app(ShipmentLoadingService::class)->create([
            'shipment_no' => $number, 'erp_reference' => $salesOrder, 'destination' => $customer,
            ...self::logisticsFields($logistics),
        ], array_values($containers), $actor);
        foreach ($entries as $entry) {
            DB::table('execution_dispatch_units')->insert(['sales_line_id' => $entry['sales_line_id'], 'card_id' => $entry['card_id'], 'shipment_id' => $shipment->id]);
        }

        return $shipment;
    }

    public static function logisticsFields(array $data): array
    {
        $fields = Arr::only($data, Shipment::LOGISTICS_FIELDS);
        foreach ($fields as $field => $value) {
            if (is_string($value)) {
                $trimmed = trim($value);
                $fields[$field] = $trimmed === '' ? null : $trimmed;
            }
        }

        return $fields;
    }

    public function updateLogistics(Shipment $shipment, array $logistics, User $actor): Shipment
    {
        Execution::authorize($actor, Execution::SHIP);

        return DB::transaction(function () use ($shipment, $logistics, $actor) {
            $locked = Shipment::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($shipment->id);
            $this->authorizeShipmentOrders($locked, $actor);
            Execution::require($locked->status !== ShipmentStatus::Cancelled, '已取消的装车单不能修改物流信息。');
            $locked->update(self::logisticsFields($logistics));

            return $locked->fresh(ShipmentPresenter::RELATIONS);
        }, 3);
    }

    public function authorizeShipmentOrders(Shipment $shipment, User $actor): void
    {
        $orders = DB::table('execution_dispatch_units as d')->join('execution_cards as c', 'c.id', '=', 'd.card_id')
            ->where('d.shipment_id', $shipment->id)->distinct()->pluck('c.work_order_id');
        foreach ($orders as $order) {
            Execution::order($order, $actor, lock: false);
        }
    }

    public function scanPackage(string $barcode, User $actor, ?string $salesOrder = null): array
    {
        Execution::authorize($actor, Execution::SHIP);
        $barcode = strtoupper(trim($barcode));
        $pallet = Pallet::where('tenant_id', $actor->tenant_id)->whereRaw('UPPER(pallet_no) = ?', [$barcode])->first();
        $carton = $pallet ? null : UnitCarton::where('tenant_id', $actor->tenant_id)->whereRaw('UPPER(carton_no) = ?', [$barcode])->first();
        if ($carton?->pallet) {
            $pallet = $carton->pallet;
        }
        if (! $pallet && ! $carton) {
            $unit = Execution::lookup($barcode, $actor);
            Execution::require((bool) $unit, '未找到该条码。请扫描已封箱或封托的标签，也可扫描整机 SN。');
            $this->shippingOrder((int) $unit->work_order_id, $actor);
            $this->assertNotDispatched($unit);
            app(FinishedGoodsService::class)->requireDispatchPackage($unit);
            $carton = $unit->carton;
            $pallet = $unit->pallet ?? $carton?->pallet;
        }
        $units = $this->units($pallet, $carton)->where('tenant_id', $actor->tenant_id);
        Execution::require($units->isNotEmpty() && $units->count() <= Shipment::MAX_ITEMS, '容器没有整机或超过单张发运清单的台数。');
        $this->assertNoScrap($units);
        $rows = [];
        $remaining = 's.quantity - (select count(*) from execution_dispatch_units d where d.sales_line_id = s.id)';
        foreach ($units as $unit) {
            $order = $this->shippingOrder((int) $unit->work_order_id, $actor);
            $this->assertNotDispatched($unit);
            Execution::require($order->execution_release_id && $unit->serial_no, '容器内存在没有成品 SN 的逐台整机或普通物料。');
            $finished = app(FinishedGoodsService::class);
            $package = $finished->requireDispatchPackage($unit);
            $finished->assertStored($unit);
            $card = Execution::card($unit);
            $plan = Execution::plan($card->release_id);
            $matches = DB::table('execution_sales_lines as s')->where('s.tenant_key', $actor->tenant_id ?? 0)
                ->where('s.active', true)->where('s.product_type_id', $order->product_type_id)->where('s.revision', $plan['revision'])
                ->when($order->customer_order_no, fn ($q) => $q->where('s.order_no', $order->customer_order_no))
                ->when($order->execution_sales_line_id, fn ($q) => $q->where('s.id', $order->execution_sales_line_id))
                ->when($salesOrder, fn ($q) => $q->where('s.order_no', $salesOrder))
                ->whereRaw("$remaining > 0")
                ->select('s.order_no', 's.line_no', 's.customer_code')->selectRaw("$remaining as remaining_qty")
                ->orderBy('s.order_no')->orderBy('s.line_no')->get();
            Execution::require($matches->isNotEmpty(), '该整机没有产品、版本及余量均匹配的有效销售单行。');
            $rows[] = ['serial' => $unit->serial_no, 'choices' => $matches];
        }

        $container = $this->container($package);

        return [...$container, 'rows' => $rows];
    }

    private function assertNoScrap(iterable $units): void
    {
        foreach ($units as $unit) {
            Execution::require($unit->status !== SerialUnit::STATUS_SCRAPPED, '托盘或箱内包含已报废整机，请移出后再发运。');
        }
    }

    private function assertNotDispatched(SerialUnit $unit): void
    {
        $dispatch = DB::table('execution_dispatch_units as d')->join('execution_cards as c', 'c.id', '=', 'd.card_id')
            ->where('c.serial_unit_id', $unit->id)->first(['d.issue_document_id']);
        Execution::require($unit->status !== SerialUnit::STATUS_SHIPPED && ! $unit->shipped_at && ! $dispatch?->issue_document_id,
            '该整机已完成发运，不可重复装车。');
        Execution::require(! $dispatch, '该容器已列入发运清单，请从待装车清单继续。');
    }

    public static function newShipmentNumber(): string
    {
        return 'MES-'.Str::ulid();
    }

    private function shippingOrder(int $id, User $actor, bool $lock = false): WorkOrder
    {
        $order = WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor)->whereKey($id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        Execution::require((bool) $order, '当前账号未分配该工单的产线，请联系主管开通发运范围。');

        return $order;
    }

    private function container(array $package): array
    {
        return $package['pallet'] ? ['unit_type' => 'pallet', 'identifier' => $package['pallet']]
            : ['unit_type' => 'carton', 'identifier' => $package['carton']];
    }

    private function units(?Pallet $pallet, ?UnitCarton $carton, bool $lock = false)
    {
        if ((! $pallet || ! $pallet->id) && (! $carton || ! $carton->id)) {
            return collect();
        }

        return SerialUnit::query()
            ->when($pallet, fn ($q) => $q->where(fn ($where) => $where->where('pallet_id', $pallet->id)
                ->orWhereIn('carton_id', UnitCarton::where('pallet_id', $pallet->id)->select('id'))))
            ->when(! $pallet, fn ($q) => $q->where('carton_id', $carton->id))->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get();
    }

    public function assertShippingDocument(?Pallet $pallet, ?UnitCarton $carton): void
    {
        $units = $this->units($pallet, $carton, lock: true);
        $this->assertNoScrap($units);
        foreach ($units as $unit) {
            Execution::require(! MaterialLotStopService::holds($unit), MaterialLotStopService::MESSAGE);
            if (! $unit->workOrder?->execution_release_id) {
                continue;
            }
            app(UnitShortageService::class)->assertNoOpenShortages($unit);
            BadPartWorkflowService::assertNoOpenCases($unit);
            $card = Execution::card($unit);
            Execution::require(DB::table('execution_dispatch_units as d')->join('stock_documents as s', 's.id', '=', 'd.issue_document_id')
                ->where('d.card_id', $card->id)->where('s.status', StockDocument::STATUS_POSTED)->exists(),
                '受控托盘或箱须通过销售发运清单确认装车。');
        }
    }

    public function reason(Shipment $shipment, ?Pallet $pallet, ?UnitCarton $carton, bool $checkManifest = true): ?string
    {
        if (! $pallet && ! $carton) {
            return null;
        }
        $units = $this->units($pallet, $carton);
        if ($units->contains(fn ($unit) => MaterialLotStopService::holds($unit))) {
            return MaterialLotStopService::MESSAGE;
        }
        if (app(UnitShortageService::class)->openCountsForUnits($units->modelKeys()) !== []) {
            return '托盘或箱内存在未关闭的欠料记录，请先补齐。';
        }
        if (! $checkManifest) {
            return null;
        }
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
            } catch (ValidationException $e) {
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
        $groups = $rows->groupBy(fn ($r) => $r->work_order_id.':'.$r->warehouse_id)
            ->sortBy(fn ($group) => [(int) $group->first()->work_order_id, (int) $group->first()->warehouse_id]);
        foreach ($groups as $group) {
            $first = $group->first();
            $order = $this->shippingOrder($first->work_order_id, $actor, true);
            $shortages = app(UnitShortageService::class);
            $blocked = $shortages->openCountsForUnits($group->pluck('serial_unit_id')->all());
            if ($blocked !== []) {
                $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)
                    ->lockForUpdate()->findOrFail(array_key_first($blocked));
                $shortages->assertNoOpenShortages($unit);
            }
            $stock = app(StockDocumentService::class);
            $doc = $stock->createDraft(['type' => StockDocument::TYPE_PRODUCT_ISSUE, 'warehouse_id' => $first->warehouse_id, 'work_order_id' => $order->id,
                'notes' => $shipment->shipment_no, 'lines' => [['product_type_id' => $order->product_type_id, 'quantity' => $group->count(), 'unit_of_measure' => 'pcs']]], $actor);
            DB::table('execution_dispatch_units')->whereIn('id', $group->pluck('id'))->update(['issue_document_id' => $doc->id]);
            $stock->post($doc, $actor);
        }
    }
}
