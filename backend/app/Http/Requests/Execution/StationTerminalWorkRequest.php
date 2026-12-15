<?php

namespace App\Http\Requests\Execution;

use App\Models\ExecutionStationException;
use App\Services\Execution\StationBadgeAccess;
use App\Support\UnitSerialisation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

class StationTerminalWorkRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->routeIs('mes-inline.label-reprint')) {
            if (array_intersect(['badge_code', 'signer_badge', 'quality_credential'], array_keys($this->query()))) {
                throw ValidationException::withMessages(['badge_code' => '工牌和个人凭据只能通过请求正文提交。']);
            }
            if ($this->has('signer_badge')) {
                $this->mergeIfMissing(['badge_code' => $this->input('signer_badge')]);
            }
            $this->merge([
                'unit_id' => $this->input('unit_id', $this->input('serial_unit_id', $this->input('unit'))),
                'request_key' => $this->header('Idempotency-Key') ?? $this->input('operation', $this->input('request_key')),
            ]);
        }
    }

    public function messages(): array
    {
        if ($this->routeIs('mes-inline.label-reprint')) {
            return [
                'unit_id.*' => '请选择要补打标签的设备。',
                'station_id.*' => '请选择当前终端绑定的工位。',
                'mode.*' => '请选择原标签可读或不可读。',
                'scan.*' => '请扫描损坏标签上仍可识读的原 SN。',
                'reason.*' => '请填写补打原因，最多 500 个字符。',
                'evidence.*' => '请填写核实原 SN 的依据，最多 500 个字符。',
                'request_key.*' => '补打请求编号无效，请重新提交。',
                'badge_code.*' => '请刷主管或质量员的有效工牌。',
                'quality_method.*' => '请选择使用签名 PIN 或密码核验次签人。',
                'quality_credential.*' => '请输入次签人的有效签名 PIN 或密码。',
            ];
        }
        if ($this->input('kind') === 'cancel_misscan') {
            return [
                'operation.*' => '操作编号无效，请刷新工位后重试。',
                'unit.*' => '请选择要撤销误扫的设备。',
                'step.*' => '请选择有效的工序。',
                'cycle.*' => '请提供有效的工序轮次。',
                'release.*' => '请提供有效的工艺发布版本。',
                'reason.*' => '撤销原因最多 500 个字符。',
            ];
        }
        if (! $this->routeIs('station-terminal.exceptions.*')) {
            return [];
        }

        return [
            'operation.*' => '操作编号无效，请刷新工位后重试。',
            'category.*' => '请选择有效的异常停工类型。',
            'description.*' => '请填写异常情况说明，最多 1500 个字符。',
            'pause_clock.*' => '请指定是否暂停工时计时。',
            'unit_code_input.*' => '请填写设备条码，最多 128 个字符。',
            'unit.*' => '请选择有效的设备。',
            'step.*' => '请选择有效的工序。',
            'cycle.*' => '请提供有效的工序轮次。',
            'release.*' => '请提供有效的工艺发布版本。',
            'resolution_note.*' => '解除说明最多 1500 个字符。',
            'resume_clock.*' => '请指定是否恢复工时计时。',
        ];
    }

    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'mes-inline.label-reprint' => [
                'unit_id' => 'required|integer|min:1|max:9007199254740991',
                'station_id' => 'sometimes|integer|min:1|max:9007199254740991',
                'mode' => 'required|in:readable,unreadable',
                'scan' => 'required_if:mode,readable|nullable|string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH,
                'reason' => 'required|string|max:500',
                'evidence' => 'required_if:mode,unreadable|nullable|string|max:500',
                'request_key' => 'required|uuid',
                'badge_code' => ['required_if:mode,unreadable', 'prohibited_unless:mode,unreadable', ...StationBadgeAccess::CODE_RULES],
                'quality_method' => 'required_if:mode,unreadable|prohibited_unless:mode,unreadable|in:pin,password',
                'quality_credential' => 'required_if:mode,unreadable|prohibited_unless:mode,unreadable|string|max:512',
            ],
            'station-terminal.exceptions.open' => [
                'operation' => 'required|uuid',
                'category' => ['required', 'in:'.implode(',', ExecutionStationException::CATEGORIES)],
                'description' => 'required|string|max:1500',
                'pause_clock' => 'sometimes|boolean',
                'unit_code_input' => 'nullable|string|max:128',
                'unit' => 'required_with:step,cycle,release|nullable|integer|min:1',
                'step' => 'required_with:unit,cycle,release|integer|min:1',
                'cycle' => 'required_with:unit,step,release|integer|min:1',
                'release' => 'required_with:unit,step,cycle|integer|min:1',
            ],
            'station-terminal.exceptions.resolve' => [
                'operation' => 'required|uuid',
                'resolution_note' => 'nullable|string|max:1500',
                'resume_clock' => 'sometimes|boolean',
            ],
            'station-terminal.sop-media' => [
                'order' => 'required|integer|min:1', 'step' => 'required|integer|min:1',
                'unit' => 'nullable|integer|min:1', 'thumb' => 'sometimes|boolean',
            ],
            'station-terminal.secondary-sign.identify', 'station-terminal.secondary-sign.execute' => $this->secondaryRules(),
            'station-terminal.work' => [
                'unit' => 'required_with:step,cycle,release|integer|min:1',
                'step' => 'required_with:cycle,release|integer|min:1',
                'cycle' => 'required_with:step,release|integer|min:1',
                'release' => 'required_with:step,cycle|integer|min:1',
                'order_id' => 'nullable|integer|min:1',
            ],
            default => $this->actionRules(),
        };
    }

    private function secondaryRules(): array
    {
        $context = ['unit_id' => 'required|integer|min:1', 'step' => 'sometimes|integer|min:1',
            'cycle' => 'sometimes|integer|min:1', 'release' => 'sometimes|integer|min:1',
            'action_id' => 'sometimes|string|max:48'];
        if ($this->routeIs('station-terminal.secondary-sign.identify')) {
            return $context + [
                'kind' => 'required|in:ipqc,supervisor,fqc', 'method' => 'required|in:badge,username',
                'badge_code' => ['required_if:method,badge', 'prohibited_unless:method,badge', ...StationBadgeAccess::CODE_RULES],
                'username' => 'required_if:method,username|prohibited_unless:method,username|string|max:255',
            ];
        }

        return $context + [
            'challenge' => 'required|string|max:4096', 'operation' => 'sometimes|uuid',
            'quality_method' => 'required|in:pin,password', 'quality_credential' => 'required|string|max:512',
            'checks' => 'sometimes|array|list|max:100', 'checks.*' => 'required|string|max:200|distinct:strict',
            'items' => 'sometimes|array|list|min:1|max:100',
        ] + array_diff_key(InspectionActionRequest::actionRules('inspection_record'), ['inspector_role' => true]);
    }

    private function actionRules(): array
    {
        $kind = $this->input('kind');
        abort_unless(is_string($kind), 404);
        $id = 'required|integer|min:1';
        $context = ['unit' => $id, 'step' => $id, 'cycle' => $id, 'release' => $id];
        $checks = ['checks' => 'present|array|list|max:100', 'checks.*' => 'required|string|max:200|distinct:strict'];
        $reason = 'required|string|max:1500';
        $inspection = InspectionActionRequest::actionRules($kind);
        if ($kind === 'inspection_sign' && $this->input('role') === 'mutual') {
            $inspection = [...$inspection, ...InspectionActionRequest::terminalMutualRules()];
        }
        $rules = $inspection !== null ? [...$context, ...$inspection] : match ($kind) {
            'preparation' => ['order_id' => $id, 'release' => $id, 'preparation' => 'required|string|max:48',
                'continuation_token' => 'sometimes|string|max:4096'],
            'issue_label', 'launch_process' => ['order_id' => $id, 'release' => $id,
                'code' => ['sometimes', 'nullable', 'string', 'max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH]],
            'material' => [...$context, 'code' => 'required|string|max:100', 'quantity' => 'required|numeric|decimal:0,4|min:0.0001|max:999999999',
                'substitute_approval_id' => 'sometimes|nullable|integer|min:1'],
            'cancel_misscan' => [...$context, 'reason' => 'sometimes|nullable|string|max:500'],
            'unbind_mistake' => [...$context, 'component_id' => $id, 'reason' => 'sometimes|nullable|string|max:500'],
            'store' => [...$context, 'code' => 'required|string|max:100'],
            'manual', 'legacy_manual' => [...$context, ...$checks, 'records' => 'sometimes|array|max:16', 'records.*' => 'required|string|max:250'],
            'legacy_feeders' => [...$context, 'feeders' => 'required|array|max:16', 'feeders.*' => 'required|string|max:100'],
            'stock_feeders' => [...$context, 'stock_feeders' => 'required|array|max:16', 'stock_feeders.*' => 'required|array|max:20',
                'stock_feeders.*.*' => 'required|string|max:32'],
            'ipqc' => [...$context, 'passed' => 'required|boolean', 'reason' => $reason],
            'test_match' => [...$context, 'run_key' => 'required|string|max:120'],
            'test_review' => [...$context, 'report' => $id, 'reason' => $reason],
            'fqc_prepare', 'fqc' => [...$context, ...$checks],
            'timed', 'sign', 'test_open', 'test_start', 'continue', 'cancel_finish' => $context,
            default => abort(404),
        };

        return ['operation' => 'required|uuid', ...$rules, 'kind' => 'required|string'];
    }
}
