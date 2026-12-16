<?php

namespace App\Http\Requests\Api\Mes\Execution;

use App\Services\Execution\Execution;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\UnitShortageService;
use App\Support\UnitSerialisation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UnitShortageRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        if (! $actor || $actor->isWorkstationAccount() || $actor->force_password_change) {
            return false;
        }
        $terminal = $this->attributes->has('stationTerminal');
        if ($terminal) {
            abort_unless(filled($this->header('X-Station-Session')), 401);
        }
        $operate = Execution::can($actor, Execution::OPERATE);
        $supervise = UnitShortageService::canAuthorize($actor);

        return match ($this->route()->getActionMethod()) {
            'readiness', 'index' => $operate || $supervise || (! $terminal && ($actor->can('view work orders')
                || Execution::can($actor, Execution::FINAL) || Execution::can($actor, Execution::MATERIAL_SIGN))),
            'resolve' => $operate || (! $terminal && $supervise),
            'authorize', 'cancel' => $supervise || ($terminal && $operate),
            default => false,
        };
    }

    protected function prepareForValidation(): void
    {
        $aliases = ['step_no' => $this->input('step')] + match ($this->route()->getActionMethod()) {
            'authorize' => [
                'material_revision' => $this->input('revision'),
                'qty_short' => $this->input('qty', $this->input('quantity')),
            ],
            'resolve' => ['scanned_identifier' => $this->input('identifier', $this->input('code', $this->input('lot')))],
            'index' => ['status' => $this->input('scope')],
            default => [],
        };
        $this->mergeIfMissing(array_filter($aliases, fn ($value) => $value !== null));
    }

    public function rules(): array
    {
        $method = $this->route()->getActionMethod();
        $terminal = $this->attributes->has('stationTerminal');
        $id = 'integer|min:1|max:9007199254740991';
        $quantity = 'required|numeric|decimal:0,4|min:0.0001|max:999999999';
        $reason = 'required|string|max:1500';
        $unitId = ($terminal && in_array($method, ['authorize', 'index'], true) ? 'required|' : 'sometimes|').$id;
        if ($method === 'readiness') {
            return [];
        }
        if ($method === 'index') {
            return ['unit_id' => $unitId, 'status' => $terminal ? 'sometimes|in:open' : 'sometimes|in:open,all'];
        }
        $secondary = $terminal && in_array($method, ['authorize', 'cancel'], true) && ! UnitShortageService::canAuthorize($this->user());
        $credential = $secondary ? 'required' : 'prohibited';

        return [
            'unit_id' => $unitId, 'station_id' => 'nullable|'.$id, 'operation' => 'sometimes|uuid',
            'step_no' => ($method === 'authorize' ? 'required|' : 'sometimes|').$id,
            'cycle' => 'sometimes|'.$id, 'release' => 'sometimes|'.$id,
            'badge_code' => [$credential, ...StationBadgeAccess::CODE_RULES],
            'quality_method' => $credential.'|in:pin,password',
            'quality_credential' => $credential.'|string|max:512',
            ...match ($method) {
                'authorize' => [
                    'material_id' => 'required|'.$id, 'material_revision' => 'nullable|string|max:80',
                    'qty_short' => $quantity, 'kind' => 'required|in:missing_material,deferred_sn', 'reason' => $reason,
                ],
                'resolve' => [
                    'scanned_identifier' => 'required|string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH,
                    'quantity' => $quantity, 'substitute_approval_id' => 'nullable|'.$id,
                ],
                'cancel' => ['reason' => $reason],
            },
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if (array_intersect(['badge_code', 'signer_badge', 'quality_credential'], array_keys($this->query()))) {
                $validator->errors()->add('badge_code', '工牌和个人凭据只能通过请求正文提交。');
            }
        }];
    }

    public function messages(): array
    {
        return [
            'unit_id.*' => '请选择有效的设备。', 'station_id.*' => '请选择有效的工位。',
            'operation.*' => '请提供有效的操作编号。', 'step_no.*' => '请选择有效的工序。',
            'cycle.*' => '请提供有效的工序轮次。', 'release.*' => '请提供有效的锁版编号。',
            'material_id.*' => '请选择有效的物料。', 'material_revision.*' => '物料版本须为不超过 80 字的文本。',
            'qty_short.*' => '放行数量须大于零，最多保留四位小数。', 'quantity.*' => '补料数量须大于零，最多保留四位小数。',
            'kind.*' => '请选择欠料或待补录 SN。', 'reason.*' => '请填写原因，最多 1500 字。',
            'scanned_identifier.*' => '请扫描有效的物料批次或零件 SN。', 'substitute_approval_id.*' => '请选择有效的替代批准。',
            'status.*' => '请选择有效的欠料查询范围。',
            'badge_code.*' => '请刷主管或质量人员的有效工牌。', 'quality_method.*' => '请选择个人 PIN 或密码。',
            'quality_credential.*' => '请输入次签人的个人 PIN 或密码。', 'prohibited' => '本操作不接受次签凭据。',
        ];
    }
}
