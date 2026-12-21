<?php

namespace App\Services\Execution;

class RouteGraph
{
    private function __construct(
        public readonly array $design,
        public readonly array $steps,
        private readonly array $ancestors,
        private readonly array $mandatoryAncestors,
    ) {}

    public static function compile(array $graph, array $steps): self
    {
        Execution::require((int) ($graph['version'] ?? 0) === 1, '工艺图版本无效。');
        $byId = array_column($steps, null, 'id');
        Execution::require(count($byId) === count($steps), '工艺图中的工序标识不得重复。');
        ksort($byId);
        $incoming = array_fill_keys(array_keys($byId), []);
        foreach ($graph['edges'] ?? [] as $edge) {
            ['from' => $from, 'to' => $to] = $edge;
            Execution::require(isset($byId[$from], $byId[$to]), '连线 '.$from.' → '.$to.' 引用了不存在的工序。');
            Execution::require($from !== $to, '工序「'.($byId[$to]['name'] ?? $to).'」不能连接到自身。');
            Execution::require(! isset($incoming[$to][$from]), '连线 '.$from.' → '.$to.' 重复。');
            $incoming[$to][$from] = true;
        }

        $ordered = [];
        $ancestors = [];
        $mandatoryAncestors = [];
        $edges = [];
        while (count($ordered) < count($byId)) {
            $before = count($ordered);
            foreach ($byId as $id => $step) {
                if (isset($ordered[$id]) || array_diff_key($incoming[$id], $ordered)) {
                    continue;
                }
                $predecessors = array_keys($incoming[$id]);
                sort($predecessors);
                $ordered[$id] = [...$step, 'depends_on' => $predecessors];
                $ancestors[$id] = $incoming[$id];
                foreach ($predecessors as $from) {
                    $ancestors[$id] += $ancestors[$from];
                    $edges[] = ['from' => $from, 'to' => $id];
                }
                if ($predecessors === []) {
                    $mandatoryAncestors[$id] = [];
                } elseif (($step['join_mode'] ?? 'all') === 'any') {
                    $common = null;
                    foreach ($predecessors as $from) {
                        $branch = $mandatoryAncestors[$from] + [$from => true];
                        $common = $common === null ? $branch : array_intersect_key($common, $branch);
                    }
                    $mandatoryAncestors[$id] = $common ?? [];
                } else {
                    $union = [];
                    foreach ($predecessors as $from) {
                        $union[$from] = true;
                        $union += $mandatoryAncestors[$from];
                    }
                    $mandatoryAncestors[$id] = $union;
                }
            }
            $remaining = array_keys(array_diff_key($byId, $ordered));
            Execution::require(count($ordered) > $before, '工艺图包含循环连线，请核对工序 '.implode('、', $remaining).'。');
        }

        [$options, $conditions] = self::configuration($graph, $byId);

        return new self([
            'version' => 1, 'edges' => $edges,
            'positions' => array_intersect_key($graph['positions'] ?? [], $byId),
            'options' => $options, 'conditions' => $conditions,
        ], array_values($ordered), $ancestors, $mandatoryAncestors);
    }

    private static function configuration(array $graph, array $steps): array
    {
        $options = [];
        $values = [];
        foreach ($graph['options'] ?? [] as $option) {
            $id = $option['id'];
            Execution::require(! isset($options[$id]), '产品选项 '.$id.' 重复。');
            $choices = $option['values'] ?? [];
            $values[$id] = array_column($choices, null, 'id');
            Execution::require(count($values[$id]) === count($choices), '产品选项 '.$id.' 的选配值不得重复。');
            Execution::require(isset($values[$id][$option['selected'] ?? '']), '请为产品选项 '.$id.' 选择本版本使用的有效值。');
            ksort($values[$id]);
            $options[$id] = [...$option, 'values' => array_values($values[$id])];
        }
        $conditions = [];
        foreach ($graph['conditions'] ?? [] as $condition) {
            $step = $condition['step_id'];
            Execution::require(isset($steps[$step]), '选配条件引用了不存在的工序 '.$step.'。');
            Execution::require(! isset($conditions[$step]), '工序「'.$steps[$step]['name'].'」只能有一项选配条件。');
            foreach ($condition['rules'] ?? [$condition] as $rule) {
                Execution::require(isset($values[$rule['option']][$rule['equals']]), '工序「'.$steps[$step]['name'].'」的选配条件引用了不存在的选项或选配值。');
            }
            $conditions[$step] = $condition;
        }
        ksort($options);
        ksort($conditions);

        return [array_values($options), array_values($conditions)];
    }

