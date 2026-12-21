<?php

namespace App\Services\Execution;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Arr;

final class RouteStepCollaborationPolicy
{
    private const FIELDS = [
        'quality' => ['ipqc_every', 'ipqc_daily_first', 'quality_disposition', 'failure_routing', 'actions'],
        'ehs' => ['ppe', 'safety_notes'],
        'tools' => ['tools'],
    ];

    public static function scopes(User $actor): array
    {
        if (Execution::can($actor, Execution::ENGINEER)) {
            return ['engineer'];
        }

        return array_keys(array_filter([
            'quality' => Execution::can($actor, Execution::ROUTE_EDIT_QUALITY),
            'ehs' => Execution::can($actor, Execution::ROUTE_EDIT_EHS),
            'tools' => Execution::can($actor, Execution::ROUTE_EDIT_TOOLS),
        ]));
    }

    // Object key order can change during JSON round trips. Array order and scalar types are significant.
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }

    /** Check raw fields before form validation, and again against the locked draft on save. */
    public static function assertFields(array $scopes, array $original, array $design): array
    {
        abort_if($scopes === [], 403, '无权维护工艺草稿。');
        abort_unless(self::canonical(Arr::except($original, 'steps')) === self::canonical(Arr::except($design, 'steps')),
            403, '协同维护不能修改路线基本信息、物料清单、布局或工序连线。');
        $steps = $design['steps'] ?? [];
        $before = $original['steps'] ?? [];
        abort_unless(is_array($steps) && array_keys($before) === array_keys($steps), 403, '协同维护不能增删工序。');
        $allowed = array_merge(...array_values(array_intersect_key(self::FIELDS, array_flip($scopes))));
        $changes = [];
        foreach ($before as $i => $old) {
            $new = $steps[$i];
            abort_unless(is_array($new) && ($new['id'] ?? null) === $old['id'], 403, '协同维护不能改变工序标识或顺序。');
            $fields = self::changedFields($old, $new);
            $forbidden = array_diff($fields, $allowed);
            abort_if($forbidden !== [], 403, '无权修改工序 '.$old['id'].' 的字段 '.implode('、', $forbidden).'。');
            if ($fields !== []) {
                $changes[$i] = $fields;
            }
        }

        return $changes;
    }

    /** Return whether the change needs the compiler's NG routing and dependency checks. */
    public static function authorize(User $actor, array $scopes, array $original, array $design): bool
    {
        if (in_array('engineer', $scopes, true)) {
            return false;
        }
        $sheets = null;
        $compile = false;
        foreach (self::assertFields($scopes, $original, $design) as $i => $fields) {
            if (in_array('actions', $fields, true)) {
                $sheets ??= app(StandardActions::class)->versions($actor)->where('kind', InspectionDefinition::KIND)->keyBy('id');
                self::authorizeActions($original['steps'][$i]['actions'] ?? [], $design['steps'][$i]['actions'] ?? [], $sheets->all());
            }
            $compile = $compile || array_intersect($fields, ['quality_disposition', 'failure_routing', 'actions']) !== [];
        }

        return $compile;
    }

    private static function authorizeActions(array $before, array $after, array $sheets): void
    {
        // Resolve kind from this tenant's immutable action versions, never from client metadata.
        $other = static fn (array $actions) => array_values(array_filter($actions,
            fn ($a) => ! isset($sheets[$a['action_version_id'] ?? 0])));
        abort_unless(array_is_list($after) && self::canonical($other($before)) === self::canonical($other($after)),
            403, '质量协同不能增删、修改或重排非检验表动作。');
        $original = array_column($before, null, 'id');
        $afterById = array_column($after, null, 'id');
        $fixed = static fn (array $a) => Arr::except($a, ['id', 'action_version_id', 'parameters']);
        $hasFixed = static fn (array $a) => array_filter($fixed($a), fn ($v) => $v !== null && $v !== false && $v !== []) !== [];
        foreach ($before as $oldAction) {
            if (! isset($sheets[$oldAction['action_version_id'] ?? 0]) || ! $hasFixed($oldAction)) {
                continue;
            }
            abort_unless(isset($afterById[$oldAction['id']]), 403, '质量协同不能删除或重命名含工程门禁配置的检验表动作。');
        }
        $parameters = StandardActions::EXECUTORS[InspectionDefinition::KIND]['parameters'];
        foreach ($after as $action) {
            if (! isset($sheets[$action['action_version_id'] ?? 0])) {
                continue;
            }
            $old = $original[$action['id']] ?? [];
            abort_unless(self::canonical($fixed($old)) === self::canonical($fixed($action))
                && array_diff_key($action['parameters'] ?? [], $parameters) === [],
                403, '质量协同仅可维护检验表内容，不能设置动作依赖、双签或预装任务。');
        }
    }

    private static function changedFields(array $before, array $after): array
    {
        return array_values(array_filter(array_keys($before + $after), fn ($key) => ! array_key_exists($key, $before)
            || ! array_key_exists($key, $after) || self::canonical($before[$key]) !== self::canonical($after[$key])));
    }

    private static function stepDiff(array $step, array $fields, array $old, array $new): array
    {
        $entry = [
            'step_id' => $step['id'] ?? $old['id'] ?? $new['id'], 'step_no' => $step['number'] ?? null,
            'fields' => Arr::only($step, $fields),
        ];
        if (! isset($entry['fields']['actions'])) {
            return $entry;
        }
        // Log changed actions and their order without copying unrelated inspection sheets.
        $previous = array_column($old['actions'] ?? [], null, 'id');
        $current = array_column($new['actions'] ?? [], null, 'id');
        if (count($previous) !== count($old['actions'] ?? []) || count($current) !== count($new['actions'] ?? [])) {
            return $entry;
        }
        if (array_keys($previous) !== array_keys($current)) {
            $entry['action_order'] = array_column($step['actions'], 'id');
        }
        $changed = self::changedFields($previous, $current);
        $entry['fields']['actions'] = array_values(array_filter($step['actions'], fn ($action) => in_array($action['id'], $changed, true)));

        return $entry;
    }

    public static function audit(User $actor, int $draftId, array $scopes, array $before, array $after): void
    {
        $old = array_column($before['steps'] ?? [], null, 'id');
        $new = array_column($after['steps'] ?? [], null, 'id');
        // Incomplete engineering drafts may still contain duplicate step codes.
        if (count($old) !== count($before['steps'] ?? []) || count($new) !== count($after['steps'] ?? [])) {
            $old = array_values($before['steps'] ?? []);
            $new = array_values($after['steps'] ?? []);
        }
        $changes = [];
        foreach (array_keys($old + $new) as $id) {
            $fields = self::changedFields($old[$id] ?? [], $new[$id] ?? []);
            if ($fields !== []) {
                $changes[$id] = $fields;
            }
        }
        $top = self::changedFields(Arr::except($before, 'steps'), Arr::except($after, 'steps'));
        $state = static function (array $design, array $steps) use ($changes, $top, $scopes, $old, $new) {
            $state = ['scopes' => $scopes, 'fields' => Arr::only($design, $top), 'steps' => []];
            if (array_keys($old) !== array_keys($new)) {
                $state['step_order'] = array_column($steps, 'id');
            }
            foreach ($changes as $id => $fields) {
                $state['steps'][] = self::stepDiff($steps[$id] ?? [], $fields, $old[$id] ?? [], $new[$id] ?? []);
            }

            return $state;
        };
        AuditLog::create([
            'tenant_id' => $actor->tenant_id, 'user_id' => $actor->id,
            'entity_type' => 'execution_route_version', 'entity_id' => $draftId, 'action' => 'updated',
            'before_state' => $state($before, $old), 'after_state' => $state($after, $new),
        ]);
    }
}
