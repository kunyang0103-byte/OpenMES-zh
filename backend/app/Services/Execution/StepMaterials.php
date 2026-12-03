<?php

namespace App\Services\Execution;

use App\Models\MaterialLot;
use App\Models\PurchaseReceipt;
use App\Models\SerialUnit;
use App\Models\WorkOrder;
use App\Services\Quality\MaterialLotStopService;
use Illuminate\Support\Facades\DB;

class StepMaterials
{
    public function __construct(private MaterialHandoffService $handoff) {}

    public function forOrder(WorkOrder $order): array
    {
        $cards = DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->where('c.work_order_id', $order->id)->get(['c.id', 'c.release_id', 'c.cycle', 'u.id as unit_id', 'u.status']);
        // Removed parts stay in the consumption ledger. A later scan needs a
        // fresh signed unit of material even if the part was already removed.
        $components = DB::table('serial_unit_components as b')->join('serial_units as u', 'u.id', '=', 'b.serial_unit_id')
            ->leftJoin('batch_steps as s', 's.id', '=', 'b.batch_step_id')->where('u.work_order_id', $order->id)
            ->get(['b.serial_unit_id', 'b.material_id', 'b.material_lot_id', 'b.component_serial_unit_id', 'b.quantity', 'b.unbound_at', 's.step_number']);
        $signed = $this->handoff->signedLots($order->id);
        $lots = MaterialLot::whereIn('id', $signed->keys()->merge($components->pluck('material_lot_id')->filter())->unique())
            ->get(['id', 'material_id', 'status', 'inspection_id', 'extra_data'])->keyBy('id');
        $revisions = PurchaseReceipt::whereIn('inspection_id', $lots->pluck('inspection_id')->filter()->unique())->pluck('material_revision', 'inspection_id');
        $stoppedLots = MaterialLotStopService::stoppedLots()->whereIn('l.material_lot_id', $lots->keys())->pluck('l.material_lot_id')->flip();
        $lotInfo = $lots->map(fn ($lot) => [
            'key' => $this->key($lot->material_id, $revisions->get($lot->inspection_id) ?? ($lot->extra_data['revision'] ?? null)),
            'qualified' => $this->qualified($lot) && ! $stoppedLots->has($lot->id),
        ]);
        $serials = SerialUnit::whereIn('id', $components->whereNull('material_lot_id')->pluck('component_serial_unit_id')->filter()->unique())
            ->get(['id', 'extra_data'])->keyBy('id');
        $used = $components->whereNotNull('material_lot_id')->groupBy('material_lot_id')->map->sum('quantity');
        $available = [];
        foreach ($signed as $lotId => $quantity) {
            $info = $lotInfo->get($lotId);
            if ($info && $info['qualified']) {
                $key = $info['key'];
                $available[$key] = ($available[$key] ?? 0) + max(0, $this->units($quantity - $used->get($lotId, 0)));
            }
        }
        $installed = $components->whereNull('unbound_at')->groupBy('serial_unit_id');
        $inventory = compact('available', 'installed', 'lotInfo', 'serials');
        $inventory['units'] = $cards->pluck('unit_id', 'id');
        $inventory['reservations'] = [];
        $inventory['reserved'] = [];
        $plans = DB::table('execution_releases')->whereIn('id', $cards->pluck('release_id')->unique())->pluck('plan', 'id')
            ->map(fn ($plan) => json_decode($plan, true, 512, JSON_THROW_ON_ERROR));
        $passes = DB::table('execution_passes')->whereIn('card_id', $cards->pluck('id'))->whereNull('invalidated_at')
            ->get(['card_id', 'step_no', 'cycle', 'started_at', 'finished_at'])->groupBy('card_id');
        foreach ($cards->whereNotIn('status', SerialUnit::TERMINAL_STATUSES) as $card) {
            $plan = $plans[$card->release_id];
            $records = $passes->get($card->id, collect());
            $done = $records->whereNotNull('finished_at')->pluck('step_no');
            $step = collect($plan['steps'])->first(fn ($candidate) => ! $done->contains($candidate['number']));
            if (! $step) {
                continue;
            }
            $number = $step['number'];
            $progress = $this->progress($plan, $number, $card->unit_id, $inventory);
            $started = $number === $plan['steps'][0]['number'] || $records->where('cycle', $card->cycle)->where('step_no', $number)->whereNotNull('started_at')->isNotEmpty()
                || collect($progress)->contains(fn ($item) => $item['installed'] > 0);
            if (! $started) {
                continue;
            }
            foreach ($progress as $item) {
                $remaining = max(0, $this->units($item['required'] - $item['installed']));
                $key = $this->key($item['id'], $item['revision']);
                $inventory['reservations'][$card->id][$key] = $remaining;
                $inventory['reserved'][$key] = ($inventory['reserved'][$key] ?? 0) + $remaining;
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
            $alreadyReserved = $inventory['reservations'][$cardId][$key] ?? 0;
            $free = max(0, ($inventory['available'][$key] ?? 0) - ($inventory['reserved'][$key] ?? 0) + $alreadyReserved);
            $short = $this->units($item['required'] - $item['installed']) - $free;
            if ($short > 0) {
                $missing[] = ['code' => $item['code'], 'revision' => $item['revision'], 'short' => $short / 1000];
            }
        }

        return $missing;
    }

    public function unreserved(WorkOrder $order, MaterialLot $lot, ?array $inventory = null): float
    {
        $inventory ??= $this->forOrder($order);
        $key = $this->key($lot->material_id, $this->handoff->revision($lot));

        return max(0, ($inventory['available'][$key] ?? 0) - ($inventory['reserved'][$key] ?? 0)) / 1000;
    }

    public function progress(array $plan, int $number, ?int $unitId, array $inventory): array
    {
        $bom = Execution::directBom($plan);
        $installed = $unitId === null ? collect() : $inventory['installed']->get($unitId, collect());
        $occurrences = array_count_values(array_column($bom, 'id'));
        $items = [];
        foreach (collect($bom)->where('step', $number) as $item) {
            $matches = $installed->where('material_id', $item['id'])->filter(fn ($part) => (int) $part->step_number === $number
                || ($part->step_number === null && $occurrences[$item['id']] === 1));
            $valid = $matches->filter(fn ($part) => $this->matches($part, $item, $inventory));
            $items[] = ['id' => $item['id'], 'code' => $item['code'], 'revision' => $item['revision'], 'required' => round((float) $item['qty'], 3),
                'installed' => round((float) $valid->sum('quantity'), 3), 'invalid' => $matches->count() - $valid->count()];
        }

        return $items;
    }

    private function matches(object $part, array $item, array $inventory): bool
    {
        if ($part->material_lot_id) {
            $info = $inventory['lotInfo']->get($part->material_lot_id);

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

    private function units(float $quantity): int
    {
        return (int) round($quantity * 1000);
    }
}
