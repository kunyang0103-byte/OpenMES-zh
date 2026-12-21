<?php

namespace App\Services\Execution;

use App\Models\BomItem;
use App\Models\Line;
use App\Models\Material;
use App\Models\ProductRevision;
use App\Models\User;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\Testing\TestReportPolicy;
use App\Services\Material\BomService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RouteCompiler
{
    public function __construct(
        private StandardActions $actions,
        private RouteRequirements $requirements,
    ) {}

    public function compile(ProductRevision $revision, array $design, User $actor): array
    {
        $lineId = (int) ($design['line_id'] ?? 0);
        Execution::require(Line::where('tenant_id', $actor->tenant_id)->where('is_active', true)->whereKey($lineId)->exists(), '请选择有效的生产线。');
        Execution::require(filled($design['title'] ?? null) && ! empty($design['steps']), '发布前须填写路线名称和工序。');
        $graph = isset($design['graph']) ? RouteGraph::compile($design['graph'], $design['steps']) : null;
        $stepIndices = array_flip(array_column($design['steps'], 'id'));
        $designSteps = $graph?->steps ?? $design['steps'];
        $versions = $this->actions->versions($actor)->keyBy('id');
        $finalBindings = collect($designSteps)->flatMap(fn ($step) => $step['actions'] ?? [])
            ->filter(fn ($action) => ($versions->get($action['action_version_id'] ?? 0)['kind'] ?? null) === UnitProductionService::BIND_FINAL_SN)
            ->count();
        Execution::require($finalBindings <= 1, '一条工艺路线只能配置一次「贴最终 SN」。');
        $startsWithPsn = $finalBindings === 1;
        $seenSteps = [];
        $seenNumbers = [];
        $seenActions = [];
        $previous = 0;
        $hasLabel = false;
        $hasPack = false;
        $steps = [];
        foreach ($designSteps as $index => $step) {
            $number = (int) ($step['number'] ?? 0);
            if ($graph) {
                Execution::require($number > 0 && ! isset($seenNumbers[$number]), '工艺图中的工序编号须填写且不得重复。');
                $seenNumbers[$number] = true;
            } else {
                Execution::require($number > $previous && ! isset($seenSteps[$step['id']]), '工序编号须按显示顺序递增，且工序不得重复。');
                Execution::require(! array_diff($step['depends_on'] ?? [], array_keys($seenSteps)), '工序依赖须指向本路线中的前序工序。');
            }
            Execution::require(filled($step['name'] ?? null) && filled($step['responsible'] ?? null) && ! empty($step['actions']), '每道工序需要名称、责任岗位和动作。');
            $previous = $number;
            $seenSteps[$step['id']] = $number;
            $steps[] = $this->step($step, $actor, $lineId, $index, $stepIndices[$step['id']] ?? $index, $versions, $seenActions, $hasLabel, $hasPack, count($designSteps), $graph !== null, $startsWithPsn);
        }
        Execution::require($hasLabel || $startsWithPsn, '请在路线中指定一次首次贴码并回扫。');
        $graph?->validate($steps);
        $steps = QualityDispositionRule::freeze($designSteps, $steps, $graph?->design['conditions']);
        RouteSopMedia::validateSteps($revision->id, $actor->tenant_id, $steps);
        $fqc = array_values($design['fqc'] ?? []);
        $seenFqc = [];
        foreach ($fqc as $fqcIndex => $check) {
            if (! filled($check)) {
                throw ValidationException::withMessages(["fqc.{$fqcIndex}" => '请填写终检项目内容，或删除空行。']);
            }
            if (isset($seenFqc[(string) $check])) {
                throw ValidationException::withMessages(["fqc.{$fqcIndex}" => 'FQC 终检清单存在重复项目，请删除重复项。']);
            }
            $seenFqc[(string) $check] = true;
        }
        $semiFinished = ($design['end_mode'] ?? null) === 'semi_finished';
        Execution::require((! $hasPack && ($design['source'] === 'trial' || $semiFinished)) || $fqc !== [], '正式生产或包装入库路线须设置成品检验项目。');

        $stepsById = array_column($steps, null, 'id');
        [$sourceRef, $materials] = $this->materials($revision, $design, $actor, $seenSteps, $stepsById, $graph);
        $directMaterials = null;
        if (collect($steps)->contains(fn ($step) => ! empty($step['traveler']['stock_feeders']))) {
            [$steps, $directMaterials] = app(PreassemblyRequirements::class)->split($materials, $steps, $revision);
            foreach ($materials as $materialRow) {
                if (! isset($materialRow['issue_step'])) {
                    continue;
                }
                $stillDirect = collect($directMaterials)->contains(fn (array $direct) => (int) $direct['id'] === (int) $materialRow['id']
                    && ($direct['revision'] ?? null) === ($materialRow['revision'] ?? null)
                    && (int) $direct['step'] === (int) $materialRow['step']);
                Execution::require($stillDirect, '物料 '.$materialRow['code'].' 已由预装支线全量覆盖，不能单独设置主线提前领料工序。');
            }
        }
        foreach ($steps as &$step) {
            $step['bom_lines'] = array_values(array_filter($materials, fn ($m) => $m['step'] === $step['number']));
            $hasBind = in_array('material_bind', array_column($step['actions'], 'kind'), true);
            $hasDirect = collect($directMaterials ?? $materials)->contains(fn ($m) => $m['step'] === $step['number'] && Execution::requiresMaterialBinding($m));
            $hasBindableBom = collect($step['bom_lines'])->contains(Execution::requiresMaterialBinding(...));
            Execution::require((! $hasDirect || $hasBind) && (! $hasBind || $hasDirect || $hasBindableBom),
                '工序 '.$step['number'].' 的扫码安装动作和 BOM 分配必须同时设置。');
        }
        unset($step);

        $frozen = [
            'title' => $design['title'], 'notes' => $design['notes'] ?? null,
            'line_id' => $lineId, 'source' => $design['source'], 'source_ref' => $sourceRef,
            'steps' => $steps, 'bom' => $materials, 'fqc' => $fqc,
            ...($graph ? ['graph' => $graph->design] : []),
            ...($directMaterials === null ? [] : ['direct_bom' => $directMaterials]),
            ...RouteRequirements::routeSop($design),
            ...($semiFinished ? ['end_mode' => 'semi_finished'] : []),
        ];
        if ($graph && $design['source'] === 'erp') {
            $active = array_fill_keys(array_column(RouteGraph::applicable($frozen)['steps'], 'number'), true);
            $omitted = array_values(array_filter($materials, fn ($row) => ! isset($active[$row['step']]) && Execution::requiresMaterialBinding($row)));
            if ($omitted !== []) {
                $first = $omitted[0];
                Execution::require(false, '当前选配会跳过工序 '.$first['step'].' 的必用 ERP 物料 '.$first['code']
                    .'（共 '.count($omitted).' 条）。请启用对应分支，或将物料分配到本版本必做的安装工序。');
            }
        }

        return $frozen;
    }

    private function step(array $step, User $actor, int $lineId, int $index, int $origIndex, Collection $versions, array &$seenActions, bool &$hasLabel, bool &$hasPack, int $total, bool $graph, bool $startsWithPsn): array
    {
        $station = $this->station($step, $actor, $lineId);
        foreach ($step['ppe'] ?? [] as $i => $entry) {
            if (! filled($entry)) {
                throw ValidationException::withMessages(["steps.{$origIndex}.ppe.{$i}" => '请填写防护用品名称，或删除空项。']);
            }
        }
        foreach ($step['tools'] ?? [] as $i => $tool) {
            if (! filled($tool['name'] ?? null)) {
                throw ValidationException::withMessages(["steps.{$origIndex}.tools.{$i}.name" => '请填写工具名称，或删除空的工具行。']);
            }
        }
        foreach ($step['consumables'] ?? [] as $i => $item) {
            if (! filled($item['name'] ?? null)) {
                throw ValidationException::withMessages(["steps.{$origIndex}.consumables.{$i}.name" => '请填写辅料名称，或删除空的辅料行。']);
            }
        }
        foreach ($step['required_certifications'] ?? [] as $i => $entry) {
            if (! filled($entry)) {
                throw ValidationException::withMessages(["steps.{$origIndex}.required_certifications.{$i}" => '请填写上岗资质名称，或删除空项。']);
            }
        }
        foreach ($step['cross_role_stations'] ?? [] as $i => $entry) {
            if (! filled($entry)) {
                throw ValidationException::withMessages(["steps.{$origIndex}.cross_role_stations.{$i}" => '请填写可交叉顶岗工位名称，或删除空项。']);
            }
        }
        $traveler = ['class' => $step['class'] ?? 'general', 'responsible' => $step['responsible']];
        $frozen = [
            'id' => $step['id'], 'number' => (int) $step['number'], 'name' => $step['name'],
            'station' => $station->id, 'station_type' => isset($step['capability_id']) ? (int) $step['capability_id'] : null,
            'capability_id' => isset($step['capability_id']) ? (int) $step['capability_id'] : null,
            'depends_on' => array_values(array_unique($step['depends_on'] ?? [])),
            'instruction' => null, 'sop' => false, 'timed' => false, 'test' => false,
            'critical' => in_array($traveler['class'], ['key', 'special'], true),
            ...(! empty($step['ipqc_daily_first']) ? ['ipqc_daily_first' => true] : []),
            'ipqc_every' => (int) ($step['ipqc_every'] ?? 0), 'checks' => [], 'actions' => [],
            ...RouteRequirements::stepSop($step),
            ...(($step['join_mode'] ?? null) === 'any' ? ['join_mode' => 'any'] : []),
        ];
        if (isset($step['craft_id'])) {
            $craft = StationCrafts::definition($actor, (int) $step['craft_id']);
            $frozen['craft_id'] = (int) $craft->id;
            $frozen['craft_name'] = $craft->name;
        }
        $instructions = [];
        $single = ['material_bind', 'timed_operation', 'device_test', 'finish_step'];
        $used = [];
        $labelInEarlierStep = $hasLabel;
        foreach ($step['actions'] as $actionIndex => $entry) {
            $version = $versions->get($entry['action_version_id'] ?? 0);
            Execution::require($version && ! isset($seenActions[$entry['id']]), '请为每条动作选择本组织的动作版本，动作编号不得重复。');
            Execution::require(! array_diff($entry['depends_on'] ?? [], array_keys($seenActions)), '动作依赖须指向本路线中已排列的前置动作。');
            $seenActions[$entry['id']] = true;
            $kind = $version['kind'];
            Execution::require(! in_array($kind, $single, true) || ! isset($used[$kind]), '同一道工序只需一个「'.StandardActions::EXECUTORS[$kind]['label'].'」动作。');
            Execution::require(! isset($used['finish_step']), '扫码完工须排在本工序的最后。');
            $used[$kind] = true;
            $rawParams = $entry['parameters'] ?? [];
            $overrideParams = $kind === InspectionDefinition::KIND
                ? array_filter($rawParams, fn ($v, $k) => $k === 'items' ? is_array($v) : filled($v), ARRAY_FILTER_USE_BOTH)
                : array_filter($rawParams, fn ($v) => filled($v));
            try {
                $parameters = $this->actions->parameters($kind, array_replace($version['parameters'], $overrideParams), true);
            } catch (ValidationException $exception) {
                $this->remapValidationErrors($exception, 'sheet', "steps.{$origIndex}.actions.{$actionIndex}.parameters");
            }
            $feeders = array_values($entry['parallel_preassembly'] ?? []);
            $signers = array_values($entry['dual_sign'] ?? []);
            Execution::require($signers === [] || count($signers) === 2, '双签需要两个责任岗位。');
            if ($kind === UnitLabelService::KIND) {
                Execution::require(! $startsWithPsn, '「贴最终 SN」与「首次贴码并回扫」不能在同一路线同时使用，请仅保留一种贴码方式。');
                Execution::require(! $hasLabel && ! $feeders && ! $signers && empty($entry['test_report']), '首次贴码并回扫只可设置一次，请单独设置该动作。');
                $hasLabel = true;
            } elseif ($kind === WorkOrderPreparation::KIND) {
                Execution::require(! $startsWithPsn, '使用「贴最终 SN」的临时码路线不能同时配置「工单级准备」。');
                Execution::require(($graph || ! $hasLabel) && ! $feeders && ! $signers && empty($entry['test_report']), '工单级准备须排在首次贴码回扫前，按工单确认。');
            } else {
                Execution::require($startsWithPsn || $graph || $hasLabel, '首次贴码回扫须先于逐台追溯动作。');
            }
            if ($kind === InspectionDefinition::KIND && isset($parameters['mutual_craft'])) {
                StationCrafts::definition($actor, $parameters['mutual_craft']);
            }
            if ($kind === UnitProductionService::BIND_FINAL_SN) {
                Execution::require(! $hasPack, '「贴最终 SN」须排在「包装入库」之前。');
            }
            $dependencies = array_values(array_unique($entry['depends_on'] ?? []));
            if ($graph) {
                sort($dependencies);
            }
            $frozen['actions'][] = [
                'id' => $entry['id'], 'action_version_id' => $version['id'], 'version' => $version['version'],
                'code' => $version['code'], 'name' => $version['name'], 'kind' => $kind, 'parameters' => $parameters,
                'depends_on' => $dependencies,
                'requires_unit_trace' => $version['requires_unit_trace'],
                'parallel_preassembly' => $feeders, 'dual_sign' => $signers,
            ];

            switch ($kind) {
                case 'instruction':
                    $instructions[] = $parameters['text'];
                    $frozen['sop'] = true;
                    break;
                case 'timed_operation':
                    $frozen['timed'] = true;
                    break;
                case 'device_test':
                    $frozen['test'] = true;
                    if (! empty($entry['test_report'])) {
                        try {
                            $frozen['test_report'] = TestReportPolicy::freeze($entry['test_report']);
                        } catch (ValidationException $exception) {
                            $this->remapValidationErrors($exception, 'policy', "steps.{$origIndex}.actions.{$actionIndex}.test_report");
                        }
                    }
                    break;
                case 'check_item':
                    $frozen['checks'][] = $parameters['label'];
                    break;
                case 'record_field':
                    $traveler['fields'][] = ['key' => $entry['id'], 'label' => $parameters['label']];
                    break;
                case 'pack_to_stock':
                    Execution::require(! $hasPack && ($graph || (($labelInEarlierStep || $startsWithPsn) && $index === $total - 1)), '包装入库须安排在贴标之后独立的最后一道工序。');
                    $hasPack = true;
                    $traveler['pack_to_stock'] = true;
                    break;
            }
            foreach ($feeders as $task) {
                $stock = filled($task['item_code'] ?? null);
                $key = $stock ? 'stock_feeders' : 'feeders';
                $station = $this->taskStation($task, $actor, $lineId, $stock);
                if ($stock) {
                    $task['quantity'] = (int) ($task['quantity'] ?? 0);
                    $task['requires_quality'] = (bool) ($task['requires_quality'] ?? false);
                    $task['bom_mode'] ??= 'module';
                }
                $traveler[$key][] = ['key' => $entry['id'], ...$task, 'station' => $station];
            }
            foreach ($signers as $i => $task) {
                $station = $this->taskStation($task, $actor, $lineId);
                $traveler['signers'][] = ['key' => $entry['id'].'_'.($i + 1), ...$task, 'station' => $station];
            }
        }
        Execution::require($startsWithPsn || $graph || $hasLabel || ($frozen['ipqc_every'] === 0 && empty($frozen['ipqc_daily_first'])), '逐台巡检须安排在首次贴码回扫后。');
        if ($traveler['pack_to_stock'] ?? false) {
            Execution::require(! $frozen['timed'] && ! $frozen['test'] && ! isset($used['material_bind']), '包装入库工序不能要求计时、设备测试或装料。');
        }
        Execution::require(count($frozen['checks']) === count(array_unique($frozen['checks']))
            && ! in_array('已阅读作业指导', $frozen['checks'], true), '工序检查项须互不重复，作业指导请选择专用动作。');
        $frozen['instruction'] = $instructions ? implode("\n\n", $instructions) : null;
        $frozen['traveler'] = $this->requirements->freeze($traveler, $lineId);

        return $frozen;
    }

    private function station(array $step, User $actor, int $lineId): Workstation
    {
        $stationId = (int) ($step['station_id'] ?? 0);
        $capability = (int) ($step['capability_id'] ?? 0);
        if ($capability) {
            Execution::require(WorkstationType::availableTo($actor->tenant_id)->active()->whereKey($capability)->exists(), '请选择本组织可用的工位能力。');
            $stations = app(StationAssignments::class)->stations($lineId, $actor->tenant_id, $capability);
            $station = $stationId ? $stations->firstWhere('id', $stationId) : $stations->first();
        } else {
            $station = Workstation::active()->where('line_id', $lineId)->find($stationId);
        }
        Execution::require((bool) $station, '工序 '.$step['number'].' 在该产线没有匹配且启用的工位。');

        return $station;
    }

    private function taskStation(array $task, User $actor, int $lineId, bool $stock = false): int
    {
        Execution::require(filled($task['label'] ?? null) && filled($task['responsible'] ?? null), '预装或签认需要作业名称和责任岗位。');
        $station = (int) ($task['station'] ?? 0);
        $capability = (int) ($task['capability_id'] ?? 0);
        if ($capability) {
            Execution::require(WorkstationType::availableTo($actor->tenant_id)->active()->whereKey($capability)->exists(), '请选择本组织可用的工位能力。');
        }
        if ($capability && ! $stock) {
            $candidates = app(StationAssignments::class)->stations($lineId, $actor->tenant_id, $capability);
            $candidate = $station ? $candidates->firstWhere('id', $station) : $candidates->first();
            Execution::require((bool) $candidate, '本产线没有匹配预装或签认要求的工位能力。');

            return $candidate->id;
        }
        Execution::require(Workstation::active()->when(! $stock, fn ($q) => $q->where('line_id', $lineId))
            ->whereHas('line', fn ($q) => $q->where('tenant_id', $actor->tenant_id))->whereKey($station)->exists(),
            '请选择当前组织中符合预装或签认要求的工位。');

        return $station;
    }

    public static function erpRows(ProductRevision $revision): array
    {
        $record = DB::table('execution_boms')->where('product_revision_id', $revision->id)->first();
        if (! $record) {
            return [null, []];
        }
        $rows = json_decode($record->materials, true, 512, JSON_THROW_ON_ERROR);

        return [$record->source_ref, array_map(fn ($row) => ['key' => 'm'.$row['id'].'_s'.$row['step'], ...$row], $rows)];
    }

    private function materials(ProductRevision $revision, array $design, User $actor, array $steps, array $stepsById = [], ?RouteGraph $graph = null): array
    {
        [$erpRef, $erpRows] = self::erpRows($revision);
        $assignments = $design['bom'] ?? [];
        $materials = [];
        $seen = [];
        $erp = $design['source'] === 'erp';
        if ($erp) {
            Execution::require($erpRef !== null && count($assignments) === count($erpRows), '正式生产须分配该产品版本已发布 ERP BOM 的全部物料行。');
            $source = collect($erpRows)->keyBy('key');
            $erpMaterials = Material::withTrashed()->where('tenant_id', $actor->tenant_id)->whereIn('id', $source->pluck('id')->unique())
                ->get(['id', 'code', 'tracking_type'])->keyBy('id');
            $reference = $erpRef;
        } else {
            Execution::require($erpRef === null && $assignments !== [], '试制须使用独立产品版本并填写完整物料清单。');
            $source = Material::where('tenant_id', $actor->tenant_id)->active()->whereIn('id', array_column($assignments, 'id'))
                ->get(['id', 'code', 'tracking_type'])->keyBy('id');
            $reference = $design['trial_ref'] ?? $revision->revision_code;
        }

        foreach ($assignments as $bomIndex => $assignment) {
            $qtyValidator = Validator::make(
                ['qty' => $assignment['qty'] ?? null, 'supplier_qty' => $assignment['supplier_qty'] ?? null],
                ['qty' => 'nullable|numeric|decimal:0,3|gte:0|max:999999999', 'supplier_qty' => 'nullable|numeric|decimal:0,3|gte:0|max:999999999'],
                [
                    'qty.*' => 'BOM 单台用量须为不小于 0 的数字，最多保留 3 位小数。',
                    'supplier_qty.*' => '供应商随件数量须为不小于 0 的数字，最多保留 3 位小数。',
                ],
            );
            if ($qtyValidator->fails()) {
                $errors = [];
                foreach ($qtyValidator->errors()->messages() as $field => $messages) {
                    $errors["bom.{$bomIndex}.{$field}"] = $messages;
                }

                throw ValidationException::withMessages($errors);
            }
            $mode = $assignment['supply_mode'] ?? null;
            $requiresLineSign = array_key_exists('requires_line_sign', $assignment) && $assignment['requires_line_sign'] !== null
                ? (bool) $assignment['requires_line_sign'] : true;
            $supplierQty = $assignment['supplier_qty'] ?? null;
            $installStepId = (string) ($assignment['step_id'] ?? '');
            $step = $steps[$installStepId] ?? null;
            Execution::require($step !== null, '每条 BOM 物料都需要选择安装工序。');
            $issueStepId = filled($assignment['issue_step_id'] ?? null) ? (string) $assignment['issue_step_id'] : null;
            if ($erp) {
                $key = $assignment['key'] ?? '';
                $row = $source->pull($key);
                Execution::require((bool) $row, 'ERP 物料行重复或与当前快照不符。');
                $material = $erpMaterials->get($row['id']);
                if (blank($mode)) {
                    $mode = $row['supply_mode'] ?? null;
                }
                unset($row['key'], $row['requires_line_sign'], $row['issue_step']);
            } else {
                $material = $source->get($assignment['id'] ?? 0);
                Execution::require($material && (filled($assignment['qty'] ?? null) || ($mode === BomItem::SUPPLY_SUPPLIER_PROVIDED && $supplierQty > 0)), '请填写试制物料和每台数量。');
                $row = ['id' => $material->id, 'code' => $material->code, 'revision' => $assignment['revision'] ?? null, 'qty' => (float) ($assignment['qty'] ?? 0)];
            }

            $materialTracking = $material?->tracking_type ?? 'none';
            $explicitCapture = filled($assignment['capture_mode'] ?? null) ? (string) $assignment['capture_mode'] : null;
            try {
                self::validateCapture($explicitCapture, $materialTracking, $row['code'] ?? $material?->code ?? $row['id']);
            } catch (ValidationException $exception) {
                $this->remapValidationErrors($exception, 'capture_mode', "bom.{$bomIndex}.capture_mode");
            }
            // 继承主数据时不写入字段，避免改变既有路线的质量指纹。
            if ($explicitCapture === null) {
                unset($row['capture_mode']);
            } else {
                $row['capture_mode'] = $explicitCapture;
            }
            $effectiveCapture = $explicitCapture ?? $materialTracking;
            $automatic = blank($mode);
            if ($automatic) {
                $mode = BomService::defaultSupplyMode($effectiveCapture);
            }
            Execution::require(in_array($mode, BomItem::SUPPLY_MODES, true), '请选择有效的供料方式。');
            $bind = $mode === BomItem::SUPPLY_FACTORY_BIND;
            if ($erp && filled($assignment['qty'] ?? null)) {
                Execution::require(! $bind || $assignment['qty'] > 0, '扫码安装物料的每台用量必须大于零。');
                if (! $bind) {
                    $row['qty'] = (float) $assignment['qty'];
                }
            }
            Execution::require($bind ? $row['qty'] > 0 : $row['qty'] >= 0, '扫码安装物料的每台用量必须大于零，其他物料用量不能为负。');
            // Frozen BOMs encode an implicit binding by omission. Preserve explicit choices, including a binding override.
            if ($automatic && $bind) {
                unset($row['supply_mode']);
            } else {
                $row['supply_mode'] = $mode;
            }
            // 默认签收规则不写入快照，保持已有路线的质量指纹不变。
            if (! $requiresLineSign && $mode !== BomItem::SUPPLY_SUPPLIER_PROVIDED) {
                $row['requires_line_sign'] = false;
            }
            if ($supplierQty !== null && (float) $supplierQty > 0) {
                $row['supplier_qty'] = (float) $supplierQty;
            }
            if ($issueStepId !== null) {
                $issueStep = $steps[$issueStepId] ?? null;
                if ($issueStep === null) {
                    throw ValidationException::withMessages(["bom.{$bomIndex}.issue_step_id" => '提前领料工序不存在，请重新选择。']);
                }
                if ($issueStepId !== $installStepId) {
                    if ($mode === BomItem::SUPPLY_SUPPLIER_PROVIDED) {
                        throw ValidationException::withMessages(["bom.{$bomIndex}.issue_step_id" => '供应商随件不走工厂领料，不能设置提前领料工序。']);
                    }
                    if (! empty($stepsById[$issueStepId]['traveler']['pack_to_stock'])) {
                        throw ValidationException::withMessages(["bom.{$bomIndex}.issue_step_id" => '包装入库工序不能作为提前领料工序。']);
                    }
                    if ($graph !== null) {
                        if (! $graph->mustPrecede($issueStepId, $installStepId)) {
                            throw ValidationException::withMessages(["bom.{$bomIndex}.issue_step_id" => '提前领料工序须是安装工序的必经前置工序。']);
                        }
                        if (! RouteGraph::covers($graph->conditionOf($issueStepId), $graph->conditionOf($installStepId))) {
                            throw ValidationException::withMessages(["bom.{$bomIndex}.issue_step_id" => '提前领料工序的选配条件须覆盖安装工序，避免被选配跳过。']);
                        }
                    } elseif ($issueStep >= $step) {
                        throw ValidationException::withMessages(["bom.{$bomIndex}.issue_step_id" => '提前领料工序须排在安装工序之前。']);
                    }
                    $row['issue_step'] = $issueStep;
                }
            }
            $key = $row['id'].':'.$step;
            Execution::require(! isset($seen[$key]), '同一物料在同一道工序只能分配一次。');
            $seen[$key] = true;
            $materials[] = [...$row, 'step' => $step];
        }
        usort($materials, fn ($a, $b) => [$a['step'], $a['id']] <=> [$b['step'], $b['id']]);

        return [$reference, $materials];
    }

    private static function validateCapture(?string $capture, string $tracking, string $code): void
    {
        Execution::require($capture === null || in_array($capture, ['none', 'batch', 'serial'], true), RouteDesignInput::CAPTURE_MODE_ERROR);
        if ($capture !== null && Execution::trackingRank($capture) > Execution::trackingRank($tracking)) {
            Execution::require(false, "物料 {$code} 主数据追溯方式为".Execution::trackingLabel($tracking)
                .'，工艺路线不能要求'.Execution::trackingLabel($capture).'采集；请先到物料主数据修改。');
        }
    }

    public static function qualityFingerprint(array $frozen): string
    {
        return hash('sha256', Execution::json(self::qualityConditions($frozen)));
    }

    public static function hasQualityControls(array $plan): bool
    {
        return ! empty($plan['fqc']) || collect(RouteGraph::applicable($plan)['steps'])->contains(self::hasStepControl(...))
            || collect($plan['steps'])->contains(fn ($step) => ProcessInspectionService::sheets($step['actions'] ?? []) !== []);
    }

    private static function hasStepControl(array $step): bool
    {
        return ! empty($step['test']) || ! empty($step['test_report']) || ! empty($step['checks'])
            || in_array(InspectionDefinition::KIND, array_column($step['actions'] ?? [], 'kind'), true)
            || ! empty($step['ipqc_every']) || ! empty($step['ipqc_daily_first']) || ! empty($step['critical'])
            || ! empty($step['traveler']['pack_to_stock']) || ! empty($step['traveler']['signers'])
            || collect($step['traveler']['stock_feeders'] ?? [])->contains(fn ($task) => ! empty($task['requires_quality']));
    }

    private static function qualityConditions(array $frozen): array
    {
        $steps = collect($frozen['steps']);
        if (isset($frozen['graph'])) {
            $frozen = self::graphQualityConditions($frozen);
            $retained = array_flip(array_column($frozen['steps'] ?? [], 'id'));
            $remaining = [];
            foreach ($steps as $step) {
                if (! isset($retained[$step['id']])) {
                    foreach (ProcessInspectionService::sheets($step['actions']) as $action) {
                        $remaining[$step['id']][$action['id']] = $action['parameters'];
                    }
                }
            }
            if ($frozen === []) {
                return $remaining === [] ? [] : ['inspection_sheets' => $remaining];
            }
            if ($remaining !== []) {
                $frozen['inspection_sheets'] = $remaining;
            }
        } elseif (empty($frozen['fqc'])) {
            $last = $steps->last(self::hasStepControl(...));
            if (! $last) {
                return [];
            }
            // The last quality-controlled step includes the conditions of the ordered steps
            // leading to it. Steps after that check cannot affect its release decision.
            $frozen['steps'] = $steps->takeUntil(fn ($step) => $step['number'] > $last['number'])->all();
            foreach (['bom', 'direct_bom'] as $key) {
                if (isset($frozen[$key])) {
                    $frozen[$key] = array_values(array_filter($frozen[$key], fn ($item) => $item['step'] <= $last['number']));
                }
            }
        }
        unset($frozen['title'], $frozen['notes']);
        foreach ($frozen['steps'] as &$step) {
            unset($step['name'], $step['craft_name']);
            foreach ($step['actions'] as &$action) {
                unset($action['action_version_id'], $action['version'], $action['name']);
                if (! in_array($action['kind'], [InspectionDefinition::KIND, UnitProductionService::BIND_FINAL_SN], true)) {
                    $action['parameters'] = array_map(self::normalizeText(...), $action['parameters']);
                }
                foreach (['parallel_preassembly', 'dual_sign'] as $type) {
                    foreach ($action[$type] as &$task) {
                        unset($task['label']);
                    }
                    unset($task);
                }
            }
            unset($action);
            $step['instruction'] = self::normalizeText($step['instruction']);
            $step['checks'] = array_map(self::normalizeText(...), $step['checks']);
            foreach (['feeders', 'stock_feeders', 'signers'] as $type) {
                foreach ($step['traveler'][$type] ?? [] as $i => $task) {
                    unset($step['traveler'][$type][$i]['label']);
                }
            }
        }
        unset($step);
        $frozen['fqc'] = array_map(self::normalizeText(...), $frozen['fqc']);

        return $frozen;
    }

    private static function graphQualityConditions(array $frozen): array
    {
        $frozen = RouteGraph::applicable($frozen);
        // Work-order applicability is already represented by the selected steps
        // and their effective dependencies, independent of the drawing or choice labels.
        $frozen['graph'] = ['version' => $frozen['graph']['version']];
        if (empty($frozen['fqc'])) {
            $required = [];
            foreach (array_reverse($frozen['steps']) as $step) {
                if (isset($required[$step['id']]) || self::hasStepControl($step)) {
                    $required[$step['id']] = true;
                    $required += array_fill_keys($step['depends_on'], true);
                }
            }
            if ($required === []) {
                return [];
            }
            $frozen['steps'] = array_values(array_filter($frozen['steps'], fn ($step) => isset($required[$step['id']])));
            $numbers = array_fill_keys(array_column($frozen['steps'], 'number'), true);
            foreach (['bom', 'direct_bom'] as $key) {
                if (isset($frozen[$key])) {
                    $frozen[$key] = array_values(array_filter($frozen[$key], fn ($item) => isset($numbers[$item['step']])));
                }
            }
        }
        if (($frozen['direct_bom'] ?? null) === $frozen['bom']) {
            unset($frozen['direct_bom']);
        }
        // Independent branches can be traversed in either order for validation.
        usort($frozen['steps'], fn ($left, $right) => strcmp($left['id'], $right['id']));

        return $frozen;
    }

    private static function normalizeText(?string $input): ?string
    {
        return $input === null ? null : trim(preg_replace('/\s+/u', ' ', $input));
    }

    private function remapValidationErrors(ValidationException $exception, string $fromPrefix, string $toPrefix): never
    {
        $mapped = [];
        foreach ($exception->errors() as $key => $messages) {
            $target = match (true) {
                $key === $fromPrefix, $key === 'execution' => $toPrefix,
                str_starts_with($key, $fromPrefix.'.') => $toPrefix.'.'.substr($key, strlen($fromPrefix) + 1),
                default => $toPrefix.'.'.$key,
            };
            $mapped[$target] = $messages;
        }

        throw ValidationException::withMessages($mapped);
    }
}
