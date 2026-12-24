<?php

namespace App\Services\Execution;

use App\Models\ExecutionBadPartCase;
use App\Models\ExecutionMaterialVoucher;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\PurchaseReceipt;
use App\Models\SerialUnit;
use App\Models\StockDocument;
use App\Models\WorkOrder;
use App\Services\Quality\MaterialLotStopService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StepMaterials
{
    public function __construct(private MaterialHandoffService $handoff, private SubstituteApprovals $substitutes) {}

    public static function stepRequiresMaterials(array $plan, int $stepNo): bool
    {
        foreach (Execution::directBom($plan) as $item) {
            if ((int) ($item['step'] ?? 0) === $stepNo && Execution::requiresMaterialBinding($item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Targeted O(1) inventory snapshot for a single unit's material progress checks
     * (completionBlockers, traveler, verifyFinalAssembly, wouldExceedBom) without
     * scanning all cards/passes/claims across the entire work order (R-03).
     */
    public function forUnit(WorkOrder $order, SerialUnit $unit): array
    {
        $card = DB::table('execution_cards as c')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->where('c.serial_unit_id', $unit->id)
            ->where('c.work_order_id', $order->id)
            ->where('u.tenant_id', $order->tenant_id)
            ->first(['c.id', 'c.release_id', 'c.cycle', 'c.operation_cycles', 'c.pre_launched', 'u.id as unit_id', 'u.status']);

        $active = DB::table('serial_unit_components as b')
            ->leftJoin('batch_steps as s', 's.id', '=', 'b.batch_step_id')
            ->where('b.serial_unit_id', $unit->id)
            ->whereNull('b.unbound_at')
            ->get([
                'b.serial_unit_id', 'b.material_id', 'b.material_lot_id', 'b.component_serial_unit_id',
                'b.identifier', 'b.quantity', 'b.unbound_at', 'b.substitute_approval_id',
                'b.actual_revision', 'b.restores_lot_quota', 's.step_number',
            ]);

        $lotIds = $active->pluck('material_lot_id')->filter()->unique()->values();
        $lots = $lotIds->isEmpty()
            ? collect()
            : MaterialLot::where('tenant_id', $order->tenant_id)
                ->whereIn('id', $lotIds)
                ->get(['id', 'material_id', 'status', 'inspection_id', 'extra_data', 'lot_number', 'expiry_date'])
                ->keyBy('id');

        $revisions = $lots->isEmpty() ? collect() : $this->lotRevisions($order, $lots);
        $stoppedLots = $lots->isEmpty()
            ? collect()
            : MaterialLotStopService::stoppedLots()->whereIn('l.material_lot_id', $lots->keys())->pluck('l.material_lot_id')->flip();
        $lotInfo = $lots->map(fn ($lot) => [
            'key' => $this->key($lot->material_id, $revisions->get($lot->inspection_id) ?? ($lot->extra_data['revision'] ?? null)),
            'qualified' => $this->qualified($lot) && ! $stoppedLots->has($lot->id),
            'semi_finished' => ($lot->extra_data['source'] ?? null) === SemiFinishedStockService::SOURCE,
            'expired' => $lot->isExpired(),
            'identifier' => $lot->lot_number,
        ]);

        $serialIds = $active->pluck('component_serial_unit_id')->filter()->unique()->values();
        $serials = $serialIds->isEmpty()
            ? collect()
            : SerialUnit::whereIn('id', $serialIds)->get(['id', 'serial_no', 'psn', 'extra_data'])->keyBy('id');

        $approvalIds = $active->pluck('substitute_approval_id')->filter()->unique()->values();
        $approvals = $approvalIds->isEmpty()
            ? collect()
            : DB::table('execution_substitute_approvals')
                ->where('tenant_id', $order->tenant_id)
                ->whereIn('id', $approvalIds)
                ->get()
                ->keyBy('id');

        $semiFinishedIds = $active->filter(fn ($part) => $lotInfo->get($part->material_lot_id)['semi_finished'] ?? false)
            ->pluck('component_serial_unit_id')->filter()->unique();
        $releasedSemiFinishedLots = $semiFinishedIds->isEmpty()
            ? collect()
            : LotSerialRegistry::releasedSemiFinishedLots($order->tenant_id, $semiFinishedIds);

        $cardIds = $card ? [$card->id] : [];
        $shortagesService = app(UnitShortageService::class);

        return [
            'available' => [],
            'installed' => $active->isEmpty() ? collect() : collect([$unit->id => $active]),
            'lotInfo' => $lotInfo,
            'serials' => $serials,
            'approvals' => $approvals,
            'releasedSemiFinishedLots' => $releasedSemiFinishedLots,
            'materialMeta' => collect(),
            'cards' => $card ? collect([$unit->id => $card]) : collect(),
            'pending_shortages' => $cardIds === [] ? [] : $shortagesService->pendingQtyMapForCards($cardIds),
            'shortages' => $cardIds === [] ? [] : $shortagesService->openQtyMapForCards($cardIds),
            'units' => $card ? collect([$card->id => $unit->id]) : collect(),
            'releases' => $card ? collect([$card->id => $card->release_id]) : collect(),
            'current_release' => $order->execution_release_id,
            'reservations' => [],
            'reserved' => [],
            'emergency_reservations' => [],
            'plans' => collect(),
        ];
    }

    public function forOrder(WorkOrder $order, bool $reserveActive = true): array
    {
        $cards = DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->where('c.work_order_id', $order->id)->where('u.tenant_id', $order->tenant_id)
            ->orderBy('c.id')->get(['c.id', 'c.release_id', 'c.cycle', 'c.operation_cycles', 'c.pre_launched', 'u.id as unit_id', 'u.status'])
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
        $lots = MaterialLot::where('tenant_id', $order->tenant_id)
            ->whereIn('id', $signed->keys()->merge($substituteReceipts->pluck('material_lot_id'))->merge($components->pluck('material_lot_id')->filter())->unique())
            ->get(['id', 'material_id', 'status', 'inspection_id', 'extra_data', 'lot_number', 'expiry_date'])->keyBy('id');
        $revisions = $this->lotRevisions($order, $lots);
        $stoppedLots = MaterialLotStopService::stoppedLots()->whereIn('l.material_lot_id', $lots->keys())->pluck('l.material_lot_id')->flip();
        $lotInfo = $lots->map(fn ($lot) => [
            'key' => $this->key($lot->material_id, $revisions->get($lot->inspection_id) ?? ($lot->extra_data['revision'] ?? null)),
            'qualified' => $this->qualified($lot) && ! $stoppedLots->has($lot->id),
            'semi_finished' => ($lot->extra_data['source'] ?? null) === SemiFinishedStockService::SOURCE,
            'expired' => $lot->isExpired(),
            'identifier' => $lot->lot_number,
        ]);
        $serials = SerialUnit::whereIn('id', $components->pluck('component_serial_unit_id')->filter()->unique())
            ->get(['id', 'serial_no', 'psn', 'extra_data'])->keyBy('id');
        $used = $components->whereNull('substitute_approval_id')->whereNotNull('material_lot_id')->groupBy('material_lot_id')->map->sum('quantity');
        foreach ($this->handoff->quarantinedLots($order->id, $signed->keys()->all()) as $lotId => $quantity) {
            $used[$lotId] = $used->get($lotId, 0) + $quantity;
        }
        $available = $lotBalances = [];
        foreach ($signed as $lotId => $quantity) {
            $info = $lotInfo->get($lotId);
            if ($info && $info['qualified'] && ! $info['expired']) {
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
                || ! $lot || ! $lot['qualified'] || $lot['expired'] || $lot['key'] !== $this->key($approval->actual_material_id, $approval->actual_revision)) {
                continue;
            }
            $lotKey = Execution::json([$receipt->release_id, $receipt->substitute_approval_id, $receipt->material_lot_id]);
            $pool = $this->pool($approval->primary_material_id, $approval->primary_revision, $receipt->release_id, $approval->step_no);
            $net = max(0, (float) $receipt->qty - (float) $alternateUsed->get($lotKey, 0));
            $lotBalances[$lotKey] = $this->floorUnits($this->substitutes->project($approval, $net));
            $available[$pool] = ($available[$pool] ?? 0) + $lotBalances[$lotKey];
        }
        $active = $components->whereNull('unbound_at');
        $installed = $active->groupBy('serial_unit_id');
        $semiFinishedIds = $active->filter(fn ($part) => $lotInfo->get($part->material_lot_id)['semi_finished'] ?? false)
            ->pluck('component_serial_unit_id')->filter()->unique();
        $releasedSemiFinishedLots = LotSerialRegistry::releasedSemiFinishedLots($order->tenant_id, $semiFinishedIds);
        $inventory = compact('available', 'installed', 'lotInfo', 'serials', 'approvals', 'releasedSemiFinishedLots');
        // Cards at the same step share the lookup only within this order snapshot.
        $inventory['materialMeta'] = collect();
        $inventory['cards'] = $cards->keyBy('unit_id');
        $inventory['pending_shortages'] = app(UnitShortageService::class)->pendingQtyMapForCards($cards->keys()->all());
        $inventory['shortages'] = app(UnitShortageService::class)->openQtyMapForCards($cards->keys()->all());
        $inventory['units'] = $cards->pluck('unit_id', 'id');
        $inventory['releases'] = $cards->pluck('release_id', 'id');
        $inventory['current_release'] = $order->execution_release_id;
        $inventory['reservations'] = [];
        $inventory['reserved'] = [];
        $inventory['emergency_reservations'] = [];
        $plans = DB::table('execution_releases')->whereIn('id', $cards->pluck('release_id')->unique())->pluck('plan', 'id')
            ->map(fn ($plan) => json_decode($plan, true, 512, JSON_THROW_ON_ERROR));
        $inventory['plans'] = $plans;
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
        // A locked shortage can use signed stock ahead of ordinary work in progress.
        // Dedicated replacement receipts remain reserved for their bad-part cases.
        if (! $reserveActive) {
            return $inventory;
        }
        $firstByRelease = [];
        $bomStepsByRelease = [];
        foreach ($plans as $releaseId => $plan) {
            $firstByRelease[$releaseId] = array_flip(array_column(Execution::readyAfter($plan, []), 'number'));
            $stepsWithBom = [];
            foreach (Execution::directBom($plan) as $bomItem) {
                if (Execution::requiresMaterialBinding($bomItem)) {
                    $stepsWithBom[(int) $bomItem['step']] = true;
                }
            }
            $bomStepsByRelease[$releaseId] = $stepsWithBom;
        }

        foreach ($cards->whereNotIn('status', [...SerialUnit::TERMINAL_STATUSES, SerialUnit::STATUS_BLOCKED]) as $card) {
            $plan = $plans[$card->release_id];
            if ($bomStepsByRelease[$card->release_id] === []) {
                continue;
            }
            if (UnitLabelService::required($plan) && ! $confirmedLabels->has($card->id)) {
                continue;
            }
            $records = $passes->get($card->id, collect());
            $done = $records->whereNotNull('finished_at')->pluck('step_no')->all();
            $firstMap = $firstByRelease[$card->release_id];
            $hasInstalled = $inventory['installed']->has($card->unit_id);
            foreach (Execution::readyAfter($plan, $done) as $step) {
                $number = $step['number'];
                if (! isset($bomStepsByRelease[$card->release_id][$number])) {
                    continue;
                }
                $cycle = Execution::stepCycle($card, $number);
                $entryActive = isset($firstMap[$number]) && ! (bool) $card->pre_launched;
                $startedFast = $entryActive
                    || $activeClaims->has($card->id.':'.$number.':'.$cycle)
                    || $records->where('cycle', $cycle)->where('step_no', $number)->whereNotNull('started_at')->isNotEmpty();
                if (! $startedFast && ! $hasInstalled) {
                    continue;
                }
                $progress = $this->progress($plan, $number, $card->unit_id, $inventory);
                $started = $startedFast || collect($progress)->contains(fn ($item) => $item['installed'] > 0);
                if (! $started) {
                    continue;
                }
                foreach ($progress as $item) {
                    if ($awaiting->has(Execution::json([(int) $card->id, (int) $number, (int) $item['id'], $item['revision']]))) {
                        continue;
                    }
                    $remaining = $this->needed($item);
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
        // A signed emergency replacement belongs to this case even after a waiver.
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
        if (! self::stepRequiresMaterials($plan, $step)) {
            return false;
        }
        $inventory = $this->forUnit($unit->workOrder, $unit);
        $approval = $approvalId === null
            ? null
            : ($inventory['approvals']->get($approvalId)
                ?? DB::table('execution_substitute_approvals')->where('tenant_id', $unit->tenant_id)->find($approvalId));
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
            $short = $this->needed($item) - $free;
            if ($short > 0) {
                $missing[] = [
                    'code' => $item['code'], 'revision' => $item['revision'], 'short' => $short / 10000,
                    'authorized_short_qty' => $item['authorized_short_qty'], 'open_shortages' => $item['open_shortages'], 'pending_shortages' => $item['pending_shortages'],
                ];
            }
        }

        return $missing;
    }

    private function needed(array $item): int
    {
        return max(0, $this->units($item['required'] - $item['installed'] - $item['authorized_short_qty']));
    }

    private function lotRevisions(WorkOrder $order, Collection $lots): Collection
    {
        return PurchaseReceipt::where('tenant_id', $order->tenant_id)
            ->whereIn('inspection_id', $lots->pluck('inspection_id')->filter()->unique())->pluck('material_revision', 'inspection_id');
    }

    public function diagnoseOrderReadiness(WorkOrder $order): array
    {
        Execution::require((bool) $order->execution_release_id, '工单尚未下达，无法核对锁定 BOM 的齐套情况。');

        $diagnosis = $this->diagnoseStepShortages($order, Execution::plan($order->execution_release_id), null);
        $groups = [];
        foreach ($diagnosis['items'] as $item) {
            $key = $item['step_no'].':'.$item['release_id'];
            $groups[$key] ??= ['step_no' => $item['step_no'], 'step_name' => $item['step_name'], 'step_stage' => $item['step_stage'],
                'release_id' => $item['release_id'], 'ready_count' => 0, 'shortage_count' => 0, 'items' => []];
            $groups[$key][$item['status'] === 'ready' ? 'ready_count' : 'shortage_count']++;
            $groups[$key]['items'][] = $item;
        }
        $diagnosis['steps'] = collect($groups)->sortBy('step_no')->values()->all();

        return $diagnosis;
    }

    /** A step is for one unit or the next launch. A null step covers the full order. */
    public function diagnoseStepShortages(WorkOrder $order, array $plan, ?array $step, ?SerialUnit $unit = null): array
    {
        $inventory = $this->forOrder($order);
        $card = $unit ? $inventory['cards']->get($unit->id) : null;
        abort_if($unit && (! $card || $unit->tenant_id !== $order->tenant_id || $unit->work_order_id !== $order->id), 404);
        $consumables = [];
        if ($step !== null) {
            $releaseId = $card?->release_id ?? $order->execution_release_id;
            $lines = $this->progress($plan, $step['number'], $unit?->id, $inventory);
            $frozen = $inventory['plans']->get($releaseId, $plan);
            $meta = collect($frozen['steps'])->firstWhere('number', $step['number']);
            $lines = array_map(fn ($item) => $item + ['step_no' => $step['number'], 'release_id' => $releaseId,
                'step_name' => $meta['name'] ?? null, 'step_stage' => $meta['stage'] ?? null], $lines);
        } else {
            [$lines, $consumables] = $this->orderDemand($order, $plan, $inventory);
        }
        [$unsigned, $warehouse, $pending] = $lines ? $this->incomingStock($order, $lines) : [[], [], 0];
        $signed = $inventory['available'];
        if ($step !== null) {
            foreach ($signed as $key => $balance) {
                $signed[$key] = $this->free($inventory, $key, $card?->id);
            }
        }
        $items = [];
        foreach ($lines as $line) {
            $key = $this->key($line['id'], $line['revision']);
            $pool = $this->pool($line['id'], $line['revision'], $line['release_id'], $line['step_no']);
            $required = $this->needed($line);
            $available = $this->drawForDiagnosis($signed, $key, $pool, $required);
            $short = max(0, $required - $available);
            $issued = $this->drawForDiagnosis($unsigned, $key, $pool, $short);
            $toIssue = max(0, $short - $issued);
            $onHand = $this->drawForDiagnosis($warehouse, $key, $pool, $toIssue);
            $items[] = [
                'step_no' => $line['step_no'], 'release_id' => $line['release_id'],
                'step_name' => $line['step_name'], 'step_stage' => $line['step_stage'],
                'issue_step_no' => $line['issue_step_no'] ?? null, 'issue_step_name' => $line['issue_step_name'] ?? null,
                'material_id' => $line['id'], 'material_code' => $line['code'], 'material_name' => $line['name'],
                'material_revision' => $line['revision'], 'tracking_type' => $line['tracking_type'],
                'capture_mode' => $line['capture_mode'] ?? $line['tracking_type'],
                'material_tracking_type' => $line['material_tracking_type'],
                'required_qty' => $line['required'], 'installed_qty' => $line['installed'],
                'authorized_short_qty' => $line['authorized_short_qty'], 'signed_available_qty' => $available / 10000.0,
                'issued_unsigned_qty' => $issued / 10000.0, 'warehouse_available_qty' => $onHand / 10000.0,
                'shortage_qty' => $short / 10000.0, 'warehouse_short_qty' => max(0, $toIssue - $onHand) / 10000.0,
                'status' => match (true) {
                    $short === 0 => 'ready',
                    $toIssue === 0 => 'awaiting_line_sign',
                    $toIssue <= $onHand => 'awaiting_warehouse_issue',
                    default => 'warehouse_shortage',
                },
            ];
        }

        $result = ['has_pending_sign' => $pending > 0, 'pending_sign_count' => $pending, 'items' => $items];
        if ($step === null) {
            $result['consumables'] = $this->consumableReadiness($order, $consumables);
        }

        return $result;
    }

    // Repeated material/version lines share direct stock. Use step-specific substitutes
    // first, then carry only unallocated direct stock forward to the next line.
    private function drawForDiagnosis(array &$balances, string $key, string $pool, int $required): int
    {
        $direct = $balances[$key] ?? 0;
        $alternate = $balances[$pool] ?? 0;
        $balances[$key] = max(0, $direct - max(0, $required - $alternate));

        return $direct + $alternate;
    }

    private function orderDemand(WorkOrder $order, array $plan, array $inventory): array
    {
        $cards = $inventory['cards']->where('status', '!=', SerialUnit::STATUS_SCRAPPED)->groupBy('release_id');
        $unlaunched = app(WorkOrderPlanService::class)->launchCapacity($order);
        $plans = $inventory['plans']->put($order->execution_release_id, $plan);
        $lines = $consumables = [];
        foreach ($plans as $releaseId => $frozen) {
            $members = $cards->get($releaseId, collect());
            $count = $members->count() + ($releaseId === (int) $order->execution_release_id ? $unlaunched : 0);
            if ($count === 0) {
                continue;
            }
            $metadata = collect($frozen['steps'])->keyBy('number');
            $bom = collect(Execution::directBom($frozen));
            foreach ($bom->where('supply_mode', 'factory_consumable')->where('qty', '>', 0) as $item) {
                $number = $item['step'];
                $issueStepNo = isset($item['issue_step']) && (int) $item['issue_step'] !== (int) $number ? (int) $item['issue_step'] : null;
                $pool = $this->pool($item['id'], $item['revision'], $releaseId, $number);
                $consumables[$pool] ??= ['release_id' => $releaseId, 'step_no' => $number,
                    'step_name' => $metadata[$number]['name'] ?? null, 'step_stage' => $metadata[$number]['stage'] ?? null,
                    'issue_step_no' => $issueStepNo, 'issue_step_name' => $issueStepNo === null ? null : ($metadata[$issueStepNo]['name'] ?? null),
                    'material_id' => $item['id'], 'material_code' => $item['code'], 'material_revision' => $item['revision'],
                    'supply_mode' => 'factory_consumable', 'required_qty' => 0];
                $consumables[$pool]['required_qty'] = round($consumables[$pool]['required_qty'] + round($item['qty'] * $count, 4), 4);
            }
            $steps = $bom->filter(Execution::requiresMaterialBinding(...))->pluck('step')->unique();
            foreach ($steps as $number) {
                foreach ($this->progress($frozen, $number, null, $inventory) as $item) {
                    $pool = $this->pool($item['id'], $item['revision'], $releaseId, $number);
                    $lines[$pool] = [...$item, 'step_no' => $number, 'step_name' => $metadata[$number]['name'] ?? null,
                        'step_stage' => $metadata[$number]['stage'] ?? null, 'release_id' => $releaseId, 'required' => round($item['required'] * $count, 4)];
                }
                foreach ($members as $card) {
                    if (! $inventory['installed']->has($card->unit_id) && ! isset($inventory['shortages'][$card->id])) {
                        continue;
                    }
                    foreach ($this->progress($frozen, $number, $card->unit_id, $inventory) as $item) {
                        $pool = $this->pool($item['id'], $item['revision'], $releaseId, $number);
                        foreach (['installed', 'authorized_short_qty'] as $field) {
                            $lines[$pool][$field] = round($lines[$pool][$field] + $item[$field], 4);
                        }
                    }
                }
            }
        }

        return [$lines, $consumables];
    }

    private function consumableReadiness(WorkOrder $order, array $demand): array
    {
        if (! $demand) {
            return [];
        }
        $ids = array_unique(array_column($demand, 'material_id'));
        $names = Material::withTrashed()->where('tenant_id', $order->tenant_id)->whereIn('id', $ids)->pluck('name', 'id');
        $stock = app(MaterialPrepListService::class)->availableStock($order->tenant_id, $ids);
        $transfers = DB::table('execution_transfers as t')
            ->join('execution_material_voucher_lines as l', 'l.id', '=', 't.voucher_line_id')
            ->join('execution_material_vouchers as v', 'v.id', '=', 'l.voucher_id')
            ->join('stock_documents as d', 'd.id', '=', 't.stock_document_id')
            ->where('d.tenant_id', $order->tenant_id)->where('d.status', StockDocument::STATUS_POSTED)->whereNull('d.deleted_at')
            ->where('t.work_order_id', $order->id)->where('v.work_order_id', $order->id)
            ->where('v.tenant_id', $order->tenant_id)->where('l.tenant_id', $order->tenant_id)
            ->where('l.is_consumable', true)->whereNotNull('l.step_no')->whereNull('v.deleted_at')->whereNull('l.deleted_at')
            ->where('v.status', '!=', ExecutionMaterialVoucher::CANCELLED)
            ->get(['t.release_id', 't.quantity', 't.signed_at', 't.received_qty', 't.supplemented_qty', 't.returned_qty',
                't.written_off_qty', 'l.material_id', 'l.material_revision', 'l.step_no']);
        $issued = $signed = [];
        foreach ($transfers as $transfer) {
            $pool = $this->pool($transfer->material_id, $transfer->material_revision, $transfer->release_id, $transfer->step_no);
            $qty = $this->handoff->transferDecimilliunits($transfer);
            $issued[$pool] = ($issued[$pool] ?? 0) + $qty['issued'] - $qty['written_off'] - $qty['returned'];
            $signed[$pool] = ($signed[$pool] ?? 0) + $qty['net_received'];
        }
        $items = $balances = [];
        foreach ($demand as $pool => $row) {
            $key = Execution::json([$row['material_id'], $row['material_revision']]);
            $available = $balances[$key] ??= isset($stock[$key]) ? $this->units($stock[$key]['total']->toFloat()) : 0;
            $required = $this->units($row['required_qty']);
            $sent = $issued[$pool] ?? 0;
            $received = $signed[$pool] ?? 0;
            $toIssue = max(0, $required - $sent);
            $balances[$key] = max(0, $available - $toIssue);
            $items[] = [...$row, 'material_name' => $names->get($row['material_id']),
                'issued_qty' => $sent / 10000, 'signed_qty' => $received / 10000, 'warehouse_available_qty' => $available / 10000,
                'shortage_qty' => max(0, $required - $received) / 10000, 'warehouse_short_qty' => max(0, $toIssue - $available) / 10000,
                'status' => match (true) {
                    $received >= $required => 'ready',
                    $toIssue === 0 => 'awaiting_line_sign',
                    $toIssue <= $available => 'awaiting_warehouse_issue',
                    default => 'warehouse_shortage',
                }];
        }

        return $items;
    }

    private function incomingStock(WorkOrder $order, array $lines): array
    {
        $transfers = DB::table('execution_transfers as t')->join('stock_documents as d', 'd.id', '=', 't.stock_document_id')
            ->leftJoin('execution_material_voucher_lines as vl', 'vl.id', '=', 't.voucher_line_id')
            ->leftJoin('execution_material_vouchers as v', 'v.id', '=', 'vl.voucher_id')
            ->where('t.work_order_id', $order->id)->whereNull('t.signed_at')
            ->where('d.tenant_id', $order->tenant_id)->where('d.status', StockDocument::STATUS_POSTED)->whereNull('d.deleted_at')
            ->where(fn ($q) => $q->whereNull('t.voucher_line_id')->orWhere(fn ($voucher) => $voucher
                ->where('v.work_order_id', $order->id)->where('v.tenant_id', $order->tenant_id)->where('vl.tenant_id', $order->tenant_id)
                ->whereNull('v.deleted_at')->whereNull('vl.deleted_at')->where('vl.is_consumable', false)->where('vl.requires_line_sign', true)
                ->whereNotIn('v.status', [ExecutionMaterialVoucher::CLOSED, ExecutionMaterialVoucher::CANCELLED])))
            ->get(['t.material_lot_id', 't.release_id', 't.substitute_approval_id', 't.actual_revision', 't.quantity', 't.written_off_qty', 't.returned_qty']);
        $lots = MaterialLot::where('tenant_id', $order->tenant_id)
            ->whereNotIn('material_lots.id', MaterialLotStopService::stoppedLots())
            ->whereIn('status', [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED])
            ->where(fn ($q) => $q->whereIn('id', $transfers->pluck('material_lot_id'))
                ->orWhere(fn ($onHand) => $onHand->whereIn('material_id', array_unique(array_column($lines, 'id')))
                    ->where('status', MaterialLot::STATUS_RELEASED)->where('quantity_available', '>', 0)))
            ->get(['id', 'material_id', 'status', 'quantity_available', 'expiry_date', 'inspection_id', 'extra_data'])
            ->reject(fn ($lot) => $lot->isExpired())->keyBy('id');
        $revisions = $this->lotRevisions($order, $lots);
        $keys = [];
        $warehouse = [];
        foreach ($lots as $lot) {
            $key = $this->key($lot->material_id, $revisions->get($lot->inspection_id) ?? ($lot->extra_data['revision'] ?? null));
            $keys[$lot->id] = $key;
            if ($lot->status === MaterialLot::STATUS_RELEASED && $lot->quantity_available > 0) {
                $warehouse[$key] = ($warehouse[$key] ?? 0) + $this->units($lot->quantity_available);
            }
        }
        $approvals = DB::table('execution_substitute_approvals')->where('tenant_id', $order->tenant_id)
            ->whereIn('id', $transfers->pluck('substitute_approval_id')->filter()->unique())
            ->whereIn('actual_material_id', Material::where('tenant_id', $order->tenant_id)->where('is_active', true)->select('id'))
            ->get()->keyBy('id');
        $wanted = [];
        foreach ($lines as $line) {
            $wanted[$this->key($line['id'], $line['revision'])] = true;
            $wanted[$this->pool($line['id'], $line['revision'], $line['release_id'], $line['step_no'])] = true;
        }
        $unsigned = [];
        $pending = 0;
        foreach ($transfers as $transfer) {
            $key = $keys[$transfer->material_lot_id] ?? null;
            $quantity = (float) $transfer->quantity - $transfer->written_off_qty - $transfer->returned_qty;
            if ($key === null || $quantity <= 0) {
                continue;
            }
            if ($transfer->substitute_approval_id !== null) {
                $approval = $approvals->get($transfer->substitute_approval_id);
                if (! $approval || ! $this->substitutes->active($approval) || $transfer->actual_revision !== $approval->actual_revision
                    || $key !== $this->key($approval->actual_material_id, $approval->actual_revision)) {
                    continue;
                }
                $key = $this->pool($approval->primary_material_id, $approval->primary_revision, $transfer->release_id, $approval->step_no);
                $quantity = $this->substitutes->project($approval, $quantity);
            }
            if (isset($wanted[$key])) {
                $pending++;
                $unsigned[$key] = ($unsigned[$key] ?? 0) + $this->floorUnits($quantity);
            }
        }

        return [$unsigned, $warehouse, $pending];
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
        $card = $unitId === null ? null : ($inventory['cards'][$unitId] ?? null);
        $cycle = $card ? Execution::stepCycle($card, $number) : null;
        $occurrences = array_count_values(array_column($bom, 'id'));
        $stepBom = collect($bom)->where('step', $number);
        $stepsByNumber = collect($plan['steps'] ?? [])->keyBy('number');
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
            $materialTracking = Execution::lineTrackingType($item, $material?->tracking_type);
            $capture = Execution::captureMode($item, $material?->tracking_type);
            $key = Execution::json([$cycle, $number, $item['id'], $item['revision']]);
            $shortage = $card ? ($inventory['shortages'][$card->id][$key] ?? null) : null;
            $issueStepNo = isset($item['issue_step']) && (int) $item['issue_step'] !== $number ? (int) $item['issue_step'] : null;
            $row = ['id' => $item['id'], 'code' => $item['code'], 'name' => $material?->name,
                'tracking_type' => $capture, 'capture_mode' => $capture, 'material_tracking_type' => $materialTracking,
                'revision' => $item['revision'], 'required' => round((float) $item['qty'], 4),
                'issue_step_no' => $issueStepNo,
                'issue_step_name' => $issueStepNo === null ? null : ($stepsByNumber->get($issueStepNo)['name'] ?? null),
                'pending_shortages' => $card ? ($inventory['pending_shortages'][$card->id][$key] ?? []) : [],
                'authorized_short_qty' => $shortage['authorized_short_qty'] ?? 0.0, 'open_shortages' => $shortage['open_shortages'] ?? [],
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
            if (($info['semi_finished'] ?? false)
                && $inventory['releasedSemiFinishedLots']->get($part->component_serial_unit_id) !== $part->material_lot_id) {
                return false;
            }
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
