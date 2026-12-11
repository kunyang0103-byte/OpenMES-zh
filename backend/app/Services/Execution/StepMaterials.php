<?php

namespace App\Services\Execution;

use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\PurchaseReceipt;
use App\Models\SerialUnit;
use App\Models\WorkOrder;
use App\Services\Quality\MaterialLotStopService;
use Illuminate\Support\Facades\DB;

class StepMaterials
{
    public function __construct(private MaterialHandoffService $handoff, private SubstituteApprovals $substitutes) {}

    public function forOrder(WorkOrder $order): array
    {
        $cards = DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->where('c.work_order_id', $order->id)->orderBy('c.id')->get(['c.id', 'c.release_id', 'c.cycle', 'c.operation_cycles', 'u.id as unit_id', 'u.status']);
        // Removed parts stay in the consumption ledger. A later scan needs a
        // fresh signed unit of material even if the part was already removed.
        $components = DB::table('serial_unit_components as b')->join('serial_units as u', 'u.id', '=', 'b.serial_unit_id')
            ->leftJoin('batch_steps as s', 's.id', '=', 'b.batch_step_id')->where('u.work_order_id', $order->id)
            ->get(['b.serial_unit_id', 'b.material_id', 'b.material_lot_id', 'b.component_serial_unit_id', 'b.quantity', 'b.unbound_at',
                'b.substitute_approval_id', 'b.actual_revision', 's.step_number']);
        $signed = $this->handoff->signedLots($order->id);
        $substituteReceipts = $this->handoff->signedSubstitutes($order->id);
        $lots = MaterialLot::whereIn('id', $signed->keys()->merge($substituteReceipts->pluck('material_lot_id'))->merge($components->pluck('material_lot_id')->filter())->unique())
            ->get(['id', 'material_id', 'status', 'inspection_id', 'extra_data', 'lot_number'])->keyBy('id');
        $revisions = PurchaseReceipt::whereIn('inspection_id', $lots->pluck('inspection_id')->filter()->unique())->pluck('material_revision', 'inspection_id');
        $stoppedLots = MaterialLotStopService::stoppedLots()->whereIn('l.material_lot_id', $lots->keys())->pluck('l.material_lot_id')->flip();
        $lotInfo = $lots->map(fn ($lot) => [
            'key' => $this->key($lot->material_id, $revisions->get($lot->inspection_id) ?? ($lot->extra_data['revision'] ?? null)),
            'qualified' => $this->qualified($lot) && ! $stoppedLots->has($lot->id),
            'identifier' => $lot->lot_number,
        ]);
        $serials = SerialUnit::whereIn('id', $components->whereNull('material_lot_id')->pluck('component_serial_unit_id')->filter()->unique())
            ->get(['id', 'serial_no', 'psn', 'extra_data'])->keyBy('id');
        $used = $components->whereNull('substitute_approval_id')->whereNotNull('material_lot_id')->groupBy('material_lot_id')->map->sum('quantity');
        $available = [];
        foreach ($signed as $lotId => $quantity) {
            $info = $lotInfo->get($lotId);
            if ($info && $info['qualified']) {
                $key = $info['key'];
                $available[$key] = ($available[$key] ?? 0) + max(0, $this->units($quantity - $used->get($lotId, 0)));
            }
        }
        $approvals = DB::table('execution_substitute_approvals')->where('tenant_id', $order->tenant_id)
            ->whereIn('id', $substituteReceipts->pluck('substitute_approval_id')->merge($components->pluck('substitute_approval_id'))->filter()->unique())
            ->get()->keyBy('id');
        $activeMaterials = Material::where('tenant_id', $order->tenant_id)->where('is_active', true)
            ->whereIn('id', $approvals->pluck('actual_material_id'))->pluck('id')->flip();
        $releaseByUnit = $cards->pluck('release_id', 'unit_id');
        $alternateUsed = $components->whereNotNull('substitute_approval_id')->groupBy(fn ($row) => Execution::json([
            $releaseByUnit->get($row->serial_unit_id), $row->substitute_approval_id, $row->material_lot_id,
        ]))->map->sum('quantity');
        foreach ($substituteReceipts as $receipt) {
            $approval = $approvals->get($receipt->substitute_approval_id);
            $lot = $lotInfo->get($receipt->material_lot_id);
            if (! $approval || ! $this->substitutes->active($approval) || ! $activeMaterials->has($approval->actual_material_id)
                || ! $lot || ! $lot['qualified'] || $lot['key'] !== $this->key($approval->actual_material_id, $approval->actual_revision)) {
                continue;
            }
            $lotKey = Execution::json([$receipt->release_id, $receipt->substitute_approval_id, $receipt->material_lot_id]);
            $pool = $this->pool($approval->primary_material_id, $approval->primary_revision, $receipt->release_id, $approval->step_no);
            $net = max(0, (float) $receipt->qty - (float) $alternateUsed->get($lotKey, 0));
            $available[$pool] = ($available[$pool] ?? 0) + $this->floorUnits($this->substitutes->project($approval, $net));
        }
        $installed = $components->whereNull('unbound_at')->groupBy('serial_unit_id');
        $inventory = compact('available', 'installed', 'lotInfo', 'serials', 'approvals');
        $inventory['units'] = $cards->pluck('unit_id', 'id');
        $inventory['releases'] = $cards->pluck('release_id', 'id');
        $inventory['current_release'] = $order->execution_release_id;
        $inventory['reservations'] = [];
        $inventory['reserved'] = [];
        $plans = DB::table('execution_releases')->whereIn('id', $cards->pluck('release_id')->unique())->pluck('plan', 'id')
            ->map(fn ($plan) => json_decode($plan, true, 512, JSON_THROW_ON_ERROR));
        $passes = DB::table('execution_passes')->whereIn('card_id', $cards->pluck('id'))->whereNull('invalidated_at')
            ->get(['card_id', 'step_no', 'cycle', 'started_at', 'finished_at'])->groupBy('card_id');
        foreach ($cards->whereNotIn('status', SerialUnit::TERMINAL_STATUSES) as $card) {
            $plan = $plans[$card->release_id];
            $records = $passes->get($card->id, collect());
            $done = $records->whereNotNull('finished_at')->pluck('step_no')->all();
            $first = array_column(Execution::readyAfter($plan, []), 'number');
            foreach (Execution::readyAfter($plan, $done) as $step) {
                $number = $step['number'];
                $progress = $this->progress($plan, $number, $card->unit_id, $inventory);
                $started = in_array($number, $first, true)
                    || $records->where('cycle', Execution::stepCycle($card, $number))->where('step_no', $number)->whereNotNull('started_at')->isNotEmpty()
                    || collect($progress)->contains(fn ($item) => $item['installed'] > 0);
                if (! $started) {
                    continue;
                }
                foreach ($progress as $item) {
                    $remaining = max(0, $this->units($item['required'] - $item['installed']));
                    $direct = $this->key($item['id'], $item['revision']);
                    $pool = $this->pool($item['id'], $item['revision'], $card->release_id, $number);
                    $substitute = min($remaining, $this->free($inventory, $pool, null));
                    $this->reserve($inventory, $card->id, $pool, $substitute);
                    $this->reserve($inventory, $card->id, $direct, $remaining - $substitute);
                }
            }
        }

        return $inventory;
    }

