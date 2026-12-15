<?php

namespace App\Services\Execution;

use App\Models\ExecutionBadPartCase;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\PurchaseReceipt;
use App\Models\SerialUnit;
use App\Models\WorkOrder;
use App\Services\Quality\MaterialLotStopService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StepMaterials
{
    public function __construct(private MaterialHandoffService $handoff, private SubstituteApprovals $substitutes) {}

    public function forOrder(WorkOrder $order): array
    {
        $cards = DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->where('c.work_order_id', $order->id)->orderBy('c.id')->get(['c.id', 'c.release_id', 'c.cycle', 'c.operation_cycles', 'c.pre_launched', 'u.id as unit_id', 'u.status'])
            ->keyBy('id');
        // Physical removals stay in the consumption ledger. Only undoing a
        // mistaken scan restores signed stock, for direct and substitute lots.
        $components = DB::table('serial_unit_components as b')->join('serial_units as u', 'u.id', '=', 'b.serial_unit_id')
            ->leftJoin('batch_steps as s', 's.id', '=', 'b.batch_step_id')->where('u.work_order_id', $order->id)
            ->get(['b.serial_unit_id', 'b.material_id', 'b.material_lot_id', 'b.component_serial_unit_id', 'b.identifier', 'b.quantity', 'b.unbound_at',
                'b.substitute_approval_id', 'b.actual_revision', 'b.restores_lot_quota', 's.step_number'])
            ->reject(fn ($row) => $row->unbound_at !== null && $row->restores_lot_quota);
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
        $serials = SerialUnit::whereIn('id', $components->pluck('component_serial_unit_id')->filter()->unique())
            ->get(['id', 'serial_no', 'psn', 'extra_data'])->keyBy('id');
        $used = $components->whereNull('substitute_approval_id')->whereNotNull('material_lot_id')->groupBy('material_lot_id')->map->sum('quantity');
        $available = $lotBalances = [];
        foreach ($signed as $lotId => $quantity) {
            $info = $lotInfo->get($lotId);
            if ($info && $info['qualified']) {
                $key = $info['key'];
                $lotBalances[$lotId] = max(0, $this->units($quantity - $used->get($lotId, 0)));
                $available[$key] = ($available[$key] ?? 0) + $lotBalances[$lotId];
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
            $lotBalances[$lotKey] = $this->floorUnits($this->substitutes->project($approval, $net));
            $available[$pool] = ($available[$pool] ?? 0) + $lotBalances[$lotKey];
        }
        $installed = $components->whereNull('unbound_at')->groupBy('serial_unit_id');
        $inventory = compact('available', 'installed', 'lotInfo', 'serials', 'approvals');
        // Cards at the same step share the lookup only within this order snapshot.
        $inventory['materialMeta'] = collect();
        $inventory['units'] = $cards->pluck('unit_id', 'id');
        $inventory['releases'] = $cards->pluck('release_id', 'id');
        $inventory['current_release'] = $order->execution_release_id;
        $inventory['reservations'] = [];
        $inventory['reserved'] = [];
        $inventory['emergency_reservations'] = [];
        $plans = DB::table('execution_releases')->whereIn('id', $cards->pluck('release_id')->unique())->pluck('plan', 'id')
            ->map(fn ($plan) => json_decode($plan, true, 512, JSON_THROW_ON_ERROR));
        $cardIds = $cards->keys();
        $passes = DB::table('execution_passes')->whereIn('card_id', $cardIds)->whereNull('invalidated_at')
            ->get(['card_id', 'step_no', 'cycle', 'started_at', 'finished_at'])->groupBy('card_id');
        $confirmedLabels = DB::table('execution_unit_labels')->whereIn('card_id', $cardIds)
            ->whereNotNull('confirmed_at')->pluck('card_id')->flip();
        $activeClaims = DB::table('execution_station_claims')->whereIn('card_id', $cardIds)
            ->whereNull('released_at')->whereNull('finished_at')->get(['card_id', 'step_no', 'cycle'])
            ->keyBy(fn ($row) => $row->card_id.':'.$row->step_no.':'.$row->cycle);
        $openCases = ExecutionBadPartCase::where('tenant_id', $order->tenant_id)->where('work_order_id', $order->id)
            ->whereNotIn('status', [ExecutionBadPartCase::CLOSED, ExecutionBadPartCase::CANCELLED])
            ->orderBy('id')->get(['id', 'status', 'card_id', 'step_no', 'material_id', 'material_revision']);
        $awaiting = $openCases->keyBy(fn ($case) => Execution::json([
            (int) $case->card_id, (int) $case->step_no, (int) $case->material_id, $case->material_revision,
        ]));
        // A blocked unit still owns its signed replacements, but never claims regular stock.
        $reissued = $openCases->where('status', ExecutionBadPartCase::REISSUED);
        if ($reissued->isNotEmpty()) {
            $receipts = $this->handoff->signedReplacements($order->id, $reissued->modelKeys())
                ->sortBy(fn ($row) => $row->substitute_approval_id === null)->groupBy('replacement_case_id');
            foreach ($reissued as $case) {
                $card = $cards->get($case->card_id);
                if (! $card || in_array($card->status, SerialUnit::TERMINAL_STATUSES, true)) {
                    continue;
                }
                $this->reserveReplacement($case, $card, $plans[$card->release_id], $receipts->get($case->id, collect()), $lotBalances, $inventory);
            }
        }
        foreach ($cards->whereNotIn('status', [...SerialUnit::TERMINAL_STATUSES, SerialUnit::STATUS_BLOCKED]) as $card) {
            $plan = $plans[$card->release_id];
            if (UnitLabelService::required($plan) && ! $confirmedLabels->has($card->id)) {
                continue;
            }
            $records = $passes->get($card->id, collect());
            $done = $records->whereNotNull('finished_at')->pluck('step_no')->all();
            $first = array_column(Execution::readyAfter($plan, []), 'number');
            foreach (Execution::readyAfter($plan, $done) as $step) {
                $number = $step['number'];
                $progress = $this->progress($plan, $number, $card->unit_id, $inventory);
                $cycle = Execution::stepCycle($card, $number);
                $hasStepActivity = $records->where('cycle', $cycle)->where('step_no', $number)->whereNotNull('started_at')->isNotEmpty()
                    || $activeClaims->has($card->id.':'.$number.':'.$cycle)
                    || collect($progress)->contains(fn ($item) => $item['installed'] > 0);
                $entryActive = in_array($number, $first, true) && ! (bool) $card->pre_launched;
                $started = $entryActive || $hasStepActivity;
                if (! $started) {
                    continue;
                }
                foreach ($progress as $item) {
                    if ($awaiting->has(Execution::json([(int) $card->id, (int) $number, (int) $item['id'], $item['revision']]))) {
                        continue;
                    }
                    $remaining = max(0, $this->units($item['required'] - $item['installed']));
                    $direct = $this->key($item['id'], $item['revision']);
                    $pool = $this->pool($item['id'], $item['revision'], $card->release_id, $number);
                    $substitute = min($remaining, $this->free($inventory, $pool, null));
                    $this->reserve($inventory, $card->id, $pool, $substitute);
                    $directAlloc = min($remaining - $substitute, $this->free($inventory, $direct, null));
                    if ($directAlloc > 0) {
                        $this->reserve($inventory, $card->id, $direct, $directAlloc);
                    }
                }
            }
        }

        return $inventory;
    }

    private function reserveReplacement(ExecutionBadPartCase $case, object $card, array $plan, Collection $receipts, array &$lotBalances, array &$inventory): void
    {
        $step = (int) $case->step_no;
        $item = collect($this->progress($plan, $step, $card->unit_id, $inventory))
            ->first(fn ($item) => (int) $item['id'] === (int) $case->material_id && $item['revision'] === $case->material_revision);
        if (! $item) {
            return;
        }
        $remaining = max(0, $this->units($item['required'] - $item['installed']));
        foreach ($receipts as $receipt) {
            if ($remaining === 0) {
                break;
            }
            if ($receipt->substitute_approval_id !== null) {
                $approval = $inventory['approvals']->get($receipt->substitute_approval_id);
                if (! $approval) {
                    continue;
                }
                $lotKey = Execution::json([$receipt->release_id, $receipt->substitute_approval_id, $receipt->material_lot_id]);
                $key = $this->pool($item['id'], $item['revision'], $card->release_id, $step);
                $signedUnits = $this->floorUnits($this->substitutes->project($approval, (float) $receipt->qty));
            } else {
                $lotKey = $receipt->material_lot_id;
                $key = $this->key($item['id'], $item['revision']);
                $signedUnits = $this->units($receipt->qty);
            }
            // An unavailable or already consumed lot cannot reserve another lot in the same pool.
            $alloc = min($remaining, $signedUnits, $lotBalances[$lotKey] ?? 0, $this->free($inventory, $key, null));
            if ($alloc > 0) {
                $this->reserve($inventory, $card->id, $key, $alloc);
                $inventory['emergency_reservations'][$case->id][$key] = ($inventory['emergency_reservations'][$case->id][$key] ?? 0) + $alloc;
                $lotBalances[$lotKey] -= $alloc;
                $remaining -= $alloc;
            }
        }
    }

    /** Decide whether another scan fits before treating a full line as an API replay. */
    public function wouldExceedBom(SerialUnit $unit, array $plan, int $step, MaterialLot $lot, ?int $approvalId, float $quantity): bool
    {
        $inventory = $this->forOrder($unit->workOrder);
        $approval = $inventory['approvals']->get($approvalId);
        $materialId = $approval->primary_material_id ?? $lot->material_id;
        $revision = $approval ? $approval->primary_revision : $this->handoff->revision($lot);
        $equivalent = $approval ? $this->substitutes->equivalent($approval, $quantity) : $quantity;
        foreach ($this->progress($plan, $step, $unit->id, $inventory) as $item) {
            if ((int) $item['id'] === (int) $materialId && $item['revision'] === $revision) {
                return round($item['installed'] + $equivalent, 4) > $item['required'];
            }
        }

        return false;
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

    public function unreserved(WorkOrder $order, MaterialLot $lot, ?array $inventory = null, ?int $ignoreCaseId = null): float
    {
        $inventory ??= $this->forOrder($order);
        $key = $this->key($lot->material_id, $this->handoff->revision($lot));
        $reserved = max(0, ($inventory['reserved'][$key] ?? 0) - ($inventory['emergency_reservations'][$ignoreCaseId][$key] ?? 0));

        return max(0, ($inventory['available'][$key] ?? 0) - $reserved) / 10000.0;
    }

    public function unreservedSubstitute(WorkOrder $order, object $row, float $lotBalance, ?array $inventory = null): float
    {
        $inventory ??= $this->forOrder($order);
        $approval = $inventory['approvals']->get($row->substitute_approval_id);
        if (! $approval) {
            return 0;
        }
        $pool = $this->pool($approval->primary_material_id, $approval->primary_revision, $row->release_id, $approval->step_no);
        $caseId = (int) ($row->replacement_case_id ?? 0);
        $reserved = max(0, ($inventory['reserved'][$pool] ?? 0) - ($inventory['emergency_reservations'][$caseId][$pool] ?? 0));
        if (! $this->substitutes->active($approval) || $reserved === 0) {
            return $lotBalance;
        }
        $primaryFree = max(0, ($inventory['available'][$pool] ?? 0) - $reserved) / 10000.0;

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
        $stepBom = collect($bom)->where('step', $number);
        $ids = $stepBom->pluck('id')->unique();
        $materialMeta = $stepBom->isEmpty() ? collect() : ($inventory['materialMeta'] ?? collect())->getOrPut(
            $ids->implode(','), fn () => Material::withTrashed()->whereIn('id', $ids)->get(['id', 'name', 'tracking_type'])->keyBy('id')
        );
        $items = [];
        foreach ($stepBom as $item) {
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
            $material = $materialMeta->get($item['id']);
            $row = ['id' => $item['id'], 'code' => $item['code'], 'name' => $material?->name, 'tracking_type' => $material?->tracking_type,
                'revision' => $item['revision'], 'required' => round((float) $item['qty'], 4),
                'installed' => round($quantity, 4), 'invalid' => $matches->count() - $valid->count()];
            if ($includeIdentifiers) {
                $row['bound_identifiers'] = $matches->map(fn ($part) => $part->component_serial_unit_id
                    ? ($inventory['serials']->get($part->component_serial_unit_id)?->display_id ?? $part->identifier)
                    : ($inventory['lotInfo']->get($part->material_lot_id)['identifier'] ?? null))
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