    public function validate(array $steps): void
    {
        $label = collect($steps)->first(fn ($step) => in_array(UnitLabelService::KIND, array_column($step['actions'], 'kind'), true));
        $conditions = array_column($this->design['conditions'], null, 'step_id');
        $dominated = [];
        $actionSteps = [];
        foreach ($steps as $step) {
            $id = $step['id'];
            $name = '工序「'.$step['name'].'」';
            $labelHere = $id === ($label['id'] ?? null);
            $parentsDominated = $step['depends_on'] !== [] && ! array_diff($step['depends_on'], array_keys($dominated));
            $labelConfirmed = $label === null || $parentsDominated;
            foreach ($step['actions'] as $action) {
                $kind = $action['kind'];
                if ($kind === UnitLabelService::KIND) {
                    Execution::require(! isset($conditions[$id]), $name.'的首次贴码回扫必须对全部产品选配生效。');
                    $labelConfirmed = true;
                } elseif ($kind === WorkOrderPreparation::KIND) {
                    Execution::require(! $labelConfirmed && ($labelHere || isset($this->ancestors[$label['id']][$id]))
                        && ! isset($conditions[$id]), $name.'的工单准备须作为必作前置连入首次贴码回扫。');
                } else {
                    Execution::require($labelConfirmed, $name.'的每条进入路径都须先完成首次贴码回扫。');
                }
                if ($kind === UnitProductionService::BIND_FINAL_SN) {
                    Execution::require(! isset($conditions[$id]), 'The final serial binding operation must apply to every product option.');
                }
                foreach ($action['depends_on'] as $dependency) {
                    $owner = $actionSteps[$dependency];
                    if ($owner === $id) {
                        continue;
                    }
                    $required = $conditions[$owner] ?? null;
                    Execution::require(isset($this->ancestors[$id][$owner]), $name.'的前置动作 '.$dependency.' 须属于同一工序或沿连线可达的前置工序。');
                    Execution::require(self::covers($required, $conditions[$id] ?? null),
                        $name.'的前置动作 '.$dependency.' 可能被产品选配跳过。');
                }
                $actionSteps[$action['id']] = $id;
            }
            if ($labelConfirmed) {
                $dominated[$id] = true;
            }
            Execution::require(($step['ipqc_every'] === 0 && empty($step['ipqc_daily_first'])) || $labelConfirmed, $name.'的逐台巡检须安排在首次贴码回扫后。');
            if ($step['traveler']['pack_to_stock'] ?? false) {
                Execution::require(! $labelHere && ! isset($conditions[$id]) && count($this->ancestors[$id]) === count($steps) - 1,
                    $name.'的包装入库须放在全部路线汇合后的独立必作末站。');
            }
        }
    }

    /** Resolve only the typed selections saved on the published product route. */
    public static function applicable(array $route): array
    {
        if (! isset($route['graph'])) {
            return $route;
        }
        $graph = $route['graph'];
        $selection = array_column($graph['options'], 'selected', 'id');
        $conditions = array_column($graph['conditions'], null, 'step_id');
        $redirect = [];
        $active = [];
        $edges = [];
        foreach ($route['steps'] as $step) {
            $id = $step['id'];
            $predecessors = [];
            foreach ($step['depends_on'] as $parent) {
                $predecessors = array_merge($predecessors, $redirect[$parent]);
            }
            $predecessors = array_values(array_unique($predecessors));
            sort($predecessors);
            $condition = $conditions[$id] ?? null;
            if ($condition && ! self::matches($condition, $selection)) {
                $redirect[$id] = $predecessors;

                continue;
            }
            $redirect[$id] = [$id];
            $active[$id] = [...$step, 'depends_on' => $predecessors];
            foreach ($predecessors as $from) {
                $edges[] = ['from' => $from, 'to' => $id];
            }
        }
        $numbers = array_fill_keys(array_column($active, 'number'), true);
        foreach (['bom', 'direct_bom'] as $key) {
            if (isset($route[$key])) {
                $route[$key] = array_values(array_filter($route[$key], fn ($row) => isset($numbers[$row['step']])));
            }
        }
        $route['steps'] = array_values($active);
        $route['graph'] = [
            'version' => $graph['version'], 'edges' => $edges, 'selection' => $selection,
            'conditions' => array_values(array_intersect_key($conditions, $active)),
            'positions' => array_intersect_key($graph['positions'], $active),
        ];

        return $route;
    }

    private static function matches(array $condition, array $selection): bool
    {
        $any = ($condition['match'] ?? 'all') === 'any';
        foreach ($condition['rules'] ?? [$condition] as $rule) {
            $equal = $selection[$rule['option']] === $rule['equals'];
            $matches = ($rule['operator'] ?? 'eq') === 'neq' ? ! $equal : $equal;
            if ($matches === $any) {
                return $any;
            }
        }

        return ! $any;
    }

    public function mustPrecede(string $earlierStepId, string $stepId): bool
    {
        return isset($this->mandatoryAncestors[$stepId][$earlierStepId]);
    }

    public function conditionOf(string $stepId): ?array
    {
        foreach ($this->design['conditions'] ?? [] as $condition) {
            if (($condition['step_id'] ?? null) === $stepId) {
                return $condition;
            }
        }

        return null;
    }

    public static function covers(?array $required, ?array $owner): bool
    {
        return $required === null || ($owner !== null && self::conditionSignature($required) === self::conditionSignature($owner));
    }

    private static function conditionSignature(array $condition): array
    {
        $rules = array_map(fn (array $rule) => [$rule['option'], $rule['equals'], $rule['operator'] ?? 'eq'], $condition['rules'] ?? [$condition]);
        sort($rules);

        return [count($rules) === 1 ? 'all' : ($condition['match'] ?? 'all'), $rules];
    }
}
