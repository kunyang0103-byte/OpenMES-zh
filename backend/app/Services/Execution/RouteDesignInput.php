<?php

namespace App\Services\Execution;

use App\Models\WorkstationType;
use App\Services\Execution\Testing\TestReportPolicy;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class RouteDesignInput
{
    public const KEY = 'regex:/^[a-z][a-z0-9_]{0,39}$/D';

    public const CAPTURE_MODE_ERROR = '追溯采集方式须为不采集、批次或序列号。';

    public static function route(array $input, ?int $tenantId): array
    {
        $bomQty = ['nullable', self::draftScalarRule(...)];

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
            'fqc.*' => 'nullable|string|max:200',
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
            'bom.*' => 'array:key,id,revision,qty,step_id,issue_step_id,capture_mode,supply_mode,supplier_qty,requires_line_sign',
            'bom.*.key' => ['nullable', self::KEY],
            'bom.*.id' => 'nullable|integer|min:1',
            'bom.*.revision' => 'nullable|string|max:80',
            'bom.*.qty' => $bomQty,
            'bom.*.step_id' => ['nullable', self::KEY],
            'bom.*.issue_step_id' => ['nullable', self::KEY],
            'bom.*.capture_mode' => ['nullable', 'string', 'in:none,batch,serial'],
            'bom.*.supply_mode' => 'nullable|in:factory_bind,factory_consumable,supplier_provided',
            'bom.*.supplier_qty' => $bomQty,
            'bom.*.requires_line_sign' => 'sometimes|nullable|boolean',
        ], self::messages('steps.*'))->validate();
    }

    public static function operation(array $input, ?int $tenantId): array
    {
        return Validator::make($input, [
            'name' => 'required|string|max:120',
            ...self::stepRules('step', $tenantId),
        ], [
            'name.required' => '请填写工序名称后再保存为工序模板。',
            ...self::messages('step'),
        ])->validate();
    }

    private static function messages(string $stepPrefix): array
    {
        $qty = 'BOM 单台用量须为不小于 0 的数字，最多保留 3 位小数。';
        $supplierQty = '供应商随件数量须为不小于 0 的数字，最多保留 3 位小数。';
        $number = '工序编号须为 1 至 9999 之间的整数。';
        $capability = '所选工位设备能力不存在或已停用，请重新选择。';
        $frequency = 'IPQC 巡检频率须为 0 至 999999 之间的整数。';
        $toolQuantity = '工具数量须为 1 至 999 之间的整数。';
        $routingMode = '请选择有效的 NG 异常处置路由方式。';
        $item = $stepPrefix.'.actions.*.parameters.items.*';
        $numeric = '数值型检验项的下限、上限、标称值与公差须填写纯数字（单位请填在“单位”栏）。';
        $precision = '小数位数须为 0 至 6 之间的整数。';

        return [
            'fqc.*.required' => '请填写终检项目内容，或删除空行。',
            'fqc.*.distinct' => 'FQC 终检清单存在重复项目，请删除重复项。',
            'bom.*.qty.numeric' => $qty,
            'bom.*.qty.decimal' => $qty,
            'bom.*.qty.gte' => $qty,
            'bom.*.capture_mode.string' => self::CAPTURE_MODE_ERROR,
            'bom.*.capture_mode.in' => self::CAPTURE_MODE_ERROR,
            'bom.*.supplier_qty.numeric' => $supplierQty,
            'bom.*.supplier_qty.decimal' => $supplierQty,
            'bom.*.supplier_qty.gte' => $supplierQty,
            'bom.*.requires_line_sign.boolean' => '请指定物料是否需要产线签收。',
            'bom.*.issue_step_id.regex' => '提前领料工序代码格式无效。',
            $stepPrefix.'.id.regex' => '工序代码须以小写字母开头，仅允许小写字母、数字和下划线（不超过 40 位）。',
            $stepPrefix.'.number.integer' => $number,
            $stepPrefix.'.number.min' => $number,
            $stepPrefix.'.number.max' => $number,
            $stepPrefix.'.capability_id.integer' => $capability,
            $stepPrefix.'.capability_id.exists' => $capability,
            $stepPrefix.'.ipqc_every.integer' => $frequency,
            $stepPrefix.'.ipqc_every.min' => $frequency,
            $stepPrefix.'.ipqc_every.max' => $frequency,
            $stepPrefix.'.tools.*.name.required' => '请填写工具名称，或删除空的工具行。',
            $stepPrefix.'.tools.*.quantity.integer' => $toolQuantity,
            $stepPrefix.'.tools.*.quantity.min' => $toolQuantity,
            $stepPrefix.'.tools.*.quantity.max' => $toolQuantity,
            $stepPrefix.'.consumables.*.name.required' => '请填写辅料名称，或删除空的辅料行。',
            $stepPrefix.'.ppe.*.required' => '请填写防护用品名称，或删除空项。',
            $stepPrefix.'.required_certifications.*.required' => '请填写上岗资质名称，或删除空项。',
            $stepPrefix.'.failure_routing.mode.required_with' => $routingMode,
            $stepPrefix.'.failure_routing.mode.in' => $routingMode,
            $item.'.label.required' => '请填写检验项名称，或删除空的检验项。',
            $item.'.min.numeric' => $numeric,
            $item.'.max.numeric' => $numeric,
            $item.'.nominal.numeric' => $numeric,
            $item.'.tolerance.numeric' => $numeric,
            $item.'.precision.integer' => $precision,
            $item.'.precision.between' => $precision,
            $item.'.options.*.required' => '请填写枚举选项内容，或删除空选项。',
            $item.'.ok_values.min' => '请选择有效的枚举合格值。',
            $item.'.ok_values.*.required' => '请选择有效的枚举合格值。',
        ];
    }

    private static function stepRules(string $path, ?int $tenantId): array
    {
        return [
            $path => 'required|array:id,name,number,depends_on,station_id,capability_id,responsible,class,ipqc_every,ipqc_daily_first,actions,quality_disposition,craft_id,stage,safety_notes,ppe,tools,consumables,sop_media_ids,join_mode,min_operators,required_certifications,role_headcount,cross_role_stations,failure_routing',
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
            $path.'.ipqc_daily_first' => 'sometimes|boolean',
            $path.'.stage' => 'nullable|in:online,offline',
            $path.'.safety_notes' => 'nullable|string|max:2000',
            $path.'.ppe' => 'nullable|array|max:20',
            $path.'.ppe.*' => 'nullable|string|max:80',
            $path.'.tools' => 'nullable|array|max:30',
            $path.'.tools.*' => 'array:name,model,quantity',
            $path.'.tools.*.name' => 'nullable|string|max:100',
            $path.'.tools.*.model' => 'nullable|string|max:100',
            $path.'.tools.*.quantity' => 'nullable|integer|min:1|max:999',
            $path.'.consumables' => 'nullable|array|max:40',
            $path.'.consumables.*' => 'array:code,name,qty_note',
            $path.'.consumables.*.code' => 'nullable|string|max:80',
            $path.'.consumables.*.name' => 'nullable|string|max:120',
            $path.'.consumables.*.qty_note' => 'nullable|string|max:80',
            $path.'.sop_media_ids' => 'nullable|array|max:20',
            $path.'.sop_media_ids.*' => 'required|integer|min:1',
            $path.'.join_mode' => 'nullable|in:all,any',
            $path.'.min_operators' => 'nullable|integer|min:1|max:10',
            $path.'.required_certifications' => 'nullable|array|max:10',
            $path.'.required_certifications.*' => 'nullable|string|max:80',
            $path.'.role_headcount' => 'nullable|integer|min:1|max:50',
            $path.'.cross_role_stations' => 'nullable|array|max:10',
            $path.'.cross_role_stations.*' => 'nullable|string|max:100',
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
            ...StandardActions::parameterRules($path.'.actions.*.parameters', draft: true),
            $path.'.actions.*.parameters.mutual_craft' => [
                'nullable', 'integer', 'min:1', Rule::exists('execution_crafts', 'id')->where('tenant_key', $tenantId ?? 0),
            ],
            ...TestReportPolicy::rules($path.'.actions.*.test_report', draft: true),
            ...self::tasks($path.'.actions.*.parallel_preassembly', 1, $tenantId, true),
            ...self::tasks($path.'.actions.*.dual_sign', 2, $tenantId),
        ];
    }

    private static function draftScalarRule(string $attribute, mixed $value, \Closure $fail): void
    {
        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && mb_strlen($value) <= 40)) {
            $fail('用量须为数字或不超过 40 个字符的文本。');
        }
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
