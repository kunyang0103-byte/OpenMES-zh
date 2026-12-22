<?php

namespace App\Http\Requests\Api\Mes\Warehouse;

use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialPrepListService;
use App\Support\InspectionPermissions as Permissions;
use Illuminate\Validation\Validator;

class VoucherRequest extends WarehouseRequest
{
    public const STATUSES = [Voucher::REQUESTED, Voucher::PICKING, Voucher::ISSUED, Voucher::PARTIAL_RECEIVED,
        Voucher::RECEIVED, Voucher::DISCREPANCY, Voucher::CLOSED, Voucher::CANCELLED];

    public function authorize(): bool
    {
        $permissions = match ($this->route()->getActionMethod()) {
            'erpDispatches', 'syncErpDispatches', 'rollbackErpDispatches' => [Permissions::RECEIVE],
            'prepList', 'exportPrepList', 'outboundPdf' => MaterialPrepListService::VIEW_PERMISSIONS,
            'index', 'show' => [...MaterialPrepListService::VIEW_PERMISSIONS, Execution::OPERATE, Execution::ENGINEER, Execution::QUALITY],
            'cancel' => [Permissions::RECEIVE, Execution::OPERATE, Execution::MATERIAL_SIGN],
            'receive', 'batchReceive', 'supplement' => [Execution::MATERIAL_SIGN],
            'store', 'createExtra' => [Execution::OPERATE, Execution::MATERIAL_SIGN],
            'extraRequests', 'substitutes' => [Execution::OPERATE, Execution::MATERIAL_SIGN, Execution::ENGINEER, Execution::QUALITY, Permissions::RECEIVE],
            'approveExtra', 'revokeSubstitute' => [Execution::ENGINEER, Execution::QUALITY],
            'createSubstitute' => [Execution::ENGINEER],
            'confirmSubstitute' => [Execution::QUALITY],
            default => [Permissions::RECEIVE],
        };

        return collect($permissions)->contains(fn ($permission) => Execution::can($this->user(), $permission));
    }

    protected function prepareForValidation(): void
    {
        if ($this->route()->getActionMethod() === 'outboundPdf' && is_string($this->query('transfer_ids'))) {
            $this->query->set('transfer_ids', explode(',', $this->query('transfer_ids')));
        }
        parent::prepareForValidation();
    }

