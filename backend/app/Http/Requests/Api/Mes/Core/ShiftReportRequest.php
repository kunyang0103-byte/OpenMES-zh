<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Support\UnitSerialisation;

class ShiftReportRequest extends CoreRequest
{
    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'mes.core.corrections.store' => [
                'serial' => 'required_without:serial_unit_id|string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH.'|prohibits:serial_unit_id',
                'serial_unit_id' => 'required_without:serial|integer|min:1',
                'pass_id' => 'required|integer|min:1',
                'kind' => 'required|in:person,equipment',
                'user_id' => 'nullable|integer|min:1|prohibited_if:kind,equipment',
                'segment_id' => 'nullable|integer|min:1',
                'started_at' => 'required|date',
                'ended_at' => 'required|date|after:started_at',
                'reason' => 'required|string|max:1000',
            ],
            'mes.core.corrections.approve' => ['note' => 'sometimes|required|string|max:1000'],
            'mes.core.shift-time', 'mes.core.shift-time.export' => [
                'line_id' => 'required|integer|min:1',
                'business_date' => 'required_without:date|date_format:Y-m-d',
                'date' => 'sometimes|date_format:Y-m-d|prohibits:business_date',
                'shift_id' => 'sometimes|integer|min:1',
                'shift' => 'sometimes|string|max:64|prohibits:shift_id',
                ...($this->routeIs('mes.core.shift-time.export') ? ['format' => 'sometimes|in:xlsx,csv'] : []),
            ],
        };
    }

    public function attributes(): array
    {
        return ['format' => '导出格式', 'business_date' => '生产日期', 'date' => '生产日期', 'line_id' => '产线', 'shift_id' => '班次', 'shift' => '班次'];
    }
}