    public function shortages(array $plan, int $number, array $inventory, ?int $cardId = null): array
    {
        $missing = [];
        $unitId = $cardId === null ? null : $inventory['units']->get($cardId);
        foreach ($this->progress($plan, $number, $unitId, $inventory) as $item) {
            $key = $this->key($item['id'], $item['revision']);
            $release = $inventory['releases']->get($cardId) ?? $inventory['current_release'];
            $pool = $this->pool($item['id'], $item['revision'], $release, $number);
            $free = $this->free($inventory, $key, $cardId) + $this->free($inventory, $pool, $cardId);
            $short = $this->units($item['required'] - $item['installed']) - $free;
            if ($short > 0) {
                $missing[] = ['code' => $item['code'], 'revision' => $item['revision'], 'short' => $short / 10000];
            }
        }

        return $missing;
    }

    public function unreserved(WorkOrder $order, MaterialLot $lot, ?array $inventory = null): float
    {
        $inventory ??= $this->forOrder($order);
        $key = $this->key($lot->material_id, $this->handoff->revision($lot));

        return max(0, ($inventory['available'][$key] ?? 0) - ($inventory['reserved'][$key] ?? 0)) / 10000;
    }

    public function unreservedSubstitute(WorkOrder $order, object $transfer, float $lotBalance, ?array $inventory): float
    {
        $inventory ??= $this->forOrder($order);
        $approval = $inventory['approvals']->get($transfer->substitute_approval_id);
        if (! $approval) {
            return 0;
        }
        $pool = $this->pool($approval->primary_material_id, $approval->primary_revision, $transfer->release_id, $approval->step_no);
        if (! $this->substitutes->active($approval) || empty($inventory['reserved'][$pool])) {
            return $lotBalance;
        }
        $primaryFree = $this->free($inventory, $pool, null) / 10000;

        return $this->floorUnits($primaryFree * (float) $approval->actual_quantity / (float) $approval->primary_quantity) / 10000;
    }

