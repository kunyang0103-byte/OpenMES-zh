<?php

namespace App\Http\Requests\Api\Mes\Execution;

use App\Services\Execution\Execution;
use App\Services\Execution\StationBadgeAccess;
use Illuminate\Validation\Validator;

class StationSnEscapeRequest extends ExecutionRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        $terminal = $this->attributes->get('stationTerminal');

        return $actor?->isUserAccount() && ! $actor->force_password_change && Execution::can($actor, Execution::OPERATE)
            && $terminal && $terminal->tenant_id === $actor->tenant_id && $terminal->active_user_id === $actor->id
            && filled($terminal->session_id) && $terminal->session_id === $this->header('X-Station-Session');
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        if (! $this->isMethodSafe()) {
            $this->mergeIfMissing([
                'lot_id' => $this->input('material_lot_id'),
                'serial_no' => $this->input('code', $this->input('serial', $this->input('sn'))),
            ]);
        }
    }

    public function rules(): array
    {
        return $this->isMethodSafe() ? [] : [
            ...self::fields($this->command()), 'operation' => 'sometimes|uuid', 'focus' => 'sometimes|array:unit,step,cycle,release',
        ];
    }

    public function after(): array
    {
        return [...parent::after(), function (Validator $validator) {
            if (array_intersect(['badge_code', 'signer_badge', 'quality_credential'], array_keys($this->query()))) {
                $validator->errors()->add('badge_code', '工牌和个人凭据只能通过请求正文提交。');
            }
        }];
    }

    public static function fields(string $command): array
    {
        $id = 'integer|min:1|max:9007199254740991';
        $focus = [
            'unit_id' => 'required|'.$id, 'step' => 'required|'.$id,
            'cycle' => 'required|'.$id, 'release' => 'required|'.$id,
            'station_id' => 'nullable|'.$id, 'lot_id' => 'nullable|'.$id, 'material_id' => 'nullable|'.$id,
        ];
        if ($command === 'jit-register') {
            return $focus + ['serial_no' => 'required|string|max:100'];
        }

        return $focus + [
            'serial_no' => 'prohibited', 'kind' => 'sometimes|in:supervisor,ipqc',
            'badge_code' => ['required_with:quality_method,quality_credential', ...StationBadgeAccess::CODE_RULES],
            'quality_method' => 'required_with:badge_code,quality_credential|in:pin,password',
            'quality_credential' => 'required_with:badge_code,quality_method|string|max:512',
        ];
    }

    public function messages(): array
    {
        return [
            'unit_id.*' => '请确认当前设备。', 'station_id.*' => '请确认当前工位。',
            'step.*' => '请确认当前工序。', 'cycle.*' => '请确认当前工序轮次。', 'release.*' => '请确认工单版本。',
            'focus.*' => '请确认设备和工序信息。', 'operation.*' => '操作编号无效，请刷新工位后重试。',
            'lot_id.*' => '请选择有效的来源批次。', 'material_id.*' => '请选择有效的核心件物料。',
            'serial_no.prohibited' => '自动生成标签时无须填写序列号。',
            'serial_no.*' => '请扫描零件序列号，最多 100 个字符。',
            'kind.*' => '请选择主管或质量员次签。', 'badge_code.*' => '请刷有效的次签人工牌。',
            'quality_method.*' => '请选择次签人的个人 PIN 或密码。', 'quality_credential.*' => '请输入次签人的个人 PIN 或密码。',
        ];
    }
}
