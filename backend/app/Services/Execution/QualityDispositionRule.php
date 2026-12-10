<?php

namespace App\Services\Execution;

class QualityDispositionRule
{
    public const REVIEW = 'quality_review';

    public const DIRECT = 'direct_retest';

    public const REWORK = 'rework_retest';

    public const DIRECT_RECHECK = 'direct_recheck';

    public const ROUTE_BACK = 'route_back';

    public static function rules(string $path): array
    {
        return [
            $path => 'nullable|array:mode,target_step_id',
            $path.'.mode' => 'required_with:'.$path.'|in:'.implode(',', [self::REVIEW, self::DIRECT, self::REWORK]),
            $path.'.target_step_id' => ['nullable', 'regex:/^[a-z][a-z0-9_]{0,39}$/'],
        ];
    }

    public static function freeze(array $designSteps, array $steps, ?array $conditions = null): array
    {
        $definitions = array_column($designSteps, null, 'id');
        $frozen = array_column($steps, null, 'id');
        $conditionsByStep = array_column($conditions ?? [], null, 'step_id');
        $label = UnitLabelService::labelStep(['steps' => $steps]);
        $ancestors = [];
        foreach ($steps as &$step) {
            $id = $step['id'];
            $ancestors[$id] = [];
            foreach ($step['depends_on'] ?? [] as $parent) {
                $ancestors[$id] += [$parent => true] + ($ancestors[$parent] ?? []);
            }
            if (! empty($definitions[$id]['failure_routing'])) {
                $failure = self::freezeFailure(
                    $definitions[$id]['failure_routing'], $step, $frozen, $ancestors, $conditionsByStep, $label, $conditions !== null,
                );
                if ($failure['mode'] !== self::REVIEW || ! $failure['allow_concession'] || isset($failure['cascade_recheck_steps'])) {
                    $step['failure_routing'] = $failure;
                }
            }
            $rule = $definitions[$id]['quality_disposition'] ?? [];
            $mode = $rule['mode'] ?? self::REVIEW;
            $targetId = $rule['target_step_id'] ?? null;
            Execution::require($mode === self::REWORK || $targetId === null, '仅「返工后复测」可以指定返工工序。');
            if ($mode === self::REVIEW) {
                continue;
            }
            Execution::require(in_array($mode, [self::DIRECT, self::REWORK], true) && $step['test'] && ! empty($step['test_report']),
                '仅配置了测试报告及判定要求的工序可设置受控复测。');
            $target = $step;
            if ($mode === self::REWORK) {
                $target = $frozen[$targetId] ?? null;
                $validPrior = $conditions === null
                    ? $target && $target['number'] < $step['number'] && $target['number'] > ($label['number'] ?? 0)
                    : isset($ancestors[$id][$targetId]) && ($label === null || isset($ancestors[$targetId][$label['id']]));
                Execution::require($validPrior && ! $target['test'] && empty($target['traveler']['pack_to_stock']),
                    '返工目标须为已贴码后的前置生产工序。');
                $condition = $conditionsByStep[$targetId] ?? null;
                $owner = $conditionsByStep[$id] ?? null;
                Execution::require(RouteGraph::covers($condition, $owner),
                    '在测试生效的全部配置中，指定返工工序须同时生效。');
            }
            $step['quality_disposition'] = ['mode' => $mode, 'target_step_id' => $target['id'], 'target_step' => $target['number']];
        }
        unset($step);

        return $steps;
    }

    private static function freezeFailure(array $rule, array $step, array $steps, array $ancestors, array $conditions, ?array $label, bool $graph): array
    {
        Execution::require((bool) array_intersect(['inspection_sheet', 'check_item', 'device_test'], array_column($step['actions'], 'kind')),
            '仅包含检验项目、检验表或设备测试的工序可设置不合格流向。');
        $mode = $rule['mode'] ?? null;
        Execution::require(in_array($mode, [self::REVIEW, self::DIRECT_RECHECK, self::ROUTE_BACK], true), '不合格流向无效。');
        $id = $step['id'];
        $targetId = $rule['target_step_id'] ?? $id;
        $target = $steps[$targetId] ?? null;
        Execution::require($target && ($mode === self::ROUTE_BACK
            ? self::precedes($target, $step, $ancestors, $graph)
                && ($label === null || self::precedes($label, $target, $ancestors, $graph))
                && ! Execution::preparationStep($target)
            : $targetId === $id), '退回目标须为贴码后的前置工序，其他流向只能复检本工序。');
        Execution::require(RouteGraph::covers($conditions[$targetId] ?? null, $conditions[$id] ?? null),
            '不合格流向的目标工序必须在检验生效时同时生效。');
        $cascade = [];
        foreach ($rule['cascade_recheck_step_ids'] ?? [] as $cascadeId) {
            $candidate = $steps[$cascadeId] ?? null;
            Execution::require($candidate && ($cascadeId === $targetId || self::precedes($target, $candidate, $ancestors, $graph))
                && ($cascadeId === $id || self::precedes($candidate, $step, $ancestors, $graph)),
                '连带复检工序须位于返工目标与不合格工序之间。');
            $cascade[$cascadeId] = $candidate['number'];
        }
        sort($cascade, SORT_NUMERIC);

        return [
            'mode' => $mode, 'target_step_id' => $targetId, 'target_step' => $target['number'],
            ...($cascade === [] ? [] : ['cascade_recheck_steps' => $cascade]),
            'allow_concession' => (bool) ($rule['allow_concession'] ?? true),
        ];
    }

    private static function precedes(array $from, array $to, array $ancestors, bool $graph): bool
    {
        return $graph ? isset($ancestors[$to['id']][$from['id']]) : $from['number'] < $to['number'];
    }
}
