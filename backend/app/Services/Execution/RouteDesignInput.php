<?php

namespace App\Services\Execution;

use App\Models\WorkstationType;
use App\Services\Execution\Testing\TestReportPolicy;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class RouteDesignInput
{
    public const KEY = 'regex:/^[a-z][a-z0-9_]{0,39}$/D';

    public static function route(array $input, ?int $tenantId): array
    {
        return Validator::make($input, [
            'title' => 'nullable|string|max:120',
            'notes' => 'nullable|string|max:1500',
            'doc_code' => 'nullable|string|max:80',
            'doc_revision' => 'nullable|string|max:40',
            'general_standards' => 'nullable|string|max:6000',
            'end_mode' => 'nullable|in:standard,semi_finished',
            'line_id' => 'nullable|integer|min:1',
            'source' => 'required|in:erp,trial',
            'trial_ref' => 'nullable|string|max:120',
            'fqc' => 'nullable|array|max:30',
            'fqc.*' => 'required|string|max:200|distinct:strict',
            'steps' => 'nullable|array|max:60',
            ...self::stepRules('steps.*', $tenantId),
            'graph' => 'sometimes|array:version,edges,positions,options,conditions',
            'graph.version' => 'required_with:graph|integer|in:1',
            'graph.edges' => 'present_with:graph|array|list|max:240',
            'graph.edges.*' => 'array:from,to',
            'graph.edges.*.from' => ['required', self::KEY],
            'graph.edges.*.to' => ['required', self::KEY],
            'graph.positions' => 'sometimes|array|max:60',
            'graph.positions.*' => 'array:x,y',
            'graph.positions.*.x' => 'required|numeric|between:-100000,100000',
            'graph.positions.*.y' => 'required|numeric|between:-100000,100000',
            'graph.options' => 'sometimes|array|list|max:12',
            'graph.options.*' => 'array:id,label,values,selected',
            'graph.options.*.id' => ['required', self::KEY],
            'graph.options.*.label' => 'nullable|string|max:100',
            'graph.options.*.values' => 'sometimes|array|list|max:12',
            'graph.options.*.values.*' => 'array:id,label',
            'graph.options.*.values.*.id' => ['required', self::KEY],
            'graph.options.*.values.*.label' => 'nullable|string|max:100',
            'graph.options.*.selected' => ['nullable', self::KEY],
            'graph.conditions' => 'sometimes|array|list|max:60',
            'graph.conditions.*' => 'array:step_id,option,equals,match,rules',
            'graph.conditions.*.step_id' => ['required', self::KEY],
            'graph.conditions.*.option' => ['required_without:graph.conditions.*.rules', 'prohibits:graph.conditions.*.match,graph.conditions.*.rules', self::KEY],
            'graph.conditions.*.equals' => ['required_without:graph.conditions.*.rules', 'prohibits:graph.conditions.*.match,graph.conditions.*.rules', self::KEY],
            'graph.conditions.*.match' => 'required_with:graph.conditions.*.rules|in:all,any',
            'graph.conditions.*.rules' => 'required_with:graph.conditions.*.match|array|list|min:1|max:12',
            'graph.conditions.*.rules.*' => 'array:option,equals,operator',
            'graph.conditions.*.rules.*.option' => ['required', self::KEY],
            'graph.conditions.*.rules.*.equals' => ['required', self::KEY],
            'graph.conditions.*.rules.*.operator' => 'sometimes|in:eq,neq',
            'bom' => 'nullable|array|max:500',
            'bom.*' => 'array:key,id,revision,qty,step_id,supply_mode,supplier_qty,requires_line_sign',
            'bom.*.key' => ['nullable', self::KEY],
            'bom.*.id' => 'nullable|integer|min:1',
            'bom.*.revision' => 'nullable|string|max:80',
            'bom.*.qty' => 'nullable|numeric|decimal:0,3|gte:0|max:999999999',
            'bom.*.step_id' => ['nullable', self::KEY],
            'bom.*.supply_mode' => 'nullable|in:factory_bind,factory_consumable,supplier_provided',
            'bom.*.supplier_qty' => 'nullable|numeric|decimal:0,3|gte:0|max:999999999',
            'bom.*.requires_line_sign' => 'sometimes|nullable|boolean',
        ], ['bom.*.requires_line_sign.boolean' => '请指定物料是否需要产线签收。'])->validate();
    }

    public static function operation(array $input, ?int $tenantId): array
    {
        return Validator::make($input, [
            'name' => 'required|string|max:120',
            ...self::stepRules('step', $tenantId),
        ])->validate();
    }

    private static function stepRules(string $path, ?int $tenantId): array
    {
        return [
            $path => 'required|array:id,name,number,depends_on,station_id,capability_id,responsible,class,ipqc_every,actions,quality_disposition,craft_id,stage,safety_notes,ppe,tools,consumables,sop_media_ids,join_mode,min_operators,required_certifications,role_headcount,cross_role_stations,failure_routing',
            $path.'.id' => ['required', self::KEY],
            $path.'.name' => 'nullable|string|max:120',
            $path.'.number' => 'nullable|integer|min:1|max:9999',
            $path.'.station_id' => 'nullable|integer|min:1',
            $path.'.capability_id' => ['nullable', 'integer', WorkstationType::referenceRule($tenantId)],
            $path.'.craft_id' => 'nullable|integer|min:1',
            $path.'.depends_on' => 'nullable|array|max:60',
            $path.'.depends_on.*' => ['required', self::KEY],
            $path.'.responsible' => 'nullable|string|max:100',
            $path.'.class' => 'nullable|in:general,important,key,special',
            $path.'.ipqc_every' => 'nullable|integer|min:0|max:999999',
            $path.'.stage' => 'nullable|in:online,offline',
            $path.'.safety_notes' => 'nullable|string|max:2000',
            $path.'.ppe' => 'nullable|array|max:20',
            $path.'.ppe.*' => 'required|string|max:80',
            $path.'.tools' => 'nullable|array|max:30',
            $path.'.tools.*' => 'array:name,model,quantity',
            $path.'.tools.*.name' => 'required|string|max:100',
            $path.'.tools.*.model' => 'nullable|string|max:100',
            $path.'.tools.*.quantity' => 'nullable|integer|min:1|max:999',
            $path.'.consumables' => 'nullable|array|max:40',
            $path.'.consumables.*' => 'array:code,name,qty_note',
            $path.'.consumables.*.code' => 'nullable|string|max:80',
            $path.'.consumables.*.name' => 'required|string|max:120',
            $path.'.consumables.*.qty_note' => 'nullable|string|max:80',
            $path.'.sop_media_ids' => 'nullable|array|max:20',
            $path.'.sop_media_ids.*' => 'required|integer|min:1',
            $path.'.join_mode' => 'nullable|in:all,any',
            $path.'.min_operators' => 'nullable|integer|min:1|max:10',
            $path.'.required_certifications' => 'nullable|array|max:10',
            $path.'.required_certifications.*' => 'required|string|max:80',
            $path.'.role_headcount' => 'nullable|integer|min:1|max:50',
            $path.'.cross_role_stations' => 'nullable|array|max:10',
            $path.'.cross_role_stations.*' => 'required|string|max:100',
            $path.'.failure_routing' => 'nullable|array:mode,target_step_id,cascade_recheck_step_ids,allow_concession',
            $path.'.failure_routing.mode' => 'required_with:'.$path.'.failure_routing|in:quality_review,direct_recheck,route_back',
            $path.'.failure_routing.target_step_id' => ['nullable', self::KEY],
            $path.'.failure_routing.cascade_recheck_step_ids' => 'nullable|array|list|max:20',
            $path.'.failure_routing.cascade_recheck_step_ids.*' => ['required', self::KEY],
            $path.'.failure_routing.allow_concession' => 'sometimes|boolean',
            ...QualityDispositionRule::rules($path.'.quality_disposition'),
            $path.'.actions' => 'nullable|array|max:24',
            $path.'.actions.*' => 'array:id,action_version_id,parameters,depends_on,parallel_preassembly,dual_sign,test_report',
            $path.'.actions.*.id' => ['required', self::KEY],
            $path.'.actions.*.action_version_id' => 'nullable|integer|min:1',
            $path.'.actions.*.depends_on' => 'nullable|array|max:24',
            $path.'.actions.*.depends_on.*' => ['required', self::KEY],
            ...StandardActions::parameterRules($path.'.actions.*.parameters'),
            $path.'.actions.*.parameters.mutual_craft' => [
                'nullable', 'integer', 'min:1', Rule::exists('execution_crafts', 'id')->where('tenant_key', $tenantId ?? 0),
            ],
            ...TestReportPolicy::rules($path.'.actions.*.test_report'),
            ...self::tasks($path.'.actions.*.parallel_preassembly', 1, $tenantId, true),
            ...self::tasks($path.'.actions.*.dual_sign', 2, $tenantId),
        ];
    }

    private static function tasks(string $path, int $max, ?int $tenantId, bool $preassembly = false): array
    {
        return [
            $path => 'nullable|array|max:'.$max,
            $path.'.*' => 'array:station,capability_id,label,responsible'.($preassembly ? ',item_code,revision,quantity,requires_quality,bom_mode' : ''),
            $path.'.*.station' => 'nullable|integer|min:1',
            $path.'.*.capability_id' => ['nullable', 'integer', WorkstationType::referenceRule($tenantId)],
            $path.'.*.label' => 'nullable|string|max:100',
            $path.'.*.responsible' => 'nullable|string|max:100',
            ...($preassembly ? [
                $path.'.*.item_code' => 'nullable|string|max:100',
                $path.'.*.revision' => 'nullable|string|max:80',
                $path.'.*.quantity' => 'nullable|integer|min:1|max:20',
                $path.'.*.requires_quality' => 'sometimes|boolean',
                $path.'.*.bom_mode' => 'nullable|in:module,expanded',
            ] : []),
        ];
    }
}
