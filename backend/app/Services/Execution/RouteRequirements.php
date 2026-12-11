<?php

namespace App\Services\Execution;

use App\Models\SerialUnit;
use App\Models\User;
use App\Models\Workstation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class RouteRequirements
{
    public static function routeSop(array $route): array
    {
        return self::filledKeys($route, ['doc_code', 'doc_revision', 'general_standards']);
    }

    public static function stepSop(array $step): array
    {
        $sop = self::filledKeys($step, [
            'stage', 'safety_notes', 'ppe', 'tools', 'consumables', 'sop_media_ids', 'min_operators',
            'required_certifications', 'role_headcount', 'cross_role_stations',
        ]);
        foreach (['min_operators', 'role_headcount'] as $key) {
            if (isset($sop[$key])) {
                $sop[$key] = (int) $sop[$key];
            }
        }
        foreach (['ppe', 'tools', 'consumables', 'required_certifications', 'cross_role_stations'] as $key) {
            if (isset($sop[$key])) {
                $sop[$key] = array_values($sop[$key]);
            }
        }
        if (isset($sop['sop_media_ids'])) {
            $sop['sop_media_ids'] = array_values(array_unique(array_map('intval', $sop['sop_media_ids'])));
        }

        return $sop;
    }

    private static function filledKeys(array $source, array $keys): array
    {
        return array_filter(array_intersect_key($source, array_flip($keys)), fn ($value) => filled($value));
    }

    /** Validate the template's traveler metadata before quality approves the recipe. */
    public function freeze(array $meta, int $lineId): array
    {
        if ($meta === []) {
            return [];
        }
        $data = Validator::make($meta, [
            'class' => 'required|in:general,important,key,special',
            'responsible' => 'required|string|max:100',
            'pack_to_stock' => 'sometimes|boolean',
            'fields' => 'sometimes|array|max:16',
            'fields.*.key' => ['required', 'regex:/^[a-z][a-z0-9_]{0,47}$/', 'distinct:strict'],
            'fields.*.label' => 'required|string|max:100',
            'feeders' => 'sometimes|array|max:16',
            'stock_feeders' => 'sometimes|array|max:16',
            'signers' => 'sometimes|array|max:10',
            ...$this->taskRules('feeders'), ...$this->taskRules('stock_feeders'), ...$this->taskRules('signers'),
            'stock_feeders.*.item_code' => 'required|string|max:100',
            'stock_feeders.*.revision' => 'required|string|max:80',
            'stock_feeders.*.quantity' => 'required|integer|min:1|max:20',
            'stock_feeders.*.requires_quality' => 'required|boolean',
            'stock_feeders.*.bom_mode' => 'sometimes|in:module,expanded',
        ])->validate();
        foreach (array_merge($data['feeders'] ?? [], $data['signers'] ?? []) as $task) {
            Execution::require(Workstation::whereKey($task['station'])->where('line_id', $lineId)->where('is_active', true)->exists(), '预装或签认工位与产线不符。');
        }

        return $data;
    }

    private function taskRules(string $list): array
    {
        return [
            $list.'.*.key' => ['required', 'regex:/^[a-z][a-z0-9_]{0,47}$/', 'distinct:strict'],
            $list.'.*.label' => 'required|string|max:100',
            $list.'.*.responsible' => 'required|string|max:100',
            $list.'.*.station' => 'required|integer|min:1',
            $list.'.*.class' => 'sometimes|in:general,important,key,special',
        ];
    }

    public static function packStep(array $plan): ?array
    {
        if (Execution::hasGraph($plan)) {
            return collect($plan['steps'])->first(fn (array $step) => $step['traveler']['pack_to_stock'] ?? false);
        }
        $last = collect($plan['steps'])->last();

        return ($last['traveler']['pack_to_stock'] ?? false) ? $last : null;
    }

    public static function inspectionSteps(array $plan): array
    {
        $packing = self::packStep($plan);

        return array_values(array_filter(Execution::unitSteps($plan), fn (array $step) => $step['number'] !== ($packing['number'] ?? null)));
    }

    public static function inspectionStep(array $plan): ?array
    {
        return collect(self::inspectionSteps($plan))->last();
    }

    /** The controller holds the order and serial row locks for this entire action. */
    public function record(SerialUnit $unit, int $number, string $kind, string $key, int $station, ?string $reference, ?string $notes, User $actor, bool $shiftSupport = false): void
    {
        Execution::authorize($actor, Execution::OPERATE);
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        app(UnitLabelService::class)->assertConfirmed($card, $plan);
        $step = Execution::unitStep($plan, $number);
        $task = collect($step['traveler'][$kind === 'feeder' ? 'feeders' : 'signers'] ?? [])->firstWhere('key', $key);
        Execution::require((bool) $task, '任务与已下达的工艺不符。');
        $assignments = app(StationAssignments::class);
        $critical = $step['critical'] || in_array($task['class'] ?? '', ['key', 'special'], true);
        if ($kind === 'signer' && isset($step['stations'])) {
            $actual = $assignments->actual($card, $step);
            Execution::require($actual !== null, '请先在合格工位扫描整机开工。');
            if (in_array((int) $task['station'], StationAssignments::stationIds($step), true)) {
                $assignments->at($unit, $card, $step, $actor, $station, $critical, $shiftSupport, requireCraft: false);
            } else {
                $assignments->qualify($unit->workOrder, ['station' => $task['station'], 'stations' => [$task['station']]], $station, $actor, $critical, $shiftSupport);
            }
        } else {
            Execution::require((int) $task['station'] === $station, '任务责任工位与已下达的工艺不符。');
            Execution::qualify($actor, $station, $critical, $station === (int) $step['station'] ? ($step['capability_id'] ?? null) : null, $shiftSupport);
        }
        $identity = ['card_id' => $card->id, 'cycle' => Execution::stepCycle($card, $number), 'step_no' => $number, 'kind' => $kind, 'task_key' => $key];
        $reference = $kind === 'feeder' ? trim((string) $reference) : null;
        Execution::require($kind !== 'feeder' || $reference !== '', '请扫描本次预装件的唯一标识。');
        Execution::require(! $reference || ! PreassemblyInventory::isStockCode($reference), '通用预装码须在主线完工时按工单预留扫码并入。');
        $prior = DB::table('execution_route_tasks')->where($identity)->first();
        if ($prior) {
            Execution::require($prior->performed_by === $actor->id && $prior->reference === $reference, '这项作业已有其他人员或其他预装件记录。');

            return;
        }
        $pending = collect(Execution::pendingSteps($card, $plan))->contains('number', $number);
        Execution::require($pending, '该台已越过这道工序。');
        if ($repair = Execution::openRework($card)) {
            $inRepair = Execution::hasGraph($plan)
                ? ($repair->status === 'claimed' ? $number === $repair->target_step : Execution::allowsRetestStep($plan, $repair, $number))
                : $number >= $repair->target_step;
            Execution::require(in_array($repair->status, ['claimed', 'awaiting_retest'], true) && $inRepair
                && ! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true) && empty($unit->extra_data['hold'])
                && ! Execution::holds($card)->where('kind', '!=', 'test')->exists(), '返工尚未签收或仍有其他冻结。');
            $blocker = Execution::orderBlocker($unit->workOrder);
            Execution::require($blocker === null, $blocker ?? '');
        } else {
            Execution::eligible($unit, $card);
        }
        if ($kind === 'signer') {
            Execution::require(Execution::readyStep($card, $plan, $number) !== null, '请在本台到达共同作业工序后签认。');
            app(StationActionSequence::class)->assertSignerReady($unit, $card, $step, $key);
            $pair = StationActionSequence::signerPair($step, $key);
            Execution::require(! DB::table('execution_route_tasks')->where(['card_id' => $card->id, 'cycle' => $identity['cycle'],
                'step_no' => $number, 'kind' => 'signer', 'performed_by' => $actor->id])
                ->when($pair !== [], fn ($query) => $query->whereIn('task_key', $pair))->exists(), '两个责任岗位须由不同人员分别签认。');
        }
        $written = DB::table('execution_route_tasks')->insertOrIgnore([...$identity, 'tenant_key' => $unit->tenant_id ?? 0, 'reference' => $reference,
            'workstation_id' => $station, 'performed_by' => $actor->id, 'notes' => $notes, 'performed_at' => now()]);
        Execution::require($written === 1, '预装件标识已被占用，或任务已登记。');
        Execution::event($unit, $actor, $kind === 'feeder' ? 'preassembly_completed' : 'station_cosigned',
            ['step' => $number, 'task' => $task['label'], 'role' => $task['responsible'], 'reference' => $reference, 'notes' => $notes, 'cycle' => $identity['cycle']], $station);
    }

    public function assertFeedersReady(object $card, array $step): void
    {
        $feeders = $step['traveler']['feeders'] ?? [];
        if (! $feeders) {
            return;
        }
        $done = DB::table('execution_route_tasks')->where(['card_id' => $card->id, 'step_no' => $step['number'], 'cycle' => Execution::stepCycle($card, $step['number']), 'kind' => 'feeder'])->pluck('task_key')->all();
        Execution::require(! array_diff(array_column($feeders, 'key'), $done), '请先完成本工序需要的预装支线。');
    }

    public function validateCompletion(object $card, array $step, array $scanned, array $values): array
    {
        $meta = $step['traveler'] ?? [];
        if (! $meta) {
            return ['feeders' => [], 'fields' => []];
        }
        $rows = DB::table('execution_route_tasks')->where(['card_id' => $card->id, 'step_no' => $step['number'], 'cycle' => Execution::stepCycle($card, $step['number'])])->get();
        $links = [];
        foreach ($meta['feeders'] ?? [] as $feeder) {
            $row = $rows->first(fn ($r) => $r->kind === 'feeder' && $r->task_key === $feeder['key']);
            Execution::require($row && ($scanned[$feeder['key']] ?? '') === $row->reference, '请先完成并复扫正确的预装件：'.$feeder['label']);
            $links[$feeder['key']] = $row->reference;
        }
        foreach ($meta['signers'] ?? [] as $signer) {
            Execution::require($rows->contains(fn ($r) => $r->kind === 'signer' && $r->task_key === $signer['key']), '缺少共同作业签认：'.$signer['responsible']);
        }
        $record = [];
        foreach ($meta['fields'] ?? [] as $field) {
            $value = $values[$field['key']] ?? null;
            Execution::require(is_string($value) && trim($value) !== '' && mb_strlen($value) <= 250, '请填写生产记录：'.$field['label']);
            $record[$field['key']] = trim($value);
        }

        return ['feeders' => $links, 'fields' => $record];
    }
}
