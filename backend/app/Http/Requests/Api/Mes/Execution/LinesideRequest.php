<?php

namespace App\Http\Requests\Api\Mes\Execution;

use App\Services\Execution\Execution;
use Illuminate\Foundation\Http\FormRequest;

class LinesideRequest extends FormRequest
{
    private const CATEGORY = 'in:consumable,semi_finished,main_material';

    private const DECIMAL = ['numeric', 'regex:/^\d{1,14}(?:\.\d{1,4})?$/D'];

    private const ID = 'integer|min:1|max:9007199254740991';

    public function canManage(): bool
    {
        return Execution::can($this->user(), Execution::SUPERVISE) || Execution::can($this->user(), 'manage system settings');
    }

    public function canRecord(): bool
    {
        return $this->canManage() || Execution::can($this->user(), Execution::MATERIAL_SIGN);
    }

    public function authorize(): bool
    {
        return match ($this->route()->getActionMethod()) {
            'configure', 'highValue', 'confirm' => $this->canManage(),
            'manual', 'create', 'counts', 'cancel' => $this->canRecord(),
            default => $this->canRecord() || collect([Execution::OPERATE, 'view work orders', 'create work orders', 'edit work orders'])
                ->contains(fn ($permission) => Execution::can($this->user(), $permission)),
        };
    }

    public function rules(): array
    {
        $line = ['line_id' => 'required|'.self::ID];
        $page = ['page' => 'sometimes|integer|min:1|max:1000000', 'per_page' => 'sometimes|integer|min:1|max:100'];
        $project = ['project_ref' => 'nullable|string|max:100'];
        $notes = 'nullable|string|max:2000';
        $reason = 'required|string|max:2000';
        $version = ['count_version' => 'sometimes|integer|min:0|max:2147483647'];
        $action = $this->route()->getActionMethod();

        return match ($action) {
            'configure' => [
                'name' => 'sometimes|required|string|max:160', 'is_active' => 'sometimes|boolean',
                'high_value_threshold' => ['sometimes', ...self::DECIMAL], 'notes' => $notes,
            ],
            'highValue' => ['is_high_value_override' => 'present|nullable|boolean'],
            'balances', 'summary', 'export' => [
                ...$line, ...$project, ...($action === 'balances' ? $page : []),
                'q' => 'nullable|string|max:128', 'category' => 'nullable|'.self::CATEGORY, 'high_value' => 'nullable|boolean',
                ...($action === 'export' ? ['format' => 'sometimes|in:xlsx,csv'] : []),
            ],
            'movements' => [
                ...$line, ...$page, ...$project,
                'movement_type' => 'nullable|in:receive_transfer,receive_supplement,consumable_backflush,component_bind,bind_restore,return_to_warehouse,opening_balance,manual_consume,scrap_writeoff,stocktake_adjust,bad_part_quarantine',
            ],
            'manual' => [
                ...$line, ...$project, 'material_id' => 'required_without:material_code|nullable|'.self::ID,
                'material_code' => 'required_without:material_id|nullable|string|max:128', 'material_revision' => 'nullable|string|max:64',
                'category' => 'required|'.self::CATEGORY, 'movement_type' => 'required|in:opening_balance,manual_consume,scrap_writeoff',
                'quantity' => ['required', ...self::DECIMAL, 'gt:0'], 'reason' => $reason, 'idempotency_key' => 'required|string|max:100',
            ],
            'stocktakes' => [...$line, ...$page, 'status' => 'nullable|in:draft,confirmed,cancelled'],
            'create' => [
                ...$line, ...$project, 'scope' => 'required|in:full,high_value,consumable,semi_finished,selected',
                'balance_ids' => 'required_if:scope,selected|prohibited_unless:scope,selected|array|list|min:1',
                'balance_ids.*' => 'required|distinct|'.self::ID, 'notes' => $notes, 'request_id' => 'required|string|max:100',
            ],
            'counts' => [
                ...$version,
                'lines' => 'required|array|list|min:1', 'lines.*' => 'array:id,counted_qty,notes,disposition',
                'lines.*.id' => 'required|distinct|'.self::ID, 'lines.*.counted_qty' => ['required', ...self::DECIMAL],
                'lines.*.disposition' => 'sometimes|in:carry_forward,scrap_writeoff,suggest_return', 'lines.*.notes' => $notes,
            ],
            'confirm' => $version,
            'cancel' => ['reason' => $reason],
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            'regex' => ':attribute须为非负数，整数最多十四位，小数最多四位。',
            'quantity.gt' => '变动数量必须大于零。', 'balance_ids.required_if' => '请选择要盘点的物料。',
            'balance_ids.prohibited_unless' => '仅指定物料盘点可提交余额行。',
            'required_without' => '请提供物料编码或物料编号。', 'list' => ':attribute须为列表。',
        ];
    }

    public function attributes(): array
    {
        return [
            'line_id' => '产线', 'name' => '仓库名称', 'is_active' => '启用状态', 'notes' => '备注',
            'count_version' => '实盘版本',
            'high_value_threshold' => '高值阈值', 'is_high_value_override' => '高值标记', 'high_value' => '高值筛选',
            'q' => '物料关键词', 'category' => '物料类别', 'project_ref' => '项目编号', 'format' => '导出格式',
            'page' => '页码', 'per_page' => '每页条数', 'material_id' => '物料编号', 'material_code' => '物料编码',
            'material_revision' => '物料版本', 'movement_type' => '流水类型', 'quantity' => '变动数量', 'reason' => '原因',
            'idempotency_key' => '操作编号', 'request_id' => '请求编号', 'scope' => '盘点范围', 'status' => '盘点状态',
            'balance_ids' => '所选余额行', 'balance_ids.*' => '余额行编号', 'lines' => '盘点明细', 'lines.*' => '盘点行',
            'lines.*.id' => '盘点行编号', 'lines.*.counted_qty' => '实盘数量', 'lines.*.notes' => '盘点备注',
            'lines.*.disposition' => '处置方式',
        ];
    }
}
