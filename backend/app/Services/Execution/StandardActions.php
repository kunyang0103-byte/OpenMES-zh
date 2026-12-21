<?php

namespace App\Services\Execution;

use App\Models\ProcessSegment;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class StandardActions
{
    public const DEFAULT_BIND_FINAL_SN_CODE = 'STD-BIND-FINAL-SN';

    public const EXECUTORS = [
        WorkOrderPreparation::KIND => ['label' => '工单级准备（贴码前）', 'trace' => false, 'parameters' => ['text' => '准备内容']],
        'unit_label_confirm' => ['label' => '首次贴码并回扫', 'trace' => false, 'parameters' => []],
        'material_bind' => ['label' => '物料扫码安装', 'trace' => true, 'parameters' => []],
        'instruction' => ['label' => '确认作业指导', 'trace' => true, 'parameters' => ['text' => '作业内容']],
        'timed_operation' => ['label' => '登记开工', 'trace' => true, 'parameters' => []],
        'device_test' => ['label' => '接收设备测试结果', 'trace' => true, 'parameters' => []],
        'record_field' => ['label' => '录入逐台作业数据', 'trace' => true, 'parameters' => ['label' => '记录项']],
        'check_item' => ['label' => '工序检查项', 'trace' => true, 'parameters' => ['label' => '检查内容']],
        InspectionDefinition::KIND => ['label' => 'Process inspection sheet', 'trace' => true, 'parameters' => [
            'title' => 'Title', 'items' => 'Items', 'sign_policy' => 'Signature policy',
            'self_role' => 'Self-check role', 'mutual_role' => 'Mutual-check role',
            'mutual_craft' => 'Mutual-check craft', 'mutual_reauth' => 'Require mutual-check reauthentication',
            'supervisor_sign' => 'Require supervisor signature',
        ]],
        UnitProductionService::BIND_FINAL_SN => ['label' => '贴最终 SN', 'trace' => true, 'parameters' => ['rescan' => '要求回扫核对']],
        'pack_to_stock' => ['label' => '包装入库', 'trace' => true, 'parameters' => []],
        'finish_step' => ['label' => '扫码完工', 'trace' => true, 'parameters' => []],
    ];

    public function versions(User $actor, bool $selectable = false): Collection
    {
        return DB::table('execution_action_versions as v')
            ->join('process_segments as s', 's.id', '=', 'v.process_segment_id')
            ->where('s.tenant_id', $actor->tenant_id)
            ->when($selectable, fn ($query) => $query->whereNull('s.deleted_at')->where('s.is_active', true))
            ->orderBy('s.code')->orderByDesc('v.version')->orderBy('v.id')
            ->get(['v.id', 'v.process_segment_id', 'v.version', 'v.definition', 's.code'])
            ->map(fn ($row) => [
                'id' => (int) $row->id, 'segment_id' => (int) $row->process_segment_id,
                'version' => (int) $row->version, 'code' => $row->code,
                ...json_decode($row->definition, true, 512, JSON_THROW_ON_ERROR),
            ]);
    }

    public function add(User $actor, array $input, ?int $segmentId = null): int
    {
        Execution::authorize($actor, Execution::ENGINEER);
        $data = Validator::make($input, [
            'code' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/'],
            'name' => 'required|string|max:120',
            'kind' => ['required', Rule::in(array_keys(self::EXECUTORS))],
            'description' => 'nullable|string|max:1000',
            ...self::parameterRules('parameters'),
        ])->validate();
        $parameters = $this->parameters($data['kind'], $data['parameters'] ?? []);
        if (isset($parameters['mutual_craft'])) {
            StationCrafts::definition($actor, $parameters['mutual_craft']);
        }

        return DB::transaction(function () use ($actor, $data, $parameters, $segmentId) {
            // A tenant-scoped code belongs to one reusable process segment.
            $segmentQuery = ProcessSegment::where('tenant_id', $actor->tenant_id);
            if ($segmentId === null) {
                Execution::require(! (clone $segmentQuery)->where('code', $data['code'])->exists(),
                    '动作编码已存在，请从动作库新增版本。');
                $segment = ProcessSegment::create([
                    'tenant_id' => $actor->tenant_id, 'code' => $data['code'], 'name' => $data['name'],
                    'segment_type' => ProcessSegment::TYPE_PRODUCTION, 'is_active' => true,
                    'created_by_id' => $actor->id,
                ]);
            } else {
                $segment = $segmentQuery->lockForUpdate()->findOrFail($segmentId);
            }
            $versions = DB::table('execution_action_versions')->where('process_segment_id', $segment->id);
            $previous = $versions->orderByDesc('version')->first();
            $oldDefinition = $previous ? json_decode($previous->definition, true, 512, JSON_THROW_ON_ERROR) : null;
            $code = $oldDefinition['code'] ?? $segment->code;
            Execution::require($code === $data['code'], '新增版本时须沿用原动作编码。');
            $definition = [
                'code' => $code, 'name' => $data['name'], 'description' => $data['description'] ?? null,
                'kind' => $data['kind'], 'parameters' => $parameters,
                'requires_unit_trace' => self::EXECUTORS[$data['kind']]['trace'],
            ];
            if ($oldDefinition === $definition) {
                return (int) $previous->id;
            }

            return DB::table('execution_action_versions')->insertGetId([
                'process_segment_id' => $segment->id, 'version' => ($previous->version ?? 0) + 1,
                'definition' => Execution::json($definition), 'created_by' => $actor->id, 'created_at' => now(),
            ]);
        });
    }

    public function ensureBindFinalSnForScope(?int $tenantId, ?User $actor = null): ?int
    {
        return DB::transaction(function () use ($tenantId, $actor): ?int {
            $existing = DB::table('execution_action_versions as v')
                ->join('process_segments as s', 's.id', '=', 'v.process_segment_id')
                ->when($tenantId === null, fn ($q) => $q->whereNull('s.tenant_id'), fn ($q) => $q->where('s.tenant_id', $tenantId))
                ->whereNull('s.deleted_at')
                ->where('s.is_active', true)
                ->orderByDesc('v.version')
                ->orderByDesc('v.id')
                ->get(['v.id', 'v.definition'])
                ->first(function (object $row): bool {
                    $decoded = json_decode((string) $row->definition, true);

                    return is_array($decoded) && ($decoded['kind'] ?? null) === UnitProductionService::BIND_FINAL_SN;
                });
            if ($existing !== null) {
                return (int) $existing->id;
            }

            $creator = $actor;
            if ($creator === null) {
                $users = User::query()
                    ->when($tenantId === null, fn ($q) => $q->whereNull('tenant_id'), fn ($q) => $q->where('tenant_id', $tenantId))
                    ->orderByRaw("CASE WHEN account_type = 'user' THEN 0 ELSE 1 END")
                    ->orderBy('id')
                    ->get();
                $creator = $users->first(fn (User $user) => Execution::can($user, Execution::ENGINEER)) ?? $users->first();
            }
            if ($creator === null) {
                return null;
            }

            $code = self::DEFAULT_BIND_FINAL_SN_CODE;
            $suffix = 2;
            while (ProcessSegment::withTrashed()
                ->when($tenantId === null, fn ($q) => $q->whereNull('tenant_id'), fn ($q) => $q->where('tenant_id', $tenantId))
                ->where('code', $code)
                ->exists()) {
                $code = self::DEFAULT_BIND_FINAL_SN_CODE.'-'.$suffix;
                $suffix++;
            }

            $name = self::EXECUTORS[UnitProductionService::BIND_FINAL_SN]['label'];
            $segment = ProcessSegment::create([
                'tenant_id' => $tenantId,
                'code' => $code,
                'name' => $name,
                'description' => '临时追溯码转为正式出厂序列号，扫描正式铭牌 SN 并与整机码自动关联。',
                'segment_type' => ProcessSegment::TYPE_PRODUCTION,
                'is_active' => true,
                'created_by_id' => $creator->id,
            ]);

            $definition = [
                'code' => $code,
                'name' => $name,
                'description' => '临时追溯码转为正式出厂序列号，扫描正式铭牌 SN 并与整机码自动关联。',
                'kind' => UnitProductionService::BIND_FINAL_SN,
                'parameters' => ['rescan' => true],
                'requires_unit_trace' => self::EXECUTORS[UnitProductionService::BIND_FINAL_SN]['trace'],
            ];

            return (int) DB::table('execution_action_versions')->insertGetId([
                'process_segment_id' => $segment->id,
                'version' => 1,
                'definition' => Execution::json($definition),
                'created_by' => $creator->id,
                'created_at' => now(),
            ]);
        });
    }

    public static function parameterRules(string $prefix, bool $draft = false): array
    {
        return [
            $prefix => 'nullable|array:text,label,title,items,sign_policy,self_role,mutual_role,mutual_craft,mutual_reauth,supervisor_sign,rescan',
            $prefix.'.text' => 'nullable|string|max:4000',
            $prefix.'.label' => 'nullable|string|max:100',
            $prefix.'.rescan' => 'sometimes|boolean',
            ...InspectionDefinition::rules($prefix, $draft),
        ];
    }

    public function parameters(string $kind, array $data, bool $required = false): array
    {
        $keys = self::EXECUTORS[$kind]['parameters'];
        $params = array_intersect_key(array_filter(
            $data,
            fn ($v, $k) => $kind === InspectionDefinition::KIND && $k === 'items' ? is_array($v) : filled($v),
            ARRAY_FILTER_USE_BOTH,
        ), $keys);
        if ($kind === InspectionDefinition::KIND) {
            return InspectionDefinition::freeze($params);
        }
        if ($kind === UnitProductionService::BIND_FINAL_SN) {
            return ['rescan' => (bool) ($params['rescan'] ?? false)];
        }
        foreach ($keys as $key => $label) {
            Execution::require(! $required || isset($params[$key]), self::EXECUTORS[$kind]['label'].'缺少'.$label.'。');
        }

        return $params;
    }
}
