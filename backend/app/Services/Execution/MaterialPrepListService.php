<?php

namespace App\Services\Execution;

use App\Http\Requests\Api\Mes\Warehouse\WarehouseRequestMiddleware as Json;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\ExecutionMaterialVoucherLine;
use App\Models\Line;
use App\Models\MaterialLot;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Quality\MaterialLotStopService;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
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
        if ($mode === 'by_workstation') {
            $groups = $this->byWorkstation($voucher, $actor, $order);
            $items = array_merge(...array_column($groups, 'items'));
        } else {
            $items = $this->aggregate($voucher);
        }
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
            ...($mode === 'by_workstation' ? ['groups' => $groups] : []),
        ];
    }

    public function frozenPlan(Voucher $voucher, ?int $releaseId): array
    {
        $raw = $releaseId === null ? null : DB::table('execution_releases')->where('id', $releaseId)
            ->where('work_order_id', $voucher->work_order_id)->value('plan');

        return is_string($raw) ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : [];
    }

    public function voucherLine(Voucher $voucher): ?Line
    {
        $voucher->loadMissing(['line' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name')]);
        if ($voucher->line === null && $voucher->workOrder?->line_id !== null) {
            $voucher->workOrder->loadMissing(['line' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name')]);

            return $voucher->workOrder->line;
        }

        return $voucher->line;
    }

    public function stepLocations(Voucher $voucher, Collection $lines, User $actor, array $plan): array
    {
        if ($plan === []) {
            return [];
        }

        $steps = collect($plan['steps'] ?? [])->keyBy(fn (array $step) => (int) $step['number']);
        $card = $voucher->serial_unit_id === null ? null : DB::table('execution_cards')
            ->where('serial_unit_id', $voucher->serial_unit_id)->where('work_order_id', $voucher->work_order_id)->first();
        $stationIdsByStep = [];
        $stepNumbers = $lines->flatMap(fn ($line) => [$line->step_no, $line->issue_step_no])->whereNotNull()->unique();
        foreach ($stepNumbers as $stepNo) {
            $step = $steps->get((int) $stepNo);
            if ($step === null) {
                continue;
            }

            $stationIds = array_values(array_unique(array_filter(
                array_map('intval', $step['stations'] ?? (isset($step['station']) ? [$step['station']] : [])),
                fn (int $id) => $id > 0,
            )));
            if ($card && count($stationIds) > 1) {
                $claimed = app(StationAssignments::class)->actual($card, $step);
                if ($claimed !== null && $claimed > 0) {
                    $stationIds = [$claimed];
                }
            }
            $stationIdsByStep[(int) $stepNo] = $stationIds;
        }

        $allStationIds = array_values(array_unique(array_merge(...array_values($stationIdsByStep))));
        $stations = $allStationIds === [] ? collect() : Workstation::withTrashed()->where('tenant_id', $actor->tenant_id)
            ->whereIn('id', $allStationIds)->with(['line' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name')])
            ->get(['id', 'line_id', 'code', 'name'])->keyBy('id');
        $voucherLine = $this->voucherLine($voucher);
        $locations = [];
        foreach ($stationIdsByStep as $stepNo => $stationIds) {
            $step = $steps->get($stepNo);
            $workstations = [];
            $labels = [];
            $prefixed = false;
            foreach ($stationIds as $id) {
                $station = $stations->get($id);
                if ($station === null) {
                    continue;
                }

                $workstations[] = [...$station->only('id', 'code', 'name'), 'line' => $station->line?->only('id', 'code', 'name')];
                $label = $station->name ?: $station->code;
                if (filled($station->line?->name) && (int) $station->line->id !== (int) $voucherLine?->id) {
                    $label = $station->line->name.' / '.$label;
                    $prefixed = true;
                }
                $labels[] = $label;
            }

            $stationText = implode('、', array_unique(array_filter($labels, fn ($label) => filled($label))));
            $locationParts = $prefixed ? [$stationText] : [$voucherLine?->name, $stationText];
            $location = implode(' · ', array_unique(array_filter($locationParts, fn ($part) => filled($part))));
            $stage = $step['stage'] ?? null;
            $locations[$stepNo] = [
                'step_name' => filled($step['name'] ?? null) ? trim((string) $step['name']) : null,
                'step_stage' => in_array($stage, ['online', 'offline'], true) ? $stage : null,
                'step_responsible' => filled($step['traveler']['responsible'] ?? null) ? trim((string) $step['traveler']['responsible']) : null,
                'workstations' => $workstations,
                'step_location' => $location !== '' ? $location : null,
            ];
        }

        return $locations;
    }

    private function byWorkstation(Voucher $voucher, User $actor, WorkOrder $order): array
    {
        $lines = $voucher->lines()->where('tenant_id', $actor->tenant_id)->get()
            ->sortBy(fn ($line) => [($line->issue_step_no ?? $line->step_no) ?? PHP_INT_MAX, $line->step_no ?? PHP_INT_MAX, $line->line_no]);
        $plan = $this->frozenPlan($voucher, $voucher->execution_release_id ?? $order->execution_release_id);
        $perUnit = app(MaterialVoucherService::class)->perUnitDecimilliunits($plan, $lines);
        $locations = $this->stepLocations($voucher, $lines, $actor, $plan);
        $writtenOff = app(MaterialVoucherService::class)->writtenOffQuantities($voucher);
        $stock = $this->availableStock($actor->tenant_id, $lines->pluck('material_id')->unique()->all());
        $groups = [];
        foreach ($lines as $line) {
            $stepNo = $line->step_no === null ? null : (int) $line->step_no;
            $issueStepNo = $line->issue_step_no === null ? null : (int) $line->issue_step_no;
            $deliveryStepNo = $issueStepNo ?? $stepNo;
            $key = $deliveryStepNo ?? 'unassigned';
            $location = $locations[$key] ?? [];
            $installLocation = $stepNo === null ? [] : ($locations[$stepNo] ?? []);
            $groups[$key] ??= [
                'step_no' => $deliveryStepNo, 'step_name' => $location['step_name'] ?? null, 'step_stage' => $location['step_stage'] ?? null,
                'workstation_label' => $location['step_location'] ?? $location['step_name'] ?? '未指定工序/工位',
                'workstations' => $location['workstations'] ?? [], 'items' => [],
            ];
            $qty = $perUnit->get($line->id);
            $groups[$key]['items'][] = $this->withStock([
                ...$line->only(self::GROUP_FIELDS), 'line_id' => $line->id, 'line_no' => $line->line_no,
                'requires_line_sign' => $line->requires_line_sign !== false,
                'step_no' => $stepNo, 'issue_step_no' => $issueStepNo, 'delivery_step_no' => $deliveryStepNo,
                'install_step_name' => $installLocation['step_name'] ?? null,
                'step_nos' => $deliveryStepNo === null ? [] : [$deliveryStepNo],
                'step_name' => $groups[$key]['step_name'], 'workstation_label' => $groups[$key]['workstation_label'],
                'per_unit_qty' => $qty === null ? null : (string) BigDecimal::of($qty)->withPointMovedLeft(4),
                'qty_requested' => BigDecimal::of($line->qty_requested), 'qty_issued' => $this->netIssued($line, $writtenOff),
                'qty_received' => BigDecimal::of($line->qty_received),
            ], $stock);
        }

        return array_values($groups);
    }

    private function aggregate(Voucher $voucher): array
    {
        $lines = $voucher->lines()->where('tenant_id', $voucher->tenant_id)->get();
        $writtenOff = app(MaterialVoucherService::class)->writtenOffQuantities($voucher);
        $stock = $this->availableStock($voucher->tenant_id, $lines->pluck('material_id')->unique()->all());
        $groups = [];
        foreach ($lines as $line) {
            $fields = $line->only(self::GROUP_FIELDS);
            $key = Execution::json($fields);
            $groups[$key] ??= [...$fields, 'step_nos' => [], 'issue_step_nos' => []];
            $groups[$key]['requires_line_sign'] = ($groups[$key]['requires_line_sign'] ?? false) || $line->requires_line_sign !== false;
            if ($line->step_no !== null) {
                $groups[$key]['step_nos'][(int) $line->step_no] = (int) $line->step_no;
            }
            $deliveryStepNo = $line->issue_step_no ?? $line->step_no;
            if ($deliveryStepNo !== null) {
                $groups[$key]['issue_step_nos'][(int) $deliveryStepNo] = (int) $deliveryStepNo;
            }
            $groups[$key]['qty_issued'] = $this->netIssued($line, $writtenOff)->plus($groups[$key]['qty_issued'] ?? 0);
            foreach (['qty_requested', 'qty_received'] as $field) {
                $groups[$key][$field] = BigDecimal::of($groups[$key][$field] ?? 0)->plus($line->$field);
            }
        }

        $items = [];
        foreach ($groups as $group) {
            sort($group['step_nos'], SORT_NUMERIC);
            sort($group['issue_step_nos'], SORT_NUMERIC);
            $items[] = $this->withStock($group, $stock);
        }

        return $items;
    }

    private function netIssued(ExecutionMaterialVoucherLine $line, Collection $writtenOff): BigDecimal
    {
        return BigDecimal::max(0, BigDecimal::of($line->qty_issued ?? 0)
            ->minus($writtenOff->get($line->id, 0))->minus($line->qty_returned ?? 0));
    }

    private function withStock(array $group, array $stock): array
    {
        $inventory = $stock[Execution::json([$group['material_id'], $group['material_revision']])] ?? [];
        $group['qty_pending_issue'] = BigDecimal::max(0, $group['qty_requested']->minus($group['qty_issued']));
        foreach (['qty_requested', 'qty_issued', 'qty_received', 'qty_pending_issue'] as $field) {
            $group[$field] = (string) $group[$field]->toScale(4, RoundingMode::HalfUp);
        }

        return [
            ...$group, 'warehouse_available_qty' => (string) ($inventory['total'] ?? BigDecimal::zero())->toScale(4, RoundingMode::HalfUp),
            'suggested_lots' => $inventory['lots'] ?? [],
        ];
    }

    public function availableStock(?int $tenant, array $materials): array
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
        $locations = MaterialHandoffService::issueLocations($lots, $tenant);
        $stock = [];
        foreach ($lots as $lot) {
            if ($lot->isExpired() || ! $locations->has($lot->id)) {
                continue;
            }
            $revision = $locations[$lot->id]['revision'];
            $key = Execution::json([$lot->material_id, $revision]);
            $available = BigDecimal::min($lot->quantity_available, (string) $lot->stock_qty);
            $stock[$key] ??= ['total' => BigDecimal::zero(), 'lots' => []];
            $stock[$key]['total'] = $stock[$key]['total']->plus($available);
            if (count($stock[$key]['lots']) < 5) {
                $stock[$key]['lots'][] = [
                    'lot_number' => $lot->lot_number, 'warehouse_code' => $lot->warehouse_code,
                    'bin_code' => $locations[$lot->id]['bin_code'], 'quantity_available' => (string) $available->toScale(4, RoundingMode::HalfUp),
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
