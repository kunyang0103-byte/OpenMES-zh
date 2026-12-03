<?php

namespace App\Services\Execution;

class QualityDispositionRule
{
    public const REVIEW = 'quality_review';

    public const DIRECT = 'direct_retest';

    public const REWORK = 'rework_retest';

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
                    : isset($ancestors[$id][$targetId], $ancestors[$targetId][$label['id']]);
                Execution::require($validPrior && ! $target['test'] && empty($target['traveler']['pack_to_stock']),
                    '返工目标须为已贴码后的前置生产工序。');
                $condition = $conditionsByStep[$targetId] ?? null;
                $owner = $conditionsByStep[$id] ?? null;
                Execution::require($condition === null || ($owner && $condition['option'] === $owner['option'] && $condition['equals'] === $owner['equals']),
                    '在测试生效的全部配置中，指定返工工序须同时生效。');
            }
            $step['quality_disposition'] = ['mode' => $mode, 'target_step_id' => $target['id'], 'target_step' => $target['number']];
        }
        unset($step);

        return $steps;
    }
}