    public function assertDraw(array $item, object $card, array $inventory, ?object $approval, float $equivalent): void
    {
        $pool = $approval
            ? $this->pool($item['id'], $item['revision'], $card->release_id, $item['step'])
            : $this->key($item['id'], $item['revision']);
        Execution::require($this->units($equivalent) <= $this->free($inventory, $pool, $card->id),
            '这批余量已占用于其他在制件，请核对本台使用的发料或替代记录。');
    }

    public function progress(array $plan, int $number, ?int $unitId, array $inventory, bool $includeIdentifiers = false): array
    {
        $bom = array_filter(Execution::directBom($plan), Execution::requiresMaterialBinding(...));
        $installed = $unitId === null ? collect() : $inventory['installed']->get($unitId, collect());
        $occurrences = array_count_values(array_column($bom, 'id'));
        $items = [];
        foreach (collect($bom)->where('step', $number) as $item) {
            $matches = $installed->filter(function ($part) use ($inventory, $item, $number, $occurrences) {
                $approval = $inventory['approvals']->get($part->substitute_approval_id);
                if ($approval) {
                    return (int) $approval->primary_material_id === (int) $item['id'] && $approval->primary_revision === $item['revision']
                        && (int) $approval->step_no === $number;
                }

                return (int) $part->material_id === (int) $item['id']
                    && ((int) $part->step_number === $number || ($part->step_number === null && $occurrences[$item['id']] === 1));
            });
            $valid = $matches->filter(fn ($part) => $this->matches($part, $item, $inventory));
            $quantity = $valid->sum(function ($part) use ($inventory) {
                $approval = $inventory['approvals']->get($part->substitute_approval_id);

                return $approval ? $this->substitutes->project($approval, (float) $part->quantity) : (float) $part->quantity;
            });
            $row = ['id' => $item['id'], 'code' => $item['code'], 'revision' => $item['revision'], 'required' => round((float) $item['qty'], 4),
                'installed' => round($quantity, 4), 'invalid' => $matches->count() - $valid->count()];
            if ($includeIdentifiers) {
                $row['bound_identifiers'] = $matches->map(fn ($part) => $part->material_lot_id
                    ? ($inventory['lotInfo']->get($part->material_lot_id)['identifier'] ?? null)
                    : $inventory['serials']->get($part->component_serial_unit_id)?->display_id)
                    ->filter(fn ($identifier) => $identifier !== null && $identifier !== '')->unique()->values()->all();
            }
            $items[] = $row;
        }

        return $items;
    }

    private function matches(object $part, array $item, array $inventory): bool
    {
        if ($part->material_lot_id) {
            $info = $inventory['lotInfo']->get($part->material_lot_id);
            $approval = $inventory['approvals']->get($part->substitute_approval_id);
            if ($approval) {
                return $info && $info['qualified'] && $part->actual_revision === $approval->actual_revision
                    && $info['key'] === $this->key($approval->actual_material_id, $approval->actual_revision);
            }

            return $info && $info['qualified'] && $info['key'] === $this->key($item['id'], $item['revision']);
        }
        $serial = $inventory['serials']->get($part->component_serial_unit_id);

        return $serial && ($serial->extra_data['revision'] ?? null) === $item['revision'];
    }

    private function qualified(MaterialLot $lot): bool
    {
        return in_array($lot->status, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true);
    }

    private function key(int $materialId, ?string $revision): string
    {
        return json_encode([$materialId, $revision], JSON_THROW_ON_ERROR);
    }

    private function pool(int $materialId, ?string $revision, int $release, int $step): string
    {
        return Execution::json([$materialId, $revision, $release, $step]);
    }

    private function free(array $inventory, string $key, ?int $cardId): int
    {
        return max(0, ($inventory['available'][$key] ?? 0) - ($inventory['reserved'][$key] ?? 0)
            + ($inventory['reservations'][$cardId][$key] ?? 0));
    }

    private function reserve(array &$inventory, int $cardId, string $key, int $quantity): void
    {
        $inventory['reservations'][$cardId][$key] = ($inventory['reservations'][$cardId][$key] ?? 0) + $quantity;
        $inventory['reserved'][$key] = ($inventory['reserved'][$key] ?? 0) + $quantity;
    }

    private function floorUnits(float $quantity): int
    {
        return (int) floor($quantity * 10000 + 0.0000001);
    }

    private function units(float $quantity): int
    {
        return (int) round($quantity * 10000);
    }
}
