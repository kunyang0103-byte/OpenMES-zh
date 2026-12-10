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

    public static function all(): array
    {
        return ['water_refill_unit' => self::waterRefillUnit(), ...self::cdu()];
    }

    public static function cdu(): array
    {
        return [
            'cdu_125_mechanical_torque' => ['title' => 'CDU 机械装配扭矩与目视巡检', 'items' => [
                self::torque('frame', '机架紧固', '30', '2', '在线总装'),
                self::torque('refill_tank', '补水箱固定', '20', '1', '换热补水预装'),
                self::torque('exchanger', '换热器安装', '25', '2', '换热补水预装'),
                self::torque('pump', '水泵固定', '50', '5', '换热补水预装'),
                self::torque('clamp', '卡箍紧固', '6.5', '0.5', '管路模块预装'),
                self::torque('sensor', '传感器固定', '4', '0.5', '管路模块预装'),
                self::torque('sensor_bracket', '传感器支架紧固', '7', '1', '管路模块预装'),
                self::torque('flange', '管路法兰紧固', '95', '5', '在线总装'),
                self::torque('pipe_bracket', '管路支架固定', '17', '1', '在线总装'),
                self::torque('pump_flange', '泵端法兰紧固', '106', '5', '在线总装'),
                self::torque('cover_bracket', '护板支架固定', '10', '1', '在线总装'),
                self::visual('frame_visual', '装配目视检查', '接口方向正确，无松动、干涉、变形和异物。', '在线总装'),
                self::visual('refill_visual', '补水组件目视检查', '补水管路方向正确，接头就位且防护完整。', '换热补水预装'),
            ]],
            'cdu_125_electrical_preassembly' => ['title' => 'CDU 电控预装与接线巡检', 'items' => [
                self::driverGear('rail_gear', '电控导轨固定档位', '3档'),
                self::driverGear('duct_gear', '线槽固定档位', '4档'),
                self::visual('upper_row', '上排元器件', '型号、方向和位置符合布置图。', '电控单元预装'),
                self::visual('middle_row', '中排元器件', '元器件按布置图排列，卡扣完全锁合。', '电控单元预装'),
                self::visual('lower_row', '下排元器件', '端子排分组与图纸一致，编号清晰。', '电控单元预装'),
                self::visual('wire_pull', '接线拉拔', '端子压接到位，轻拉线束无松脱。', '电控安装接线', '目视及手工拉拔'),
                self::visual('dip_switch', '拨码开关配置', '地址与配置清单一致，完成复核。', '电控安装接线'),
                self::visual('ground_terminal', '保护地端子', '保护地标识清晰，接地线及防松件安装齐全。', '电控安装接线'),
            ]],
            'cdu_airtight_test' => ['title' => 'CDU 气密性巡检', 'items' => [
                self::item('secondary_drop', '二次侧压降', '二次侧 1 MPa 试验，压降 ≤0.02 MPa。', '压力表', '气密试验',
                    ['type' => 'numeric', 'max' => '0.02', 'unit' => 'MPa', 'precision' => 2]),
                self::item('primary_drop', '一次侧压降', '按试验规范保压，压降 ≤0.02 MPa。', '压力表', '气密试验',
                    ['type' => 'numeric', 'max' => '0.02', 'unit' => 'MPa', 'precision' => 2]),
                self::item('tank_drop', '膨胀罐压降', '膨胀罐 0.6 MPa 试验，压降 ≤0.01 MPa。', '压力表', '气密试验',
                    ['type' => 'numeric', 'max' => '0.01', 'unit' => 'MPa', 'precision' => 2]),
            ]],
            'cdu_hipot_safety_test' => ['title' => 'CDU 电气安规巡检', 'supervisor_sign' => true, 'items' => [
                self::item('insulation', '绝缘电阻', '500 V DC 绝缘电阻 >2 MΩ。', '安规测试仪', '电气安规',
                    ['type' => 'numeric', 'min' => '2', 'min_inclusive' => false, 'unit' => 'MΩ', 'precision' => 2]),
                self::visual('hipot', '直流耐压', '2500 V DC 耐压无击穿。', '电气安规', '安规测试仪'),
                self::item('earth_bond', '接地电阻', '25 A、360 s 试验，接地电阻 <0.1 Ω。', '接地电阻测试仪', '电气安规',
                    ['type' => 'numeric', 'max' => '0.1', 'max_inclusive' => false, 'unit' => 'Ω', 'precision' => 3]),
            ]],
            'cdu_cleaning_drying' => ['title' => 'CDU 管路清洗烘干巡检', 'items' => [
                self::visual('cleanliness', '管路清洗洁净度', '冲洗液清澈，取样中无可见杂质。', '清洗烘干', '取样目视'),
                self::item('conductivity', '冲洗液电导率', '记录电导率读数，按当批工艺标准判定。', '电导率仪', '清洗烘干',
                    ['type' => 'numeric', 'unit' => 'µS/cm', 'precision' => 2]),
                self::visual('filter', '滤网状态', '滤网无异物、破损，复装方向正确。', '清洗烘干'),
                self::item('dew_point', '烘干露点', '热风或氮气烘干后，实测露点符合当批工艺标准。', '露点仪', '清洗烘干',
                    ['type' => 'numeric', 'unit' => '°C', 'precision' => 2]),
                self::visual('sealed', '保压封口', '1.2 bar 保压合格，管口封堵完整并标记。', '清洗烘干', '压力表、目视'),
            ]],
            'cdu_final_appearance_pack' => ['title' => 'CDU 外观终检与包装巡检', 'items' => [
                self::visual('appearance', '机组外观', '检查擦伤、划伤、变形及漏装，外表面无缺陷。', '外观终检'),
                self::item('color_difference', '表面色差', '同批比色，色差 ΔE ≤1。', '色差仪', '外观终检',
                    ['type' => 'numeric', 'max' => '1', 'precision' => 2]),
                self::visual('serial_match', 'SN 三码一致', '铭牌、设备记录、外箱 SN 三码一致。', '包装入库', '三处扫码核对'),
                self::visual('accessories', '随机附件', '按装箱清单核对附件、文件及数量。', '包装入库'),
                self::visual('crate', '木箱包装', '支撑、缓冲、固定和方向标识齐全，木箱无损伤。', '包装入库'),
            ]],
        ];
    }

    public static function visual(string $id, string $label, string $standard, string $category, string $method = '目视'): array
    {
        return self::item($id, $label, $standard, $method, $category, ['type' => 'boolean']);
    }

    public static function torque(string $id, string $label, string $nominal, string $tolerance, string $category): array
    {
        return self::item($id, $label, $nominal.'±'.$tolerance.' N·m', '校准扭矩工具', $category, [
            'type' => 'numeric', 'nominal' => $nominal, 'tolerance' => $tolerance,
            'unit' => 'N·m', 'precision' => str_contains($nominal.$tolerance, '.') ? 1 : 0,
        ]);
    }

    private static function driverGear(string $id, string $label, string $gear): array
    {
        return self::item($id, $label, '电动螺丝刀'.$gear, '核对电动螺丝刀档位', '电控单元预装', [
            'type' => 'enum', 'options' => ['3档', '4档', '5档', '6档'], 'ok_values' => [$gear],
        ]);
    }

    private static function item(string $id, string $label, string $standard, string $method, string $category, array $spec): array
    {
        return ['id' => $id, 'label' => $label, 'standard' => $standard, 'method' => $method, 'category' => $category,
            'required' => true, 'ipqc_verify' => true, ...$spec];
    }
}
