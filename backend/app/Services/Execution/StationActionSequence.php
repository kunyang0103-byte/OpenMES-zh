<?php

namespace App\Services\Execution;

use App\Models\SerialUnit;
use App\Models\User;
use App\Services\Execution\Testing\TestReportService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class StationActionSequence
{
    private const MANUAL = ['instruction', 'check_item', 'record_field'];

    public static function actions(array $step): array
    {
        // Older fixed recipes may carry a label marker without a published action list.
        if (! isset($step['id'])) {
            return [];
        }

        return array_values(array_filter($step['actions'] ?? [], fn ($action) => $action['kind'] !== 'order_preparation'));
    }

    public static function pass(object $card, array $step): Builder
    {
        return DB::table('execution_passes')->where(['card_id' => $card->id, 'step_no' => $step['number'], 'cycle' => Execution::stepCycle($card, $step['number'])])
            ->whereNull('invalidated_at');
    }

    public function record(object $card, array $step): array
    {
        return json_decode(self::pass($card, $step)->value('production_record') ?? '{}', true, 512, JSON_THROW_ON_ERROR);
    }

    public function progress(SerialUnit $unit, object $card, array $step, ?array $materials = null, ?array $record = null): array
    {
        $actions = self::actions($step);
        if ($actions === []) {
            return [];
        }
        $pass = self::pass($card, $step)->first();
        $record ??= json_decode($pass->production_record ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        $signatures = DB::table('execution_route_tasks')->where(['card_id' => $card->id, 'step_no' => $step['number'],
            'cycle' => Execution::stepCycle($card, $step['number']), 'kind' => 'signer'])->pluck('task_key')->all();

        return $this->rows($step, $record, $signatures, function (string $kind, array $action) use ($unit, $card, $step, $record, $pass, $materials) {
            return match ($kind) {
                'unit_label_confirm' => (bool) app(UnitLabelService::class)->record($card)?->confirmed_at,
                UnitProductionService::BIND_FINAL_SN => $unit->serial_no !== null,
                InspectionDefinition::KIND => app(ProcessInspectionService::class)
                    ->evaluateGate($card, $step['number'], Execution::stepCycle($card, $step['number']), [$action])['ready'],
                'timed_operation' => (bool) self::timedActionAt($record, $pass?->started_at),
                'device_test' => TestReportService::requirementsMet($card, $step),
                'material_bind' => self::materialComplete($step, $record, $materials ??
                    app(UnitProductionService::class)->materialProgress($unit, Execution::plan($card->release_id), $step['number'])),
                'pack_to_stock' => (bool) $card->fqc_at && app(FinishedGoodsService::class)->packageStatus($unit)['state'] === 'sealed',
                'finish_step' => (bool) $pass?->finished_at,
                default => false,
            };
        });
    }

    private static function timedActionAt(array $record, ?string $startedAt): ?string
    {
        return array_key_exists('timed_action_at', $record) ? $record['timed_action_at'] : $startedAt;
    }

    public static function materialComplete(array $step, array $record, array $materials): bool
    {
        return self::materialQuantitiesComplete($step, $materials)
            && ! array_diff(array_column($step['traveler']['stock_feeders'] ?? [], 'key'), array_keys($record['stock_feeders'] ?? []));
    }

    public static function materialQuantitiesComplete(array $step, array $materials): bool
    {
        $packToStock = $step['traveler']['pack_to_stock'] ?? false;

        return collect($materials)->every(fn ($material) => ! $material['invalid']
            && round($material['installed'] + ($packToStock ? 0.0 : ($material['authorized_short_qty'] ?? 0)), 4) === round($material['required'], 4));
    }

    public function rows(array $step, array $record, array $signatures, callable $evidence): array
    {
        $signers = array_column($step['traveler']['signers'] ?? [], 'key');
        $blocked = false;
        $rows = [];
        foreach (self::actions($step) as $action) {
            $id = $action['id'];
            $kind = $action['kind'];
            $recorded = in_array($kind, self::MANUAL, true) ? isset($record['action_records'][$id]) : $evidence($kind, $action);
            $pendingSigns = array_values(array_filter($signers, fn ($key) => in_array($key, [$id.'_1', $id.'_2'], true) && ! in_array($key, $signatures, true)));
            $state = $blocked ? 'waiting' : ($recorded && $pendingSigns === [] ? 'done' : 'ready');
            $rows[] = [
                'id' => $id, 'kind' => $kind, 'name' => $action['name'], 'parameters' => $action['parameters'],
                'state' => $state, 'recorded' => $recorded, 'pending_signers' => $pendingSigns,
            ];
            $blocked = $state !== 'done';
        }

        return $rows;
    }

    public function blocker(SerialUnit $unit, object $card, array $step, string $kind, ?array $record = null, ?string $actionId = null): ?string
    {
        // Publish only permits dependencies pointing to earlier rows. The current-step
        // gate checks earlier steps, and this prefix checks every earlier action here.
        $rows = $this->progress($unit, $card, $step, record: $record);
        if ($rows === []) {
            return null;
        }
        foreach ($rows as $row) {
            if ($row['kind'] === $kind && ($actionId === null || $row['id'] === $actionId)) {
                break;
            }
            if ($row['state'] !== 'done') {
                return '请先完成前序动作「'.$row['name'].'」。';
            }
        }

        return null;
    }

    public function assertTestTime(SerialUnit $unit, object $card, array $plan, array $step, Carbon $tested): void
    {
        $actions = self::actions($step);
        if ($actions === [] && ! Execution::hasGraph($plan)) {
            return;
        }
        $prerequisites = collect($actions)->takeUntil(fn ($action) => $action['kind'] === 'device_test');
        $record = $this->record($card, $step);
        $dates = $prerequisites->map(fn ($action) => $record['action_records'][$action['id']]['performed_at'] ?? null)
            ->filter()->values();
        $earlierSteps = Execution::predecessorNumbers($plan, $step['number']);
        $predecessorPasses = DB::table('execution_passes')->where('card_id', $card->id)->whereIn('step_no', $earlierSteps)
            ->whereNull('invalidated_at');
        if (Execution::hasGraph($plan) && ($step['join_mode'] ?? 'all') === 'any') {
            $wallTime = $tested->copy()->setTimezone(config('app.timezone'))->endOfSecond();
            $doneAtTest = $predecessorPasses->where('finished_at', '<=', $wallTime)->pluck('step_no')->all();
            Execution::require(collect(Execution::readyAfter($plan, $doneAtTest))->contains('number', $step['number']),
                '测试实际时间早于前序动作的完成时间。');
        } else {
            $dates->push($predecessorPasses->max('finished_at'));
        }
        $kinds = $prerequisites->pluck('kind');
        if ($kinds->contains('unit_label_confirm')) {
            $dates->push(app(UnitLabelService::class)->record($card)?->confirmed_at);
        }
        if ($kinds->contains('timed_operation')) {
            $dates->push(self::timedActionAt($record, self::pass($card, $step)->value('started_at')));
        }
        if ($kinds->contains(UnitProductionService::BIND_FINAL_SN)) {
            $dates->push($record['bound_final_sn_at'] ?? null);
        }
        $inspections = $prerequisites->where('kind', InspectionDefinition::KIND)->pluck('id')->all();
        if ($inspections !== []) {
            $dates->push(app(ProcessInspectionService::class)->latestRecordedAt($card, $step['number'], $inspections));
        }
        if ($kinds->contains('material_bind')) {
            $components = $unit->components()->installed();
            if (Execution::hasGraph($plan)) {
                // A compatible engineering change preserves the installed part's original batch step.
                $components->whereIn('batch_step_id', DB::table('batch_steps')->where('step_number', $step['number'])->select('id'));
            } else {
                $components->where('batch_step_id', $unit->batch->steps()->where('step_number', $step['number'])->value('id'));
            }
            $dates->push($components->max('bound_at'));
            if (! empty($record['stock_feeders'])) {
                $dates->push(DB::table(PreassemblyInventory::BINDINGS)->where('card_id', $card->id)->where('step_no', $step['number'])->max('bound_at'));
            }
        }
        $signers = $prerequisites->flatMap(fn ($action) => [$action['id'].'_1', $action['id'].'_2'])->all();
        $dates->push(DB::table('execution_route_tasks')->where(['card_id' => $card->id, 'step_no' => $step['number'],
            'cycle' => Execution::stepCycle($card, $step['number']), 'kind' => 'signer'])->whereIn('task_key', $signers)->max('performed_at'));
        Execution::require($dates->filter()->every(fn ($date) => $tested->gte(Carbon::parse($date, config('app.timezone'))->startOfSecond())),
            '测试实际时间早于前序动作的完成时间。');
    }

    public function assertReady(SerialUnit $unit, object $card, array $step, string $kind, ?array $record = null, ?string $actionId = null): void
    {
        $blocker = $this->blocker($unit, $card, $step, $kind, $record, $actionId);
        Execution::require($blocker === null, $blocker ?? '');
    }

    public function manualGroup(array $rows): array
    {
        $group = [];
        foreach ($rows as $row) {
            if ($row['state'] === 'done') {
                continue;
            }
            if (! in_array($row['kind'], self::MANUAL, true) || $row['recorded']) {
                break;
            }
            $group[] = $row;
            if ($row['pending_signers'] !== []) {
                break;
            }
        }

        return $group;
    }

    public function displayInstructions(SerialUnit $unit, object $card, array $step, User $actor, array $record): array
    {
        if (($step['class'] ?? $step['traveler']['class'] ?? null) === 'special') {
            return $record;
        }
        foreach ($this->progress($unit, $card, $step, record: $record) as $row) {
            if ($row['state'] === 'done') {
                continue;
            }
            if ($row['kind'] !== 'instruction' || ($row['parameters']['require_ack'] ?? false) || $row['recorded']) {
                break;
            }
            $record['action_records'][$row['id']] = [
                'value' => true, 'auto_displayed' => true, 'performed_by' => $actor->id, 'performed_at' => now()->toIso8601String(),
            ];
            if ($row['pending_signers'] !== []) {
                break;
            }
        }

        return $record;
    }

    public function saveManual(SerialUnit $unit, object $card, array $step, int $station, array $checks, array $values, User $actor): array
    {
        $record = $this->record($card, $step);
        $rows = $this->progress($unit, $card, $step, record: $record);
        $requested = [];
        foreach ($rows as $row) {
            $key = $row['id'];
            $kind = $row['kind'];
            if ($kind === 'record_field' && array_key_exists($key, $values)) {
                $requested[$key] = trim($values[$key]);
                unset($values[$key]);
            } elseif (in_array($kind, ['instruction', 'check_item'], true) && in_array($key, $checks, true)) {
                $requested[$key] = true;
                $checks = array_values(array_diff($checks, [$key]));
            }
        }
        Execution::require($checks === [] && $values === [], '提交的检查项或记录项与本工序不符。');
        foreach ($requested as $key => $value) {
            Execution::require($value !== '', '请填写实际作业数据。');
            if (isset($record['action_records'][$key])) {
                Execution::require($record['action_records'][$key]['value'] === $value, '作业记录已保存；变更须按记录补正流程办理。');
                unset($requested[$key]);
            }
        }
        if ($requested === []) {
            return $record;
        }
        $group = $this->manualGroup($rows);
        Execution::require(array_keys($requested) === array_column($group, 'id'), '请按流转卡顺序提交当前作业记录。');
        foreach ($group as $action) {
            $key = $action['id'];
            $record['action_records'][$key] = ['value' => $requested[$key], 'performed_by' => $actor->id, 'performed_at' => now()->toIso8601String()];
            Execution::event($unit, $actor, 'station_action_recorded', [
                'step' => $step['number'], 'cycle' => Execution::stepCycle($card, $step['number']), 'action' => $key,
                'name' => $action['name'], 'value' => $requested[$key],
            ], $station);
        }
        if (($step['timed'] ?? false) && array_key_exists('timed_action_at', $record) && $record['timed_action_at'] === null
            && collect($group)->contains('kind', 'instruction')
            && $this->blocker($unit, $card, $step, 'timed_operation', $record) === null) {
            $record['timed_action_at'] = now()->toIso8601String();
        }
        $this->write($card, $step, $record);

        return $record;
    }

    public function write(object $card, array $step, array $record): void
    {
        DB::table('execution_passes')->updateOrInsert(['card_id' => $card->id, 'step_no' => $step['number'], 'cycle' => Execution::stepCycle($card, $step['number'])],
            ['production_record' => Execution::json($record)]);
    }

    public function assertSignerReady(SerialUnit $unit, object $card, array $step, string $key): void
    {
        $rows = $this->progress($unit, $card, $step);
        foreach ($rows as $row) {
            if (in_array($key, $row['pending_signers'], true)) {
                Execution::require($row['state'] === 'ready' && ($row['recorded'] || $row['kind'] === 'finish_step'),
                    '请先完成本签认对应的工序动作。');

                return;
            }
        }
    }

    public static function signerPair(array $step, string $key): array
    {
        foreach (self::actions($step) as $action) {
            $pair = [$action['id'].'_1', $action['id'].'_2'];
            if (in_array($key, $pair, true)) {
                return $pair;
            }
        }

        return [];
    }
}
