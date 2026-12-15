<?php

namespace App\Http\Requests\Api\Mes\Execution;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Models\ScrapReason;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\InspectionPermissions;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class QualityAnalyticsRequest extends FormRequest
{
    use RespondsWithMesJson;

    public const DUPLICATE_CODE = '报废原因编码已存在，请使用其他编码。';

    public function authorize(): bool
    {
        $actor = $this->user();
        if (! $actor || $actor->isWorkstationAccount() || $actor->hasRole(ShippedUnitTrace::ROLE) || $actor->force_password_change) {
            return false;
        }
        if (! $this->isMethodSafe()) {
            return $this->canManageReasons();
        }

        return $actor->hasAnyRole(['Admin', 'Supervisor'])
            || $this->canManageReasons()
            || $actor->hasAnyPermission([Execution::QUALITY, Execution::FINAL, Execution::SUPERVISE, ...InspectionPermissions::ALL]);
    }

    public function canManageReasons(): bool
    {
        $actor = $this->user();

        return $actor->tenant_id === null && ($actor->hasRole('Admin') || $actor->checkPermissionTo('manage system settings'));
    }

    protected function failedAuthorization(): void
    {
        $message = ! $this->isMethodSafe() && $this->user()?->tenant_id !== null
            ? '多租户模式下共享报废原因字典为只读，仅单工厂或平台全局管理员可维护。'
            : '无权访问此质量统计或维护报废原因。';

        throw new HttpResponseException($this->fail('FORBIDDEN', $message, 403));
    }

    protected function prepareForValidation(): void
    {
        if ($this->routeIs('mes.execution.quality-analytics.overview')) {
            $today = CarbonImmutable::today();
            $this->mergeIfMissing(['from' => $today->subDays(29)->toDateString(), 'to' => $today->toDateString()]);
        }
    }

    public function rules(): array
    {
        if ($this->routeIs('mes.execution.quality-analytics.overview')) {
            return [
                'from' => 'bail|required|date_format:Y-m-d',
                'to' => 'bail|required|date_format:Y-m-d',
                'line_id' => ['bail', 'nullable', 'integer', 'min:1',
                    Rule::exists('lines', 'id')->where('tenant_id', $this->user()->tenant_id)->withoutTrashed()],
            ];
        }
        if ($this->isMethodSafe()) {
            return [
                'q' => 'nullable|string|max:120',
                'category' => ['nullable', Rule::in(ScrapReason::CATEGORIES)],
                'is_active' => 'nullable|in:0,1,true,false',
                'per_page' => 'sometimes|integer|between:1,100',
                'page' => 'sometimes|integer|between:1,2147483647',
            ];
        }
        if (! $this->routeIs('mes.execution.quality-analytics.scrap-reasons.store', 'mes.execution.quality-analytics.scrap-reasons.update')) {
            return [];
        }

        $unique = Rule::unique('scrap_reasons', 'code')->withoutTrashed();
        $required = ['required'];
        if ($this->route('scrapReason') !== null) {
            $unique->ignore((int) $this->route('scrapReason'));
            $required = ['sometimes', 'required'];
        }

        return [
            'code' => ['bail', ...$required, 'string', 'max:20', $unique],
            'name' => [...$required, 'string', 'max:255'],
            'category' => [...$required, Rule::in(ScrapReason::CATEGORIES)],
            'description' => 'nullable|string|max:2000',
            'sort_order' => 'sometimes|integer|between:0,32767',
            'is_active' => 'sometimes|boolean',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($this->routeIs('mes.execution.quality-analytics.overview') && $validator->errors()->isEmpty()) {
                $from = CarbonImmutable::parse($this->input('from'));
                $to = CarbonImmutable::parse($this->input('to'));
                if ($to->lt($from)) {
                    $validator->errors()->add('to', '结束日期不能早于开始日期。');
                } elseif ($from->addDays(366)->lte($to)) {
                    $validator->errors()->add('to', '统计区间含首尾日期最多为 366 天。');
                }
            }
            if ($this->isMethodSafe()) {
                return;
            }
            $fields = array_diff(array_keys($this->all()), ['_token']);
            $accepted = array_keys($validator->getRules());
            foreach (array_diff($fields, $accepted) as $field) {
                $validator->errors()->add($field, '不支持此字段。');
            }
            if ($this->routeIs('mes.execution.quality-analytics.scrap-reasons.update') && ! array_intersect($fields, $accepted)) {
                $validator->errors()->add('_', '请至少提供一个需要更新的字段。');
            }
        }];
    }

    public function messages(): array
    {
        return [
            'from.*' => '请填写有效的开始日期（年-月-日）。',
            'to.*' => '请填写有效的结束日期（年-月-日）。',
            'line_id.*' => '请选择本工厂的有效产线。',
            'q.*' => '搜索内容最多为 120 个字符。',
            'page.*' => '页码无效。',
            'per_page.*' => '每页条数应为 1 至 100 的整数。',
            'code.unique' => self::DUPLICATE_CODE,
            'code.*' => '请填写报废原因编码，最多 20 个字符。',
            'name.*' => '请填写报废原因名称，最多 255 个字符。',
            'category.*' => '请选择有效的 5M 分类。',
            'description.*' => '说明最多为 2000 个字符。',
            'sort_order.*' => '排序号应为 0 至 32767 的整数。',
            'is_active.*' => '请选择有效的启用状态。',
        ];
    }
}
