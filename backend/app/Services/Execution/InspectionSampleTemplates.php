<?php

namespace App\Services\Execution;

class InspectionSampleTemplates
{
    public static function waterRefillUnit(?string $locale = 'zh-CN'): array
    {
        $torques = array_map(fn (int $screw) => [
            'id' => 'screw_'.$screw.'_torque', 'label' => __('Screw :number torque', ['number' => $screw], $locale),
            'type' => 'numeric', 'unit' => 'N·m', 'min' => '18.0', 'max' => '22.0', 'precision' => 1,
            'required' => true, 'photo_policy' => 'required_on_ng', 'sign_policy' => 'none',
        ], range(1, 4));
        $forward = __('Forward orientation', [], $locale);

        return [
            'title' => __('Water refill unit installation process inspection', [], $locale),
            'items' => [
                ...$torques,
                ['id' => 'sensor_seated', 'label' => __('Sensor fully seated', [], $locale), 'type' => 'boolean',
                    'required' => true, 'photo_policy' => 'required', 'sign_policy' => 'none'],
                ['id' => 'sensor_orientation', 'label' => __('Sensor installation orientation', [], $locale), 'type' => 'enum',
                    'options' => [$forward, __('Reverse orientation', [], $locale)], 'ok_values' => [$forward],
                    'required' => true, 'photo_policy' => 'none', 'sign_policy' => 'none'],
                ['id' => 'visual_check', 'label' => __('Visual inspection of exterior and pipe connections', [], $locale), 'type' => 'boolean',
                    'required' => true, 'photo_policy' => 'required', 'sign_policy' => 'none'],
            ],
            'sign_policy' => 'both', 'self_role' => __('Assembly operator', [], $locale),
            'mutual_role' => __('Peer checker / quality inspector', [], $locale),
            'mutual_reauth' => true,
        ];
    }
}
