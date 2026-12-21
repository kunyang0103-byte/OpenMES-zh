<?php

namespace App\Services\Execution;

use Illuminate\Support\Facades\Validator;

class InspectionDefinition
{
    public const KIND = 'inspection_sheet';

    private const SIGNS = 'in:none,self,mutual,both';

    public static function rules(string $path, bool $draft = false): array
    {
        $item = $path.'.items.*';
        $numeric = $draft ? ['nullable', self::draftScalarRule(...)] : ['nullable', 'numeric', self::exactDecimalRule(...)];

        return [
            $path.'.title' => 'nullable|string|max:120',
            $path.'.sign_policy' => 'sometimes|'.self::SIGNS,
            $path.'.self_role' => 'nullable|string|max:100',
            $path.'.mutual_role' => 'nullable|string|max:100',
            $path.'.mutual_craft' => 'nullable|integer|min:1',
            $path.'.mutual_reauth' => 'sometimes|boolean',
            $path.'.supervisor_sign' => 'sometimes|boolean',
            $path.'.items' => $draft ? 'sometimes|nullable|array|list|max:100' : 'sometimes|array|list|min:1|max:100',
            $item => 'required|array:id,label,type,unit,min,max,min_inclusive,max_inclusive,nominal,tolerance,standard,method,category,ipqc_verify,precision,options,ok_values,required,photo_policy,sign_policy',
            $item.'.id' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,39}$/'],
            $item.'.label' => $draft ? 'nullable|string|max:200' : 'required|string|max:200',
            $item.'.type' => 'required|in:numeric,boolean,enum,text',
            $item.'.unit' => 'nullable|string|max:32',
            $item.'.min' => $numeric,
            $item.'.max' => $numeric,
            $item.'.min_inclusive' => 'sometimes|boolean',
            $item.'.max_inclusive' => 'sometimes|boolean',
            $item.'.nominal' => $numeric,
            $item.'.tolerance' => $draft
                ? $numeric
                : ['nullable', 'numeric', 'min:0', self::exactDecimalRule(...)],
            $item.'.standard' => 'nullable|string|max:500',
            $item.'.method' => 'nullable|string|max:200',
            $item.'.category' => 'nullable|string|max:100',
            $item.'.ipqc_verify' => 'sometimes|boolean',
            $item.'.precision' => 'nullable|integer|between:0,6',
            $item.'.options' => $draft ? 'sometimes|nullable|array|list|max:100' : 'sometimes|array|list|min:1|max:100',
            $item.'.options.*' => $draft ? 'nullable|string|max:200' : 'required|string|max:200',
            $item.'.ok_values' => $draft ? 'sometimes|nullable|array|list|max:100' : 'sometimes|array|list|min:1|max:100',
            $item.'.ok_values.*' => $draft ? 'nullable|string|max:200' : 'required|string|max:200',
            $item.'.required' => ($draft ? 'sometimes' : 'required').'|boolean',
            $item.'.photo_policy' => 'sometimes|in:none,optional,required,required_on_ng',
            $item.'.sign_policy' => 'sometimes|'.self::SIGNS,
        ];
    }

    public static function messages(string $path): array
    {
        $item = $path.'.items.*';
        $numeric = '数值型检验项的下限、上限、标称值与公差须填写纯数字（单位请填在“单位”栏）。';
        $precision = '小数位数须为 0 至 6 之间的整数。';

        return [
            $path.'.title.required' => '请填写检验表标题。',
            $path.'.items.required' => '请至少添加一项过程检验项目。',
            $path.'.items.min' => '请至少添加一项过程检验项目。',
            $item.'.label.required' => '请填写检验项名称，或删除空的检验项。',
            $item.'.min.numeric' => $numeric,
            $item.'.max.numeric' => $numeric,
            $item.'.nominal.numeric' => $numeric,
            $item.'.tolerance.numeric' => $numeric,
            $item.'.tolerance.min' => '数值型检验项的公差不能为负数。',
            $item.'.precision.integer' => $precision,
            $item.'.precision.between' => $precision,
            $item.'.options.min' => '枚举型检验项须至少保留一个枚举选项。',
            $item.'.options.*.required' => '请填写枚举选项内容，或删除空选项。',
            $item.'.ok_values.min' => '请选择有效的枚举合格值。',
            $item.'.ok_values.*.required' => '请选择有效的枚举合格值。',
        ];
    }

    public static function freeze(array $data): array
    {
        $params = Validator::make(['sheet' => $data], [
            ...self::rules('sheet'),
            'sheet.title' => 'required|string|max:120',
            'sheet.items' => 'required|array|list|min:1|max:100',
        ], self::messages('sheet'))->validate()['sheet'];
        $ids = [];
        foreach ($params['items'] as &$item) {
            Execution::require(! isset($ids[$item['id']]), '同一检验表内的检验项标识不可重复。');
            $ids[$item['id']] = true;
            $item['required'] = (bool) $item['required'];
            $item['photo_policy'] ??= 'none';
            $item['sign_policy'] ??= 'none';
            foreach (['min_inclusive' => true, 'max_inclusive' => true, 'ipqc_verify' => false] as $field => $default) {
                if ((bool) ($item[$field] ?? $default) === $default) {
                    unset($item[$field]);
                } else {
                    $item[$field] = ! $default;
                }
            }
            foreach (['nominal', 'tolerance', 'standard', 'method', 'category'] as $field) {
                if (! isset($item[$field])) {
                    unset($item[$field]);
                }
            }
            if (isset($item['unit']) && trim((string) $item['unit']) === '') {
                unset($item['unit']);
            }
            if ($item['type'] === 'boolean') {
                Execution::require(! filled($item['unit'] ?? null), '布尔型检验项不可配置计量单位。');
            }
            if ($item['type'] === 'numeric') {
                $item['precision'] = (int) ($item['precision'] ?? 6);
                self::freezeLimits($item);
            } else {
                Execution::require(! array_filter(array_intersect_key($item, array_flip(
                    ['min', 'max', 'precision', 'nominal', 'tolerance', 'min_inclusive', 'max_inclusive']
                )), fn ($value) => $value !== null),
                    '仅数值型检验项可配置上下限、公差或小数位数。');
            }
            if ($item['type'] === 'enum') {
                $options = $item['options'] ?? [];
                $ok = $item['ok_values'] ?? [];
                Execution::require($options !== [] && $ok !== [] && ! array_diff($ok, $options)
                    && count($options) === count(array_unique($options)) && count($ok) === count(array_unique($ok)),
                    '枚举检验项须配置不重复的选项，并至少勾选一个有效合格值。');
            } else {
                Execution::require(! isset($item['options']) && ! isset($item['ok_values']), '仅枚举型检验项可配置枚举选项。');
            }
            ksort($item);
        }
        unset($item);
        $params['sign_policy'] ??= 'none';
        $params['mutual_reauth'] = (bool) ($params['mutual_reauth'] ?? false);
        if ($params['supervisor_sign'] ?? false) {
            $params['supervisor_sign'] = true;
        } else {
            unset($params['supervisor_sign']);
        }
        if (isset($params['mutual_craft'])) {
            $params['mutual_craft'] = (int) $params['mutual_craft'];
        }
        ksort($params);

        return $params;
    }

    private static function freezeLimits(array &$item): void
    {
        foreach (['nominal', 'tolerance'] as $field) {
            if (isset($item[$field])) {
                $item[$field] = self::decimal($item[$field], 6);
            }
        }
        $nominal = isset($item['nominal']) ? self::scaled($item['nominal']) : null;
        if ($nominal !== null && isset($item['tolerance'])) {
            $tolerance = self::scaled($item['tolerance']);
            $item['min'] ??= self::formatScaled($nominal - $tolerance);
            $item['max'] ??= self::formatScaled($nominal + $tolerance);
        }
        foreach (['min', 'max'] as $limit) {
            $item[$limit] = isset($item[$limit]) ? self::decimal($item[$limit], 6) : null;
        }
        $min = isset($item['min']) ? self::scaled($item['min']) : null;
        $max = isset($item['max']) ? self::scaled($item['max']) : null;
        if ($min !== null && $max !== null) {
            $inclusive = ($item['min_inclusive'] ?? true) && ($item['max_inclusive'] ?? true);
            Execution::require($min < $max || ($inclusive && $min === $max), $inclusive
                ? '检验项下限不能大于上限。'
                : '不包含边界时，检验项下限必须小于上限。');
        }
        if ($nominal !== null) {
            $aboveMin = $min === null || $nominal > $min || ($nominal === $min && ($item['min_inclusive'] ?? true));
            $belowMax = $max === null || $nominal < $max || ($nominal === $max && ($item['max_inclusive'] ?? true));
            Execution::require($aboveMin && $belowMax, '数值型检验项的标称值必须位于上下限范围内。');
        }
    }

    public static function roles(array $sheet): array
    {
        $policies = [...array_column($sheet['items'], 'sign_policy'), $sheet['sign_policy']];

        $roles = array_values(array_filter(['self', 'mutual'], fn ($role) => in_array($role, $policies, true) || in_array('both', $policies, true)));
        if ($sheet['supervisor_sign'] ?? false) {
            $roles[] = 'supervisor';
        }

        return $roles;
    }

    public static function decimal(mixed $value, int $precision): string
    {
        $input = is_int($value) || is_string($value) ? (string) $value : '';
        Execution::require((bool) preg_match('/^(-?)([0-9]{1,12})(?:\.([0-9]{1,6}))?$/D', $input, $parts)
            && strlen($parts[3] ?? '') <= $precision, '请输入符合小数位数要求的纯数字。');
        $whole = ltrim($parts[2], '0') ?: '0';
        $decimal = $whole.'.'.str_pad($parts[3] ?? '', 6, '0');

        return self::scaled($decimal) === 0 ? $decimal : $parts[1].$decimal;
    }

    public static function scaled(string $value): int
    {
        return (int) str_replace('.', '', $value);
    }

    public static function formatScaled(int $value): string
    {
        $magnitude = abs($value);

        return ($value < 0 ? '-' : '').intdiv($magnitude, 1_000_000).'.'.str_pad((string) ($magnitude % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    public static function exactDecimalRule(string $attribute, mixed $value, \Closure $fail): void
    {
        if (is_float($value)) {
            $fail('数值型检验项的小数请以文本数字形式提交。');
        }
    }

    private static function draftScalarRule(string $attribute, mixed $value, \Closure $fail): void
    {
        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && mb_strlen($value) <= 64)) {
            $fail('检验限值须为数字或不超过 64 个字符的文本。');
        }
    }
}
