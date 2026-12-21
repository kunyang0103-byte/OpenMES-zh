<?php

namespace App\Services\Execution;

use App\Models\Line;
use App\Models\Material;
use App\Models\ProcessSegment;
use App\Models\ProductRevision;
use App\Models\User;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Material\BomService;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class RouteBlueprintLibrary
{
    public const IDS = ['cdu_125_full', 'cdu_220_full'];

    private const CAPABILITIES = [
        'label' => '/LABEL|贴码|贴标/iu',
        'mechanical' => '/ASSEMB|MECH|装配|总装|换热/iu',
        'piping' => '/PIP|管路/iu',
        'electrical' => '/ELEC|电控|接线/iu',
        'test' => '/TEST|检验|测试/iu',
        'clean' => '/CLEAN|DRY|清洗|烘干/iu',
        'pack' => '/PACK|包装|入库/iu',
    ];

    public function __construct(private StandardActions $actions) {}

    public function listing(): array
    {
        $list = [];
        foreach (self::IDS as $id) {
            $blueprint = $this->definition($id);
            $steps = $blueprint['steps'];
            $stages = array_count_values(array_column($steps, 'stage'));
            $list[] = [
                'id' => $id, 'name' => $blueprint['name'], 'summary' => $blueprint['summary'],
                'stage_count' => count($stages), 'step_count' => count($steps), 'stage_counts' => $stages,
                'preview' => [
                    'doc_code' => 'SOP-CDU-STD', 'trial_bom' => $blueprint['bom'],
                    'inspection_item_count' => array_sum(array_map(fn ($step) => count($step['items']), $steps)),
                    'steps' => array_map(fn ($step) => array_intersect_key($step, array_flip(['id', 'name', 'stage', 'depends_on'])), $steps),
                ],
            ];
        }

        return $list;
    }

    public function design(string $id, ProductRevision $revision, User $actor, ?int $lineId, array $previous): array
    {
        $blueprint = $this->definition($id);
        $lines = Line::where('tenant_id', $actor->tenant_id)->active();
        if ($lineId !== null) {
            $line = (clone $lines)->findOrFail($lineId);
        } else {
            $linesWithStations = (clone $lines)->whereHas('workstations', fn ($stations) => $stations->active());
            $line = (clone $linesWithStations)->find($previous['line_id'] ?? 0) ?? $linesWithStations->orderBy('id')->first()
                ?? (clone $lines)->find($previous['line_id'] ?? 0) ?? $lines->orderBy('id')->first();
        }
        $stations = $line
            ? Workstation::active()->where('line_id', $line->id)->with('executionCapabilities')->orderBy('id')->get()
            : collect();
        $capabilities = WorkstationType::availableTo($actor->tenant_id)->active()->get()->keyBy('id');
        [$source, $bom, $bindingSteps] = $this->bom($blueprint, $revision, $actor, $previous);
        $steps = [];
        $edges = [];
        $versions = $this->actionVersions($actor);
        foreach ($blueprint['steps'] as $index => $step) {
            $stepId = $step['id'];
            $actions = $this->stepActions($step, $versions, in_array($stepId, $bindingSteps, true));
            foreach ($step['depends_on'] as $parent) {
                $edges[] = ['from' => $parent, 'to' => $stepId];
            }
            $steps[] = [
                ...array_diff_key($step, array_flip(['capability', 'items', 'instruction', 'operation', 'supervisor_sign'])),
                'number' => ($index + 1) * 10,
                ...$this->station($step['capability'], $stations, $capabilities),
                'actions' => $actions,
            ];
        }

        return [
            'title' => $blueprint['name'], 'notes' => $blueprint['summary'], 'doc_code' => 'SOP-CDU-STD', 'doc_revision' => 'A0',
            'general_standards' => '按批准的图纸和作业标准核对物料、工具校准状态及工装。开工前落实防护、区域隔离和能量管控。按顺序确认自检与专检；异常停作并按不合格流向复检。作业结束清理工位并保留过程记录。',
            'line_id' => $line?->id, 'source' => $source, 'trial_ref' => $source === 'trial' ? $id : null,
            'steps' => $steps, 'graph' => ['version' => 1, 'edges' => $edges], 'bom' => $bom,
            'fqc' => ['外观与成品标识确认', '气密、安规及功能记录齐全', '附件、包装及入库记录确认'],
        ];
    }

    private function definition(string $id): array
    {
        if (! in_array($id, self::IDS, true)) {
            throw ValidationException::withMessages(['blueprint' => 'The selected route blueprint is unavailable.']);
        }
        $small = $id === 'cdu_125_full';
        $model = $small ? '125' : '220';
        $name = $small ? '1.25MW CDU 液冷机组标准工艺蓝图' : '2.2MW CDU 大功率机组标准工艺蓝图';
        $summary = $small
            ? '离线换热补水、管路、电控并行预装，在线汇合完成装配、测试、清洗、终检和入库。'
            : '覆盖 37 项检验，包含高压试验双人监护和清洗烘干关联复检。';
        $bom = [
            ['step_id' => 'heat_refill', 'code' => "CDU-{$model}-HX-MODULE", 'name' => '试制换热补水模块', 'qty' => 1],
            ['step_id' => 'pipe_module', 'code' => "CDU-{$model}-PIPE-MODULE", 'name' => '试制管路模块', 'qty' => 1],
            ['step_id' => 'control_unit', 'code' => "CDU-{$model}-CTRL-MODULE", 'name' => '试制电控模块', 'qty' => 1],
        ];
        $inspection = $this->inspectionItems($small);
        $steps = [
            $this->step('prepare', '开工准备', 'label', '备料岗', [], '核对工单、配套物料、工装、环境及防护用品。', operation: WorkOrderPreparation::KIND),
            $this->step('label', '产品贴码回扫', 'label', '标识岗', ['prepare'], '按工单确认唯一产品序列号并回扫。', operation: UnitLabelService::KIND),
            $this->step('heat_refill', '换热补水预装', 'mechanical', '换热补水装配岗', ['label'], '预装换热器、补水箱和水泵，确认接头方向和紧固记录。', [
                'stage' => 'offline', 'ppe' => ['防割手套', '防砸鞋'], 'tools' => [['name' => '扭矩扳手']],
                'consumables' => [['name' => '密封圈', 'qty_note' => '按装配用量']],
            ]),
            $this->step('pipe_module', '管路模块预装', 'piping', '管路预装岗', ['label'], '核对管路走向和接口编号，预装支架、卡箍、传感器及密封件。', [
                'stage' => 'offline', 'ppe' => ['防割手套', '护目镜'], 'tools' => [['name' => '扭矩扳手'], ['name' => '校准起子']],
                'consumables' => [['name' => '管口保护盖', 'qty_note' => '按需']],
            ]),
            $this->step('control_unit', '电控单元预装', 'electrical', '电控预装岗', ['label'], '按布置图安装导轨、线槽和元器件，并复核安装顺序。', [
                'stage' => 'offline', 'ppe' => ['防静电手环'], 'tools' => [['name' => '电动螺丝刀']],
                'consumables' => [['name' => '线号标签', 'qty_note' => '按需']],
            ]),
            $this->step('assembly', '在线总装', 'mechanical', '机组总装岗', ['heat_refill', 'pipe_module', 'control_unit'], '确认三条预装分支均完成，安装机架、管路、换热组件、围板和门板。', [
                'join_mode' => 'all', 'ppe' => ['安全帽', '防砸鞋', '防割手套'], 'tools' => [['name' => '扭矩扳手'], ['name' => '吊装工装']],
                'safety_notes' => '吊装区域隔离，核对工装和机组吊点状态。',
                'consumables' => [['name' => '防松标记笔', 'qty_note' => '按需']],
            ]),
            $this->step('wiring', '电控安装接线', 'electrical', '电气装配岗', ['assembly'], '安装电控单元，按图接线，核对接地与配置。', [
                'ppe' => ['防静电手环'], 'tools' => [['name' => '校准压接钳'], ['name' => '万用表']],
                'consumables' => [['name' => '冷压端头', 'qty_note' => '按线束用量']],
            ]),
            $this->step('airtight', '气密试验', 'test', '气密试验岗', ['wiring'], '确认隔离与接头状态，按标准完成一次侧、二次侧和膨胀罐压降记录。', [
                'class' => 'key', 'ppe' => ['护目镜'], 'tools' => [['name' => '校准压力表']],
                'safety_notes' => '测试区域隔离；确认卸压后再拆接测试管路。',
                'failure_routing' => $this->routeBack('assembly', ['airtight']),
            ]),
            $this->step('hipot', '电气安规', 'test', '电气安规岗', ['airtight'], '按批准的安规程序完成绝缘、耐压、接地检测并由监护人与主管确认。', [
                'class' => 'special', 'ppe' => ['绝缘手套', '绝缘鞋'], 'tools' => [['name' => '安规测试仪'], ['name' => '接地电阻测试仪']],
                'safety_notes' => '持电工证，双人作业，一人操作一人监护。设隔离区，断电验证后方可接触。',
                'min_operators' => 2, 'role_headcount' => 2, 'required_certifications' => ['电工证'],
                'failure_routing' => $this->routeBack('wiring', ['airtight', 'hipot']),
                'supervisor_sign' => true,
            ]),
            $this->step('program', '配置及程序烧录', 'electrical', '程序烧录岗', ['hipot'], '核对控制器版本、设备地址和适用程序后烧录，保存版本与回读结果。', [
                'tools' => [['name' => '工程终端']], 'ppe' => ['防静电手环'],
            ], 'record_field'),
            $this->step('function', '功能测试', 'test', '功能测试岗', ['program'], '按测试计划验证泵组、流量、告警联锁、通信和控制逻辑并确认测试记录。', [
                'class' => 'key', 'tools' => [['name' => '功能测试台']],
            ], 'check_item'),
            $this->step('clean', '清洗烘干', 'clean', '清洗烘干岗', ['function'], '完成取样、滤网复装、烘干和封口，记录清洗与干燥检查。', [
                'class' => 'key', 'ppe' => ['护目镜', '防护围裙'], 'tools' => [['name' => '电导率仪'], ['name' => '露点仪']],
                'consumables' => [['name' => '冲洗液', 'qty_note' => '按工艺用量'], ['name' => '封口盖', 'qty_note' => '按接口数量']],
                'failure_routing' => $this->routeBack('assembly', ['airtight', 'clean']),
            ]),
            $this->step('appearance', '外观终检', 'test', '终检岗', ['clean'], '复核外观、表面色差、标识和检验记录，异常完成处置后再提交。', [
                'class' => 'important', 'tools' => [['name' => '色差仪']],
            ]),
            $this->step('pack', '包装入库', 'pack', '包装入库岗', ['appearance'], '核查唯一序列号、随机附件与木箱防护，完成包装入库交接。', [
                'ppe' => ['安全帽', '防砸鞋'], 'tools' => [['name' => '包装工装']],
                'consumables' => [['name' => '缓冲衬垫', 'qty_note' => '按箱型'], ['name' => '防潮袋', 'qty_note' => '1 套']],
            ], 'pack_to_stock'),
        ];
        foreach ($steps as &$step) {
            $step['items'] = $inspection[$step['name']] ?? [];
        }
        unset($step);

        return compact('name', 'summary', 'bom', 'steps');
    }

    private function step(string $id, string $name, string $capability, string $responsible, array $parents, string $instruction, array $overrides = [], string $operation = 'timed_operation'): array
    {
        return ['id' => $id, 'name' => $name, 'capability' => $capability, 'responsible' => $responsible,
            'depends_on' => $parents, 'instruction' => $instruction, 'operation' => $operation, 'stage' => 'online', ...$overrides];
    }

    private function routeBack(string $target, array $cascade): array
    {
        return ['mode' => QualityDispositionRule::ROUTE_BACK, 'target_step_id' => $target,
            'cascade_recheck_step_ids' => $cascade, 'allow_concession' => false];
    }

    private function inspectionItems(bool $small): array
    {
        $result = [];
        $presets = InspectionSampleTemplates::cdu();
        $items = array_merge(...array_column($presets, 'items'));
        if ($small) {
            $items = [...$items,
                InspectionSampleTemplates::torque('tank_bracket', '补水箱托架', '10', '1', '换热补水预装'),
                InspectionSampleTemplates::visual('module_ports', '组件接口防护', '封盖完整，接口与装配图一致。', '换热补水预装'),
                InspectionSampleTemplates::visual('module_alignment', '管路定位', '确认密封面洁净且同轴，接合处无遮挡。', '管路模块预装'),
                InspectionSampleTemplates::torque('door_hinge', '门板铰链紧固', '7', '1', '在线总装'),
                InspectionSampleTemplates::visual('door_travel', '门板开闭', '开闭顺畅，锁止可靠，无干涉。', '在线总装'),
                InspectionSampleTemplates::visual('relay_identity', '继电器标识', '标识与电气配置和图纸一致。', '电控单元预装'),
                InspectionSampleTemplates::visual('harness_route', '线束布置', '折弯与固定符合图纸，护套无夹伤。', '电控安装接线'),
                InspectionSampleTemplates::visual('pressure_restore', '气密复位', '卸压完成，复装工艺接头及保护盖。', '气密试验'),
                InspectionSampleTemplates::visual('test_interlock', '试验防护联锁', '联锁与警示状态正确，主管核对结果。', '电气安规'),
                InspectionSampleTemplates::visual('firmware_readback', '程序回读', '回读版本与批准的烧录清单一致。', '配置及程序烧录'),
                InspectionSampleTemplates::visual('functional_log', '功能结果', '泵组、告警联锁和通信测试记录均通过。', '功能测试', '复核测试记录'),
                InspectionSampleTemplates::visual('purge_record', '吹扫记录', '吹扫状态、时间和操作者签字齐全。', '清洗烘干', '复核清洗记录'),
                InspectionSampleTemplates::visual('storage_label', '入库标识', '入库标签状态、方向和防潮标志齐全。', '包装入库'),
            ];
        }
        foreach ($items as $item) {
            $result[$item['category']][] = $item;
        }

        return $result;
    }

    private function actionVersions(User $actor): array
    {
        $defaults = [
            WorkOrderPreparation::KIND => ['text' => '按作业标准完成工单准备。'],
            UnitLabelService::KIND => [],
            'instruction' => ['text' => '按作业标准操作。'],
            'timed_operation' => [],
            'material_bind' => [],
            InspectionDefinition::KIND => ['title' => '过程巡检', 'items' => [
                InspectionSampleTemplates::visual('review', '过程确认', '符合现行作业标准。', '过程巡检'),
            ]],
            'record_field' => ['label' => '留存过程记录'],
            'check_item' => ['label' => '复核作业结果'],
            UnitProductionService::BIND_FINAL_SN => ['rescan' => true],
            'pack_to_stock' => [],
            'finish_step' => [],
        ];
        $versions = [];
        foreach ($defaults as $kind => $parameters) {
            $name = $kind === InspectionDefinition::KIND ? '过程巡检表' : StandardActions::EXECUTORS[$kind]['label'];
            $code = 'B3-CDU-'.$kind;
            do {
                $segment = ProcessSegment::withTrashed()->where('tenant_id', $actor->tenant_id)->firstOrCreate([
                    'tenant_id' => $actor->tenant_id, 'code' => $code,
                ], [
                    'name' => $name, 'segment_type' => ProcessSegment::TYPE_PRODUCTION, 'is_active' => true,
                    'created_by_id' => $actor->id,
                ]);
                $code = 'B3-CDU-'.$kind.'-'.$segment->id;
            } while ($segment->trashed() || ! $segment->is_active);
            $versions[$kind] = $this->actions->add($actor, [
                'code' => $segment->code, 'name' => $name, 'kind' => $kind, 'parameters' => $parameters,
            ], $segment->id);
        }

        return $versions;
    }

    private function stepActions(array $step, array $versions, bool $bind): array
    {
        $operation = $step['operation'];
        $actions = match ($operation) {
            WorkOrderPreparation::KIND => [$operation => ['text' => $step['instruction']]],
            UnitLabelService::KIND => [$operation => [], 'finish_step' => []],
            default => ['instruction' => ['text' => $step['instruction']]],
        };
        if (! in_array($operation, [WorkOrderPreparation::KIND, UnitLabelService::KIND], true)) {
            if ($operation !== 'pack_to_stock') {
                $actions[$operation] = match ($operation) {
                    'record_field' => ['label' => '程序版本与回读记录'],
                    'check_item' => ['label' => '功能测试结果与记录已核对'],
                    default => [],
                };
            }
            if ($bind) {
                $actions['material_bind'] = [];
            }
            if ($step['items'] !== []) {
                $actions[InspectionDefinition::KIND] = [
                    'title' => $step['name'].'巡检', 'items' => $step['items'],
                    ...(($step['supervisor_sign'] ?? false) ? ['supervisor_sign' => true] : []),
                ];
            }
            if ($operation === 'pack_to_stock') {
                $actions[$operation] = [];
            }
            $actions['finish_step'] = [];
        }
        $rows = [];
        $previous = null;
        foreach ($actions as $kind => $parameters) {
            $id = $step['id'].'_'.$kind;
            $rows[] = ['id' => $id, 'action_version_id' => $versions[$kind], 'parameters' => $parameters,
                'depends_on' => $previous === null ? [] : [$previous]];
            $previous = $id;
        }

        return $rows;
    }

    private function station(string $purpose, Collection $stations, Collection $capabilities): array
    {
        $pattern = self::CAPABILITIES[$purpose];
        foreach ($stations as $station) {
            foreach ([$station->workstation_type_id, ...$station->executionCapabilities->modelKeys()] as $id) {
                $capability = $capabilities->get($id);
                if ($capability && preg_match($pattern, $capability->code.' '.$capability->name)) {
                    return ['station_id' => null, 'capability_id' => $capability->id];
                }
            }
        }
        $station = $stations->first(fn ($station) => preg_match($pattern, $station->code.' '.$station->name)) ?? $stations->first();

        return ['station_id' => $station?->id, 'capability_id' => null];
    }

    private function bom(array $blueprint, ProductRevision $revision, User $actor, array $previous): array
    {
        [$reference, $erp] = RouteCompiler::erpRows($revision);
        $samples = array_column($blueprint['bom'], null, 'code');
        $prior = array_column($previous['bom'] ?? [], null, 'key');
        $presets = $revision->processTemplate->bomItems()->whereNotNull('material_id')->pluck('supply_mode', 'material_id');
        $rows = $bindingSteps = [];
        if ($reference !== null) {
            $steps = array_column($blueprint['steps'], 'id');
            $tracking = Material::withTrashed()->where('tenant_id', $actor->tenant_id)->whereIn('id', array_column($erp, 'id'))->pluck('tracking_type', 'id');
            foreach ($erp as $row) {
                $assignment = $prior[$row['key']] ?? [];
                $step = $assignment['step_id'] ?? $samples[$row['code']]['step_id'] ?? null;
                $mode = $assignment['supply_mode'] ?? $presets->get($row['id']);
                $issueStep = $assignment['issue_step_id'] ?? null;
                $rows[] = ['key' => $row['key'], 'step_id' => in_array($step, $steps, true) ? $step : null,
                    ...($issueStep !== null && in_array($issueStep, $steps, true) && $issueStep !== $step ? ['issue_step_id' => $issueStep] : []),
                    ...($mode === null ? [] : ['supply_mode' => $mode]),
                    ...array_intersect_key($assignment, array_flip(['supplier_qty', 'qty', 'requires_line_sign', 'capture_mode']))];
                // Match the compiler's automatic mode without turning it into a saved override.
                if (($mode ?? $row['supply_mode'] ?? BomService::defaultSupplyMode($assignment['capture_mode'] ?? $tracking->get($row['id']))) === 'factory_bind') {
                    $bindingSteps[] = $step;
                }
            }

            return ['erp', $rows, $bindingSteps];
        }

        $materials = Material::where('tenant_id', $actor->tenant_id)->active()->whereIn('code', array_keys($samples))
            ->get(['id', 'code', 'tracking_type'])->keyBy('code');
        foreach ($blueprint['bom'] as $sample) {
            $step = $sample['step_id'];
            $material = $materials->get($sample['code']);
            $mode = $prior[$step]['supply_mode'] ?? $presets->get($material?->id);
            $rows[] = ['key' => $step, 'id' => $material?->id, 'step_id' => $step, 'qty' => $sample['qty'],
                ...($mode === null ? [] : ['supply_mode' => $mode])];
            if (($mode ?? BomService::defaultSupplyMode($material?->tracking_type)) === 'factory_bind') {
                $bindingSteps[] = $step;
            }
        }

        return ['trial', $rows, $bindingSteps];
    }
}
