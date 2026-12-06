<?php

namespace App\Http\Requests\Web\Operator;

use App\Services\Execution\StationBadgeAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class StationBadgeScanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() === null;
    }

    protected function failedAuthorization(): void
    {
        throw new HttpResponseException(response()->json(['message' => '请先退出个人登录，然后在工位刷卡。'], 403, ['Cache-Control' => 'private, no-store']));
    }

    public function rules(): array
    {
        return [
            'code' => ['required', ...StationBadgeAccess::CODE_RULES],
            'intent' => ['required', 'in:auto,enter,leave'],
            'revision' => ['required', 'integer', 'min:0', 'max:2147483647'],
        ];
    }
}
