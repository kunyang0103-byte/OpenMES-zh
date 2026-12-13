<?php

namespace App\Services\Execution;

use App\Http\Requests\Api\Mes\Warehouse\WarehouseRequestMiddleware as Json;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\MaterialLot;
use App\Models\PurchaseReceipt;
use App\Models\ReceivingLocation;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Services\Quality\MaterialLotStopService;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

class MaterialPrepListService
{
    public const VIEW_PERMISSIONS = ['tab:warehouse', 'warehouse.issue', 'receiving.receive', 'create work orders', 'edit work orders', Execution::MATERIAL_SIGN];

    private const GROUP_FIELDS = ['material_id', 'material_code', 'material_name', 'material_revision', 'uom', 'supply_mode', 'is_consumable'];

    public function build(Voucher $voucher, User $actor, string $mode = 'summary'): array
    {
        abort_unless($voucher->tenant_id === $actor->tenant_id, 404);
        abort_unless(collect(self::VIEW_PERMISSIONS)->contains(fn ($permission) => Execution::can($actor, $permission)), 403);
        $order = WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor)->with('erpJobs')->findOrFail($voucher->work_order_id);
        if ($voucher->status === Voucher::CANCELLED) {
            throw new HttpResponseException(Json::error(409, 'STATE_CONFLICT', '已取消的发料单不可导出备料清单。'));
        }

        $jobs = $order->erpJobs->pluck('erp_job_no')->all();
        $items = $this->aggregate($voucher);
        $totals = ['total_items' => count($items)];
        foreach (['requested', 'issued', 'pending_issue'] as $name) {
            $total = BigDecimal::zero();
            foreach ($items as $item) {
                $total = $total->plus($item['qty_'.$name]);
            }
            $totals['total_'.$name] = (string) $total->toScale(4, RoundingMode::HalfUp);
        }

        $split = false;
        $notice = null;
        if ($mode === 'by_job') {
            $expanded = $voucher->voucher_type === Voucher::EMERGENCY_REISSUE ? null : $this->splitByJob($items, $jobs, $order);
            if ($expanded === null) {
                $notice = $voucher->voucher_type === Voucher::EMERGENCY_REISSUE
                    ? '应急补发单仅针对单台设备，已按整单汇总输出。'
                    : '当前绑定 ERP 任务数与工单计划台数不一致或部分物料用量不可均分，已按整单汇总输出。';
            } else {
                $split = true;
                $items = $expanded;
            }
        }

