<?php

namespace App\Services\Execution;

use Illuminate\Support\Facades\Validator;

class InspectionDefinition
{
    public const KIND = 'inspection_sheet';

    private const SIGNS = 'in:none,self,mutual,both';

    public static function rules(string $path): array
    {
        $item = $path.'.items.*';

        return [
            $path.'.title' => 'nullable|string|max:120',
            $path.'.sign_policy' => 'sometimes|'.self::SIGNS,
            $path.'.self_role' => 'nullable|string|max:100',
            $path.'.mutual_role' => 'nullable|string|max:100',
            $path.'.mutual_craft' => 'nullable|integer|min:1',
            $path.'.mutual_reauth' => 'sometimes|boolean',
            $path.'.items' => 'sometimes|array|list|min:1|max:100',
            $item => 'required|array:id,label,type,unit,min,max,precision,options,ok_values,required,photo_policy,sign_policy',
            $item.'.id' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,39}$/'],
            $item.'.label' => 'required|string|max:200',
            $item.'.type' => 'required|in:numeric,boolean,enum,text',
            $item.'.unit' => 'nullable|string|max:32',
            $item.'.min' => ['nullable', 'numeric', self::exactDecimalRule(...)],
            $item.'.max' => ['nullable', 'numeric', self::exactDecimalRule(...)],
            $item.'.precision' => 'nullable|integer|between:0,6',
            $item.'.options' => 'sometimes|array|list|min:1|max:100',
            $item.'.options.*' => 'required|string|max:200',
            $item.'.ok_values' => 'sometimes|array|list|min:1|max:100',
            $item.'.ok_values.*' => 'required|string|max:200',
            $item.'.required' => 'required|boolean',
            $item.'.photo_policy' => 'sometimes|in:none,optional,required,required_on_ng',
            $item.'.sign_policy' => 'sometimes|'.self::SIGNS,
        ];
    }

    public static function freeze(array $data): array
    {
        $params = Validator::make(['sheet' => $data], [
            ...self::rules('sheet'),
            'sheet.title' => 'required|string|max:120',
            'sheet.items' => 'required|array|list|min:1|max:100',
        ])->validate()['sheet'];
        $ids = [];
        foreach ($params['items'] as &$item) {
            Execution::require(! isset($ids[$item['id']]), 'Inspection item IDs must be unique within a sheet.');
            $ids[$item['id']] = true;
            $item['required'] = (bool) $item['required'];
            $item['photo_policy'] ??= 'none';
            $item['sign_policy'] ??= 'none';
            if ($item['type'] === 'numeric') {
                $item['precision'] = (int) ($item['precision'] ?? 6);
                foreach (['min', 'max'] as $limit) {
                    $item[$limit] = isset($item[$limit]) ? self::decimal($item[$limit], 6) : null;
                }
                Execution::require(! isset($item['min'], $item['max']) || self::scaled($item['min']) <= self::scaled($item['max']),
                    'The inspection minimum must be at or below the maximum.');
            } else {
                Execution::require(! isset($item['min']) && ! isset($item['max']) && ! isset($item['precision']),
                    'Only numeric inspection items can define limits or precision.');
            }
            if ($item['type'] === 'enum') {
                $options = $item['options'] ?? [];
                $ok = $item['ok_values'] ?? [];
                Execution::require($options !== [] && $ok !== [] && ! array_diff($ok, $options)
                    && count($options) === count(array_unique($options)) && count($ok) === count(array_unique($ok)),
                    'Enum items need unique options and accepted values drawn from those options.');
            } else {
                Execution::require(! isset($item['options']) && ! isset($item['ok_values']), 'Only enum inspection items can define options.');
            }
            ksort($item);
        }
        unset($item);
        $params['sign_policy'] ??= 'none';
        $params['mutual_reauth'] = (bool) ($params['mutual_reauth'] ?? false);
        if (isset($params['mutual_craft'])) {
            $params['mutual_craft'] = (int) $params['mutual_craft'];
        }
        ksort($params);

        return $params;
    }

    public static function roles(array $sheet): array
    {
        $policies = [...array_column($sheet['items'], 'sign_policy'), $sheet['sign_policy']];

        return array_values(array_filter(['self', 'mutual'], fn ($role) => in_array($role, $policies, true) || in_array('both', $policies, true)));
    }

    public static function decimal(mixed $value, int $precision): string
    {
        $input = is_int($value) || is_string($value) ? (string) $value : '';
        Execution::require((bool) preg_match('/^(-?)([0-9]{1,12})(?:\.([0-9]{1,6}))?$/D', $input, $parts)
            && strlen($parts[3] ?? '') <= $precision, 'Enter an inspection number within the configured decimal precision.');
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
            $fail('Send fractional inspection numbers as decimal strings.');
        }
    }
}
