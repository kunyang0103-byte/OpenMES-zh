<?php

namespace App\Services\Execution\Testing;

use App\Services\Execution\Execution;
use App\Services\Traceability\TestLog\TestRun;
use Illuminate\Support\Facades\Validator;

class TestReportPolicy
{
    public static function configured(array $step): bool
    {
        return ! empty($step['test_report']);
    }

    public static function rules(string $prefix): array
    {
        return [
            $prefix => 'nullable|array:mode,min_reports,measurements',
            $prefix.'.mode' => 'sometimes|required|in:device,manual',
            $prefix.'.min_reports' => 'sometimes|required|integer|min:1|max:20',
            $prefix.'.measurements' => 'sometimes|array|max:50',
            $prefix.'.measurements.*' => 'array:id,unit,min,max',
            $prefix.'.measurements.*.id' => 'required|string|max:100',
            $prefix.'.measurements.*.unit' => 'nullable|string|max:30',
            $prefix.'.measurements.*.min' => 'nullable|numeric',
            $prefix.'.measurements.*.max' => 'nullable|numeric',
        ];
    }

    public static function freeze(array $policy): array
    {
        $value = Validator::make(['policy' => $policy], self::rules('policy'))->validate()['policy'];
        Execution::require(isset($value['mode']), '请指定设备上报或获准手录。');
        $measurements = [];
        foreach ($value['measurements'] ?? [] as $item) {
            $id = trim($item['id']);
            $unit = trim($item['unit'] ?? '');
            $min = isset($item['min']) ? (float) $item['min'] : null;
            $max = isset($item['max']) ? (float) $item['max'] : null;
            Execution::require($id !== '' && ! isset($measurements[$id]), '测项标识须填写且不可重复。');
            Execution::require(($min === null || is_finite($min)) && ($max === null || is_finite($max))
                && ($min === null || $max === null || $min <= $max), '测项限值无效或下限高于上限。');
            $measurements[$id] = ['id' => $id, 'unit' => $unit !== '' ? $unit : null, 'min' => $min, 'max' => $max];
        }
        Execution::require($value['mode'] !== 'manual' || $measurements !== [], '获准手录的工序须配置需要填写的测项。');

        return ['mode' => $value['mode'], 'min_reports' => (int) ($value['min_reports'] ?? 1), 'measurements' => array_values($measurements)];
    }

    /** Compare like-for-like measurements and keep the device verdict independently. */
    public static function assess(TestRun $run, array $policy): array
    {
        $measurements = [];
        foreach ($run->steps as $step) {
            foreach ($step['measurements'] ?? [] as $measurement) {
                $id = $measurement['id'] ?? $measurement['name'] ?? null;
                if (is_string($id) && $id !== '') {
                    $measurements[$id][] = $measurement;
                }
            }
        }
        $results = [];
        $foundFailure = false;
        $comparable = 0;
        $issues = [];
        foreach ($policy['measurements'] ?? [] as $item) {
            $matches = $measurements[$item['id']] ?? [];
            $measurement = $matches[0] ?? [];
            $value = $measurement['value'] ?? null;
            $bounded = $item['min'] !== null || $item['max'] !== null;
            if (count($matches) !== 1 || ! is_scalar($value) || $value === ''
                || ($item['unit'] !== null && $item['unit'] !== ($measurement['unit'] ?? null))
                || ($bounded && (! is_numeric($value) || ! is_finite((float) $value)))) {
                $issues[] = '测项缺失、重复或格式不符：'.$item['id'];

                continue;
            }
            $failed = $bounded && (($item['min'] !== null && (float) $value < $item['min'])
                || ($item['max'] !== null && (float) $value > $item['max']));
            $comparable += (int) $bounded;
            $foundFailure = $foundFailure || $failed;
            $results[] = [...$item, 'value' => $value, 'pass' => $bounded ? ! $failed : null];
        }
        if (! $run->verdictDeclared) {
            $issues[] = '原报告缺少明确判定。';
        }
        if (($run->verdict === TestRun::PASS && ($foundFailure || $run->failedSteps !== []))
            || ($run->verdict !== TestRun::PASS && ! $foundFailure && $comparable > 0
                && $comparable === count($policy['measurements']) && $run->failedSteps === [])) {
            $issues[] = '仪器或记录结论与当前工艺判定不一致。';
        }

        return ['reported_verdict' => $run->verdictDeclared ? $run->verdict : null, 'measurements' => $results, 'issues' => $issues];
    }
}