        return [
            'voucher' => $voucher->only('id', 'voucher_no', 'status', 'priority', 'requested_at'),
            'work_order' => [...$order->only('id', 'order_no', 'erp_project_no'), 'planned_qty' => (int) $order->planned_qty, 'erp_job_nos' => $jobs],
            'mode' => $mode, 'split_applied' => $split, 'split_notice' => $notice,
            'summary' => $totals, 'items' => $items,
        ];
    }

    private function aggregate(Voucher $voucher): array
    {
        $lines = $voucher->lines()->where('tenant_id', $voucher->tenant_id)->get();
        $stock = $this->availableStock($voucher->tenant_id, $lines->pluck('material_id')->unique()->all());
        $groups = [];
        foreach ($lines as $line) {
            $fields = $line->only(self::GROUP_FIELDS);
            $key = Execution::json($fields);
            $groups[$key] ??= [...$fields, 'step_nos' => []];
            if ($line->step_no !== null) {
                $groups[$key]['step_nos'][(int) $line->step_no] = (int) $line->step_no;
            }
            foreach (['qty_requested', 'qty_issued', 'qty_received'] as $field) {
                $groups[$key][$field] = BigDecimal::of($groups[$key][$field] ?? 0)->plus($line->$field);
            }
        }

        $items = [];
        foreach ($groups as $group) {
            sort($group['step_nos'], SORT_NUMERIC);
            $inventory = $stock[Execution::json([$group['material_id'], $group['material_revision']])] ?? [];
            $group['qty_pending_issue'] = BigDecimal::max(0, $group['qty_requested']->minus($group['qty_issued']));
            foreach (['qty_requested', 'qty_issued', 'qty_received', 'qty_pending_issue'] as $field) {
                $group[$field] = (string) $group[$field]->toScale(4, RoundingMode::HalfUp);
            }
            $items[] = [
                ...$group, 'warehouse_available_qty' => (string) ($inventory['total'] ?? BigDecimal::zero())->toScale(4, RoundingMode::HalfUp),
                'suggested_lots' => $inventory['lots'] ?? [],
            ];
        }

        return $items;
    }

    private function availableStock(?int $tenant, array $materials): array
    {
        $lots = MaterialLot::query()
            ->join('warehouse_stocks as s', 's.material_lot_id', '=', 'material_lots.id')
            ->join('warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->whereColumn('s.material_id', 'material_lots.material_id')->whereColumn('s.warehouse_id', 'material_lots.warehouse_id')
            ->where('material_lots.tenant_id', $tenant)->where('s.tenant_id', $tenant)->where('w.tenant_id', $tenant)
            ->whereNull('w.deleted_at')->where('w.is_active', true)
            ->whereIn('w.kind', [Warehouse::KIND_RAW_MATERIAL, Warehouse::KIND_MIXED])
            ->whereIn('material_lots.material_id', $materials)->where('material_lots.status', MaterialLot::STATUS_RELEASED)
            ->where('material_lots.quantity_available', '>', 0)->where('s.quantity', '>', 0)
            ->whereNotIn('material_lots.id', MaterialLotStopService::stoppedLots())
            ->orderBy('material_lots.received_at')->orderBy('material_lots.id')
            ->get(['material_lots.*', 's.quantity as stock_qty', 'w.code as warehouse_code']);
        $receipts = PurchaseReceipt::where('tenant_id', $tenant)->whereIntegerInRaw('inspection_id', $lots->pluck('inspection_id')->filter())
            ->get(['inspection_id', 'material_revision', 'receiving_location_id'])->keyBy('inspection_id');
        $receiptBins = DB::table('stock_document_lines as l')->join('purchase_receipts as r', 'r.stock_document_id', '=', 'l.stock_document_id')
            ->where('r.tenant_id', $tenant)->whereNull('l.deleted_at')->whereIntegerInRaw('l.material_lot_id', $lots->modelKeys())
            ->whereNotNull('r.receiving_location_id')->pluck('r.receiving_location_id', 'l.material_lot_id');
        $binIds = $lots->mapWithKeys(fn ($lot) => [$lot->id => $lot->extra_data['receiving_location_id']
            ?? $receipts->get($lot->inspection_id)?->receiving_location_id ?? $receiptBins->get($lot->id)]);
        $bins = ReceivingLocation::where('tenant_id', $tenant)->whereIntegerInRaw('id', $binIds->filter()->unique())
            ->where('is_active', true)->where('is_quarantine', false)->get()->keyBy('id');

        $stock = [];
        foreach ($lots as $lot) {
            $binId = $binIds->get($lot->id);
            $bin = $bins->get($binId);
            if ($lot->isExpired() || ($binId && $bin?->warehouse_id !== $lot->warehouse_id)) {
                continue;
            }
            $revision = $receipts->get($lot->inspection_id)?->material_revision ?? $lot->extra_data['revision'] ?? null;
            $key = Execution::json([$lot->material_id, $revision]);
            $available = BigDecimal::min($lot->quantity_available, (string) $lot->stock_qty);
            $stock[$key] ??= ['total' => BigDecimal::zero(), 'lots' => []];
            $stock[$key]['total'] = $stock[$key]['total']->plus($available);
            if (count($stock[$key]['lots']) < 5) {
                $stock[$key]['lots'][] = [
                    'lot_number' => $lot->lot_number, 'warehouse_code' => $lot->warehouse_code,
                    'bin_code' => $bin?->code, 'quantity_available' => (string) $available->toScale(4, RoundingMode::HalfUp),
                ];
            }
        }

        return $stock;
    }

    private function splitByJob(array $items, array $jobs, WorkOrder $order): ?array
    {
        if ($jobs === [] || ! BigDecimal::of($order->planned_qty ?? 0)->isEqualTo(count($jobs))) {
            return null;
        }
        try {
            foreach ($items as $index => $item) {
                $items[$index]['per_job_qty'] = (string) BigDecimal::of($item['qty_requested'])->dividedBy(count($jobs), 3);
            }
        } catch (RoundingNecessaryException) {
            return null;
        }

        $expanded = [];
        foreach ($jobs as $job) {
            foreach ($items as $item) {
                $expanded[] = [...$item, 'erp_job_no' => $job];
            }
        }

        return $expanded;
    }

    public static function sanitizeSpreadsheetCell(string $value): string
    {
        return preg_match('/^[\t\r\n]|^\s*[=+\-@]/u', $value) === 1 ? "'".$value : $value;
    }
}
