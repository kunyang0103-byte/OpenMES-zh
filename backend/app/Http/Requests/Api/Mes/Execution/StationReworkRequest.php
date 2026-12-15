<?php

namespace App\Http\Requests\Api\Mes\Execution;

use App\Services\Execution\Execution;
use App\Support\UnitSerialisation;

class StationReworkRequest extends ExecutionRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor && $actor->isUserAccount() && ! $actor->force_password_change
            && $this->attributes->has('stationTerminal') && Execution::can($actor, Execution::OPERATE);
    }

    /** ExecutionReceipt also validates a replay through the shared ExecutionRequest. */
    public static function fields(string $command): array
    {
        $id = 'integer|min:1|max:9007199254740991';
        $identifier = 'string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH;

        return [
            'unit_id' => 'required_without:scanned_unit|nullable|'.$id,
            'scanned_unit' => ($command === 'rework-claim' ? 'required|' : 'nullable|').$identifier,
            'station_id' => 'nullable|'.$id, 'rework_id' => 'nullable|'.$id,
            'step' => 'nullable|'.$id, 'cycle' => 'nullable|'.$id, 'release' => 'nullable|'.$id,
            'reason' => ($command === 'rework-repair' ? 'required' : 'nullable').'|string|max:1500',
        ];
    }

    public function messages(): array
    {
        return [
            'unit_id.*' => '请选择待返工的设备或扫描整机条码。',
            'scanned_unit.*' => '请扫描有效的整机条码。',
            'station_id.*' => '请确认终端绑定工位。',
            'rework_id.*' => '请确认返工单编号。',
            'step.*' => '请确认返工工序。',
            'cycle.*' => '请确认返工周期。',
            'release.*' => '请确认工艺版本。',
            'reason.*' => '请填写返工和换件情况，最多 1500 个字符。',
        ];
    }
}