    public function after(): array
    {
        if ($this->route()->getActionMethod() !== 'batchReceive') {
            return parent::after();
        }

        // A literal wildcard key must never turn a malformed selection into an all-receipt.
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), ['mode', 'line_ids', 'transfer_ids', 'items']) as $field) {
                $validator->errors()->add($field, '不允许提交此字段。');
            }
        }];
    }

    public function messages(): array
    {
        return match ($this->route()->getActionMethod()) {
            'erpDispatches' => ['q.*' => '搜索内容最多 100 个字符。'],
            'syncErpDispatches' => [
                'group_key.*' => '请选择有效的 ERP 发料单。',
                'external_references.*.*' => '请选择有效且不重复的 ERP 发料凭据，每项最多 100 个字符。',
                'external_references.*' => '请选择 1 至 200 条 ERP 发料明细。',
                'mode.*' => '请选择发料导入或凭证关联。',
                'bind_erp_job.*' => '请确认是否绑定 ERP 任务号。',
                'notes.*' => '同步备注最多 1000 个字符。',
            ],
            'rollbackErpDispatches' => [
                'batch_id.*' => '请选择有效的 ERP 同步批次。',
                'reason.*' => '请填写回退原因，最多 500 个字符。',
            ],
            'prepList', 'exportPrepList' => [
                'mode.*' => '请选择有效的备料清单分组方式。',
                'format.*' => '请选择 XLSX、CSV 或 PDF 格式。',
            ],
            'batchReceive', 'outboundPdf' => [
                'mode.*' => '整单签收请选择全部，且不要同时指定发料行或批次。',
                'line_ids.*.*' => '发料行编号须为不重复的正整数。',
                'line_ids.*' => '请单独选择 1 至 500 个发料行。',
                'transfer_ids.*.*' => '出库批次编号须为不重复的正整数。',
                'transfer_ids.*' => '请单独选择 1 至 500 个出库批次。',
                'items.*.transfer_id.*' => '请提供有效且不重复的出库批次编号。',
                'items.*.*' => '每条签收明细只能指定出库批次编号。',
                'items.*' => '请提供 1 至 500 条签收明细。',
                'disposition.*' => '请选择在线预览或下载。',
            ],
            'issue' => [
                'serials.*.*' => '第 :position 个零件序列号不能为空，且须为不超过 100 个字符的字符串。',
                'serials.*' => '请按列表录入零件序列号，每次最多 500 个。',
            ],
            'batchIssue' => [
                'reference.*' => '请提供有效的批量发料凭据前缀（不超过 48 位）。',
                'items.*.line_id.*' => '第 :position 项请选择有效的发料单行。',
                'items.*.lot.*' => '第 :position 项请填写批次号，最多 100 个字符。',
                'items.*.quantity.*' => '第 :position 项请输入有效发料数量，最多保留四位小数。',
                'items.*.substitute_approval_id.*' => '第 :position 项请选择有效的替代料审批单。',
                'items.*.serials.*.*' => '第 :position 项的第 :second-position 个零件序列号不能为空，且须为不超过 100 个字符的字符串。',
                'items.*.serials.*' => '第 :position 项请按列表录入零件序列号，每行最多 500 个。',
                'items.*.*' => '第 :position 项发料明细格式不正确。',
                'items.*' => '请提供 1 至 100 条待发料明细。',
            ],
            default => [],
        };
    }

    public function rules(): array
    {
        $reference = 'required|string|max:100';
        $reason = 'required|string|max:1500';
        $movement = ['lot' => 'required|string|max:100', 'quantity' => 'required|'.self::QUANTITY, 'reference' => $reference, 'reason' => $reason];
        $order = 'required|'.self::ID;

        return match ($this->route()->getActionMethod()) {
            'index' => [
                ...self::LIST, 'status' => 'nullable|in:'.implode(',', self::STATUSES),
                'voucher_no' => 'nullable|string|max:120',
                'voucher_type' => 'nullable|in:auto_on_release,production_request,emergency_reissue',
                'priority' => 'nullable|in:normal,urgent',
                'work_order_id' => 'nullable|'.self::ID, 'warehouse_id' => 'nullable|'.self::ID,
            ],
            'show' => [],
            'erpDispatches' => ['q' => 'nullable|string|max:100'],
            'syncErpDispatches' => [
                'group_key' => 'required|string|max:160',
                'external_references' => 'required|array|list|min:1|max:200',
                'external_references.*' => 'required|distinct:strict|string|max:100',
                'mode' => 'sometimes|required|in:import,reconcile',
                'bind_erp_job' => 'sometimes|boolean',
                'notes' => 'nullable|string|max:1000',
            ],
            'rollbackErpDispatches' => [
                'batch_id' => 'required|'.self::ID,
                'reason' => 'required|string|max:500',
            ],
            'prepList' => ['mode' => 'sometimes|required|in:summary,by_job,by_workstation'],
            'exportPrepList' => ['mode' => 'sometimes|required|in:summary,by_job,by_workstation', 'format' => 'sometimes|required|in:xlsx,csv,pdf'],
            'outboundPdf' => [
                'transfer_ids' => 'sometimes|required|array|list|min:1|max:500',
                'transfer_ids.*' => 'required|distinct|'.self::ID,
                'disposition' => 'sometimes|required|in:inline,attachment',
            ],
            'store' => [
                'work_order_id' => $order, 'release_id' => 'nullable|'.self::ID,
                'warehouse_id' => 'nullable|'.self::ID, 'source' => 'sometimes|in:production_request',
                'notes' => 'nullable|string|max:1500|prohibits:reason', 'reason' => 'nullable|string|max:1500',
                'priority' => 'sometimes|required|in:normal,urgent',
                'lines' => 'required|array|list|max:100',
                'lines.*' => 'required|array:material_id,revision,material_revision,step,step_no,quantity,qty_requested,notes',
                'lines.*.material_id' => 'required|'.self::ID,
                'lines.*.revision' => 'nullable|string|max:80',
                'lines.*.material_revision' => 'nullable|string|max:80',
                'lines.*.step' => 'nullable|'.self::ID,
                'lines.*.step_no' => 'nullable|'.self::ID,
                'lines.*.quantity' => 'required_without:lines.*.qty_requested|prohibits:lines.*.qty_requested|'.self::QUANTITY,
                'lines.*.qty_requested' => 'required_without:lines.*.quantity|'.self::QUANTITY,
                'lines.*.notes' => 'nullable|string|max:1500',
            ],
            'batchIssue' => [
                'reference' => 'sometimes|required|string|max:48',
                'items' => 'required|array|list|min:1|max:100',
                'items.*' => 'required|array:line_id,lot,quantity,substitute_approval_id,serials',
                'items.*.line_id' => 'required|'.self::ID,
                'items.*.lot' => 'required|string|max:100',
                'items.*.quantity' => 'required|'.self::QUANTITY,
                'items.*.substitute_approval_id' => 'nullable|'.self::ID,
                'items.*.serials' => 'sometimes|array|list|max:500',
                'items.*.serials.*' => 'required|string|max:100',
            ],
            'issue' => [
                'lot' => 'required|string|max:100', 'quantity' => 'required|'.self::QUANTITY,
                'reference' => 'sometimes|'.$reference, 'substitute_approval_id' => 'nullable|'.self::ID,
                'serials' => 'sometimes|array|list|max:500',
                'serials.*' => 'required|string|max:100',
            ],
            'batchReceive' => [
                'mode' => 'sometimes|required|in:all|prohibits:line_ids,transfer_ids,items',
                'line_ids' => 'sometimes|required|array|list|min:1|max:500|prohibits:transfer_ids,items',
                'line_ids.*' => 'required|distinct|'.self::ID,
                'transfer_ids' => 'sometimes|required|array|list|min:1|max:500|prohibits:items',
                'transfer_ids.*' => 'required|distinct|'.self::ID,
                'items' => 'sometimes|required|array|list|min:1|max:500',
                'items.*' => 'required|array:transfer_id',
                'items.*.transfer_id' => 'required|distinct|'.self::ID,
            ],
            'receive' => [
                'lot' => 'required|string|max:100', 'quantity' => 'required|'.self::NONNEGATIVE_QUANTITY,
                'transfer_id' => 'nullable|'.self::ID, 'discrepancy_reason' => 'nullable|string|max:1500',
            ],
            'stampErp' => [
                'erp_voucher_no' => 'required_unless:erp_sync_status,pending,discrepancy,not_required|nullable|string|max:128',
                'erp_sync_status' => 'sometimes|required|in:pending,posted,discrepancy,not_required',
                'erp_notes' => 'nullable|string|max:1500',
            ],
            'close' => ['exception_reason' => 'nullable|string|max:1500'],
            'cancel' => ['reason' => $reason],
            'supplement', 'writeOff' => $movement,
            'returnStock' => [...$movement, 'transfer_id' => $order, 'voucher_id' => 'nullable|'.self::ID],
            'extraRequests' => [...self::LIST, 'work_order_id' => 'nullable|'.self::ID, 'status' => 'nullable|in:pending,approved'],
            'createExtra' => [
                'work_order_id' => $order, 'material_id' => $order, 'material_revision' => 'nullable|string|max:80',
                'quantity' => 'required|'.self::QUANTITY, 'reason' => $reason,
            ],
            'approveExtra' => ['side' => 'required|in:engineering,quality'],
            'substitutes' => [...self::LIST, 'work_order_id' => $order, 'release_id' => 'nullable|'.self::ID, 'include_inactive' => 'sometimes|boolean'],
            'createSubstitute' => [
                'work_order_id' => $order, 'release_id' => 'nullable|'.self::ID,
                'bom_line' => 'required|array:step,material_id,revision',
                'bom_line.step' => $order, 'bom_line.material_id' => $order, 'bom_line.revision' => 'nullable|string|max:80',
                'scope' => 'required|in:long,order',
                'actual_material_code' => 'required|string|max:100', 'actual_revision' => 'nullable|string|max:80',
                'primary_quantity' => 'required|'.self::QUANTITY, 'actual_quantity' => 'required|'.self::QUANTITY,
                'valid_from' => 'required|date_format:Y-m-d',
                'valid_until' => 'required_if:scope,order|nullable|date_format:Y-m-d|after_or_equal:valid_from',
                'engineering_reference' => 'required|string|max:150', 'requires_quality' => 'required|boolean',
                'reason' => $reason,
            ],
            'confirmSubstitute' => ['work_order_id' => 'nullable|'.self::ID, 'quality_reference' => 'required|string|max:150'],
            'revokeSubstitute' => ['work_order_id' => 'nullable|'.self::ID, 'reason' => $reason],
        };
    }
}
