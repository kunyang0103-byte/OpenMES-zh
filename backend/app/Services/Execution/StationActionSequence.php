<?php

namespace App\Services\Execution;

use App\Models\SerialUnit;
use App\Models\User;
use App\Services\Execution\Testing\TestReportService;
use Illuminate\Database\Query\Builder;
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
        return DB::table('execution_passes')->where(['card_id' => $card->id, 'step_no' => $step['number'], 'cycle' => $card->cycle])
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
            'cycle' => $card->cycle, 'kind' => 'signer'])->pluck('task_key')->all();
        $signers = array_column($step['traveler']['signers'] ?? [], 'key');
        $blocked = false;
        $rows = [];
        foreach ($actions as $action) {
            $id = $action['id'];
            $kind = $action['kind'];
            if ($kind === 'material_bind' && $materials === null) {
                $materials = app(UnitProductionService::class)->materialProgress($unit, Execution::plan($card->release_id), $step['number']);
            }
            $recorded = match ($kind) {
                'unit_label_confirm' => (bool) app(UnitLabelService::class)->record($card)?->confirmed_at,
                'timed_operation' => (bool) $pass?->started_at,
                'device_test' => TestReportService::requirementsMet($card, $step),
                'material_bind' => collect($materials)->every(fn ($m) => $m['installed'] === $m['required'] && ! $m['invalid'])
                    && ! array_diff(array_column($step['traveler']['stock_feeders'] ?? [], 'key'), array_keys($record['stock_feeders'] ?? [])),
                'pack_to_stock' => (bool) ($card->fqc_at && $unit->packed_at),
                'finish_step' => (bool) $pass?->finished_at,
                default => isset($record['action_records'][$id]),
            };
            $pendingSigns = array_values(array_filter($signers, fn ($key) =>
                in_array($key, [$id.'_1', $id.'_2'], true) && ! in_array($key, $signatures, true)));
            $state = $blocked ? 'waiting' : ($recorded && $pendingSigns === [] ? 'done' : 'ready');
            $rows[] = [
                'id' => $id, 'kind' => $kind, 'name' => $action['name'], 'parameters' => $action['parameters'],
                'state' => $state, 'recorded' => $recorded, 'pending_signers' => $pendingSigns,
            ];
            $blocked = $state !== 'done';
        }

        return $rows;
    }

    public function blocker(SerialUnit $unit, object $card, array $step, string $kind, ?array $record = null): ?string
    {
        $rows = $this->progress($unit, $card, $step, record: $record);
        if ($rows === []) {
            return null;
        }
        foreach ($rows as $row) {
            if ($row['kind'] === $kind) {
                break;
            }
            if ($row['state'] !== 'done') {
                return '请先完成前序动作「'.$row['name'].'」。';
            }
        }

        return null;
    }

    public function assertReady(SerialUnit $unit, object $card, array $step, string $kind, ?array $record = null): void
    {
        $blocker = $this->blocker($unit, $card, $step, $kind, $record);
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
                'step' => $step['number'], 'cycle' => $card->cycle, 'action' => $key,
                'name' => $action['name'], 'value' => $requested[$key],
            ], $station);
        }
        $this->write($card, $step, $record);

        return $record;
    }

    public function write(object $card, array $step, array $record): void
    {
        DB::table('execution_passes')->updateOrInsert(['card_id' => $card->id, 'step_no' => $step['number'], 'cycle' => $card->cycle],
            ['production_record' => Execution::json($record)]);
    }

    public function assertSignerReady(SerialUnit $unit, object $card, array $step, string $key): void
    {
        $rows = $this->progress($unit, $card, $step);
        foreach ($rows as $row) {
            if (in_array($key, $row['pending_signers'], true)) {
                Execution::require($row['state'] === 'ready', '请先完成该签认之前的工序动作。');

                return;
            }
        }
    }
}
