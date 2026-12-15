<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Models\ProductRevision;
use App\Models\PurchaseReceipt;
use App\Models\User;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\FinishedGoodsService;
use App\Services\Execution\MaterialHandoffService;
use App\Services\Execution\OperatorHandoff;
use App\Services\Execution\ReceivingResolutionService;
use App\Services\Execution\ReleaseService;
use App\Services\Execution\SalesDispatchService;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\StationCrafts;
use App\Services\Execution\StationOperation;
use App\Services\Execution\SubstituteApprovals;
use App\Services\Execution\Testing\TestReportPolicy;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\UnitQualityService;
use App\Services\Execution\UnitQualitySignature;
use App\Services\Execution\WorkOrderPlanService;
use App\Services\Production\OperatorWorkstationSelection;
use App\Services\Traceability\SerialTraceService;
use App\Services\Traceability\TestLog\TestLogImporter;
use App\Services\Traceability\TestLog\TestRun;
use App\Support\InspectionPermissions;
use App\Support\UnitSerialisation;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ExecutionActionController extends Controller
{
    private const RECOVERABLE = [
        'dispatch-material', 'sign-material', 'return-material', 'extra', 'approve-extra',
        'launch', 'label', 'start', 'route-task', 'finish', 'bind', 'remove',
        'ipqc', 'rework', 'claim', 'repair', 'store-product', 'station-actions', 'install-preassembly',
    ];

    public function __invoke(Request $request, string $action, StationOperation $operation): RedirectResponse|JsonResponse
    {
        if (in_array($action, self::RECOVERABLE, true)) {
            return $operation->capture($request, fn () => $this->perform($request, $action));
        }

        abort_if($request->hasHeader('Idempotency-Key'), 400);

        return $this->perform($request, $action);
    }

    private function perform(Request $request, string $action): RedirectResponse
    {
        if (in_array($action, UnitQualitySignature::ACTIONS, true)) {
            $unit = app(UnitQualitySignatureController::class)->submitFromWeb($request, $action);

            return $this->redirectAfterAction($request, $action, $unit->serial_no ?: $unit->psn);
        }
        $actor = $request->user();
        $id = 'required|integer|min:1';
        $text = 'required|string|max:100';
        $identifier = 'string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH;
        $qty = 'required|numeric|decimal:0,4|min:0.0001|max:999999999';
        $reason = 'required|string|max:1500';
        $planQty = 'integer|min:1|max:999999';
        $checks = ['checks' => 'present|array', 'checks.*' => 'string|max:200|distinct:strict'];
        $order = ['order_id' => $id];
        $unit = ['serial' => 'required|'.$identifier];
        $station = ['number' => $id, 'station_id' => $id];
        $entries = ['records' => 'sometimes|array|max:16', 'records.*' => 'required|string|max:250', 'feeders' => 'sometimes|array|max:16', 'feeders.*' => 'required|string|max:100'];
        $rules = match ($action) {
            'configure' => ['revision_id' => $id, 'rules' => 'required|array|min:1', 'rules.*.number' => $id, 'rules.*.timed' => 'required|boolean',
                'rules.*.critical' => 'required|boolean', 'rules.*.test' => 'required|boolean', 'rules.*.ipqc_every' => 'required|integer|min:0|max:999999',
                'rules.*.checks' => 'present|array', 'rules.*.checks.*' => 'string|max:200', 'fqc' => 'required|array|min:1', 'fqc.*' => 'string|max:200|distinct:strict',
                ...TestReportPolicy::rules('rules.*.test_report')],
            'approve-recipe' => ['revision_id' => $id, 'recipe' => 'nullable|string|size:64'],
            'create-order' => ['order_no' => $text, 'sales_order' => 'nullable|string|max:80', 'sales_line_id' => 'nullable|integer|min:1',
                'revision_id' => $id, 'line_id' => 'required_without:splits|integer|min:1',
                'quantity' => 'required_without:splits|'.$planQty, 'splits' => 'sometimes|required|array|min:1|prohibits:line_id,quantity',
                'splits.*.line_id' => $id.'|distinct', 'splits.*.quantity' => 'required|'.$planQty],
            'adjust-plan' => [...$order, 'request_key' => 'required|string|max:64', 'new_target' => [Rule::requiredIf(! $request->boolean('cancel_remaining')), 'integer', 'min:0', 'max:999999'],
                'cancel_remaining' => 'sometimes|boolean', 'reason' => $reason],
            'register-scrap' => [...$order, ...$unit, 'approval_reference' => 'required|string|max:150',
                'approved_by_name' => $text, 'approved_on' => 'required|date_format:Y-m-d|before_or_equal:today', 'reason' => $reason],
            'authorize-replacement' => [...$order, ...$unit],
            'change-revision' => [...$order, 'revision_id' => $id, 'reason' => $reason],
            'qualify' => ['person_id' => $id, 'station_id' => $id, 'expiry' => 'required|date_format:Y-m-d|after_or_equal:today'],
            'certify' => ['qualification_id' => $id],
            'create-craft' => ['name' => $text],
            'qualification-crafts' => ['qualification_id' => $id, 'craft_ids' => 'present|array|max:50', 'craft_ids.*' => $id.'|distinct'],
            'dispatch-material' => [...$order, 'lot' => $text, 'quantity' => $qty, 'reference' => $text,
                'substitute_approval_id' => 'nullable|integer|min:1', 'substitute_selection' => 'nullable|string|json|max:120'],
            'sign-material' => [...$order, 'transfer_id' => $id, 'lot' => $text, 'quantity' => 'required|numeric|decimal:0,4|min:0|max:999999999'],
            'supplement-material', 'write-off-material' => [...$order, 'transfer_id' => $id, 'lot' => $text, 'quantity' => $qty, 'reference' => $text, 'reason' => $reason],
            'return-material' => [...$order, 'transfer_id' => $id, 'lot' => $text, 'quantity' => $qty, 'reference' => $text, 'reason' => $reason],
            'extra' => [...$order, 'material_id' => $id, 'material_revision' => 'nullable|string|max:80', 'quantity' => $qty, 'reason' => $reason],
            'approve-extra' => [...$order, 'request_id' => $id, 'side' => 'required|in:engineering,quality'],
            'register-substitute' => [...$order, 'bom_line' => 'required|string|json|max:250', 'scope' => 'required|in:long,order',
                'actual_material_code' => $text, 'actual_revision' => 'nullable|string|max:80',
                'primary_quantity' => 'required|numeric|decimal:0,4|min:0.0001|max:99999',
                'actual_quantity' => 'required|numeric|decimal:0,4|min:0.0001|max:99999',
                'valid_from' => 'required|date_format:Y-m-d', 'valid_until' => 'nullable|date_format:Y-m-d|after_or_equal:valid_from',
                'engineering_reference' => 'required|string|max:150', 'requires_quality' => 'required|boolean', 'reason' => $reason],
            'confirm-substitute-quality' => [...$order, 'substitute_approval_id' => $id, 'quality_reference' => 'required|string|max:150'],
            'revoke-substitute' => [...$order, 'substitute_approval_id' => $id, 'reason' => $reason],
            'launch' => [...$order, 'psn' => 'nullable|'.$identifier, 'station_id' => $id, 'sn' => 'nullable|'.$identifier, 'request_key' => 'nullable|uuid'],
            'label' => [...$unit, 'sn' => 'required|'.$identifier, 'station_id' => $id],
            'start' => [...$unit, ...$station, 'unit_id' => 'required_if:time_mode,scan|integer|min:1', 'time_mode' => 'sometimes|in:scan,manual'],
            'return-station' => [...$unit, ...$station, 'reason' => $reason],
            'training-test' => [...$unit, 'number' => $id, 'verdict' => 'required|in:pass,fail'],
            'route-task' => [...$unit, ...$station, 'kind' => 'required|in:feeder,signer', 'key' => 'required|string|max:48', 'reference' => 'nullable|string|max:100', 'notes' => 'nullable|string|max:500'],
            'station-actions' => [...$unit, ...$station, ...$checks, ...$entries],
            'install-preassembly' => [...$unit, ...$station, 'stock_feeders' => 'required|array|max:16',
                'stock_feeders.*' => 'required|array|max:20', 'stock_feeders.*.*' => 'required|string|max:32'],
            'finish' => [...$unit, ...$station, ...$checks, ...$entries, 'unit_id' => 'sometimes|integer|min:1',
                'stock_feeders' => 'sometimes|array|max:16', 'stock_feeders.*' => 'required|array|max:20', 'stock_feeders.*.*' => 'required|string|max:32'],
            'bind' => [...$unit, 'station_id' => $id, 'number' => 'sometimes|integer|min:1', 'lot' => $text, 'quantity' => $qty, 'substitute_approval_id' => 'nullable|integer|min:1'],
            'remove' => [...$unit, 'station_id' => $id, 'number' => 'sometimes|integer|min:1', 'component_id' => $id, 'reason' => $reason],
            'ipqc' => [...$unit, 'number' => $id, 'station_id' => 'sometimes|integer|min:1', 'passed' => 'required|boolean', 'scope' => 'required|in:unit,batch', 'reason' => $reason],
            'rework' => [...$unit, 'number' => $id, 'test_step' => $id, 'reason' => $reason],
            'claim' => [...$unit, 'station_id' => 'sometimes|integer|min:1', 'scanned_unit' => 'sometimes|'.$identifier],
            'repair' => [...$unit, 'station_id' => 'sometimes|integer|min:1', 'reason' => $reason],
            'supplement' => [...$unit, 'station_id' => $id, 'number' => 'sometimes|integer|min:1', 'run_id' => $text, 'verdict' => 'required|in:pass,fail,rework', 'ended_at' => 'required|date', 'reason' => $reason, 'original' => 'required|file|max:10240'],
            'store-product' => [...$unit, 'bin' => $text, 'station_id' => 'sometimes|integer|min:1', 'checks' => 'sometimes|array', 'checks.*' => 'string|max:200', ...$entries],
            'reverse-product' => [...$unit, 'reason' => $reason],
            'resolution' => ['receipt_id' => $id, 'quantity' => 'required_without:batches|nullable|numeric|decimal:0,4|min:0.0001|max:999999999999.9999',
                'batches' => 'sometimes|array|list|max:100', 'batches.*' => 'array:reference,accepted_qty',
                'batches.*.reference' => 'required|string|max:100|distinct:strict', 'batches.*.accepted_qty' => 'required|numeric|decimal:0,4|min:0|max:999999999999.9999',
                'deviation' => 'required|boolean', 'reason' => $reason],
            'allow-return' => ['receipt_id' => $id], 'supplier-return' => ['receipt_id' => $id, 'reference' => $text, 'quantity' => $qty, 'reason' => $reason, 'supplier_batch' => 'nullable|string|max:100'],
            'approve-resolution' => ['receipt_id' => $id, 'side' => 'required|in:engineering,purchasing'],
            'shipment' => ['shipment_no' => $text, 'sales_order' => $text, 'rows' => 'required|array|min:1|max:500', 'rows.*.line' => $text,
                'rows.*.serial' => 'required|'.$identifier],
            default => abort(404),
        };
        $d = $request->validate([...$rules, 'operation_release' => 'sometimes|integer|min:1', 'operation_cycle' => 'sometimes|integer|min:1']);
        $unitCode = $d['serial'] ?? null;
        $resultOrder = null;
        $createdShipment = null;
        $warning = null;
        $filePath = null;
        try {
            DB::transaction(function () use ($action, $d, $actor, $request, &$unitCode, &$resultOrder, &$createdShipment, &$filePath, &$warning) {
                $release = app(ReleaseService::class);
                $material = app(MaterialHandoffService::class);
                $production = app(UnitProductionService::class);
                $quality = app(UnitQualityService::class);
                $lotQuality = app(ReceivingResolutionService::class);
                $trace = app(SerialTraceService::class);
                $shiftSupport = in_array($action, ['launch', 'start', 'finish', 'bind', 'remove', 'return-station', 'station-actions', 'install-preassembly'], true)
                    || ($action === 'route-task' && $d['kind'] === 'feeder');
                $order = isset($d['order_id']) ? Execution::order($d['order_id'], $actor, shiftSupport: $shiftSupport) : null;
                if ($order && in_array($action, ['register-scrap', 'authorize-replacement'], true)) {
                    Execution::require(Execution::lookup($d['serial'], $actor)?->work_order_id === $order->id, '整机与所选工单不匹配。');
                }
                $unit = isset($d['serial']) ? Execution::unit($d['serial'], $actor, shiftSupport: $shiftSupport) : null;
                if ($unit && isset($d['operation_release'], $d['operation_cycle'], $d['number'])) {
                    $card = Execution::card($unit);
                    Execution::require((int) $card->release_id === (int) $d['operation_release']
                        && Execution::stepCycle($card, (int) $d['number']) === (int) $d['operation_cycle'], '本台工序或版本已变化，请刷新流转卡。');
                }
                if ($shiftSupport) {
                    app(ShiftSupport::class)->guardStation($actor, (int) ($order?->line_id ?? $unit->workOrder->line_id), (int) $d['station_id']);
                }
                $handoff = app(OperatorHandoff::class);
                $pending = $handoff->context($request);
                if ($pending && $unit && $pending['unit_id'] === $unit->id
                    && in_array($action, ['start', 'finish', 'bind', 'remove', 'route-task', 'station-actions', 'install-preassembly'], true)
                    && (! isset($d['number']) || (int) $d['number'] === $pending['step'])) {
                    $work = $handoff->step($unit, $pending['station_id'], $pending['step']);
                    Execution::require(! $work || $work[1]['number'] !== $pending['step'], '请先在流转卡扫描当前整机码接手。');
                }
                if ($order) {
                    Execution::require((bool) $order->execution_release_id, '请选择已锁版的逐台工单。');
                    $resultOrder = $order->order_no;
                }
                $revision = isset($d['revision_id']) ? ProductRevision::whereHas('productType', fn ($q) => $q->where('tenant_id', $actor->tenant_id))->findOrFail($d['revision_id']) : null;
                switch ($action) {
                    case 'configure': $release->configure($revision, $d['rules'], $d['fqc'], $actor);
                        break;
                    case 'approve-recipe': $release->approve($revision, $actor, $d['recipe'] ?? null);
                        break;
                    case 'create-order':
                        $result = app(WorkOrderPlanService::class)->create($d, $revision, $actor);
                        $resultOrder = $result['order']->order_no;
                        $warning = $result['warning'];
                        break;
                    case 'adjust-plan':
                        app(WorkOrderPlanService::class)->adjust($order, $d, $actor);
                        break;
                    case 'register-scrap':
                        app(WorkOrderPlanService::class)->recordScrap($order, $unit, $d, $actor);
                        $unitCode = null;
                        break;
                    case 'authorize-replacement':
                        app(WorkOrderPlanService::class)->requestReplacement($order, $unit, $actor);
                        $unitCode = null;
                        break;
                    case 'change-revision': $release->changeRemaining($order->id, $revision, $d['reason'], $actor);
                        break;
                    case 'qualify': $quality->assign(User::findOrFail($d['person_id']), Workstation::findOrFail($d['station_id']), $d['expiry'], $actor);
                        break;
                    case 'certify': $quality->certify($d['qualification_id'], $actor);
                        break;
                    case 'create-craft': StationCrafts::create($actor, $d['name']);
                        break;
                    case 'qualification-crafts': StationCrafts::replace($actor, (int) $d['qualification_id'], $d['craft_ids']);
                        break;
                    case 'dispatch-material':
                        $selection = isset($d['substitute_selection'])
                            ? validator((array) json_decode($d['substitute_selection'], true), [
                                'approval_id' => 'required|integer|min:1', 'release_id' => 'required|integer|min:1',
                            ])->validate() : [];
                        $approvalId = $selection['approval_id'] ?? $d['substitute_approval_id'] ?? null;
                        $material->dispatch($order, $d['lot'], (float) $d['quantity'], $d['reference'], $actor,
                            $approvalId === null ? null : (int) $approvalId,
                            isset($selection['release_id']) ? (int) $selection['release_id'] : null);
                        break;
                    case 'sign-material': $material->sign($order, $d['transfer_id'], $d['lot'], (float) $d['quantity'], $actor);
                        break;
                    case 'supplement-material': case 'write-off-material':
                        $material->adjustDiscrepancy($order, $d['transfer_id'], $d['lot'], (float) $d['quantity'], $d['reference'], $d['reason'], $actor, $action === 'write-off-material');
                        break;
                    case 'return-material': $material->returnMaterial($order, $d['transfer_id'], $d['lot'], (float) $d['quantity'], $d['reference'], $d['reason'], $actor);
                        break;
                    case 'extra': $material->extra($order, $d['material_id'], (float) $d['quantity'], $d['reason'], $actor, $d['material_revision'] ?? null);
                        break;
                    case 'approve-extra': $material->approve($order, $d['request_id'], $d['side'], $actor);
                        break;
                    case 'register-substitute':
                        $primary = validator((array) json_decode($d['bom_line'], true), [
                            'step_no' => 'required|integer|min:1', 'primary_material_id' => 'required|integer|min:1',
                            'primary_revision' => 'present|nullable|string|max:80',
                        ])->validate();
                        app(SubstituteApprovals::class)->register($order, [...$d, ...$primary], $actor);
                        break;
                    case 'confirm-substitute-quality':
                        app(SubstituteApprovals::class)->confirmQuality($order, (int) $d['substitute_approval_id'], $d['quality_reference'], $actor);
                        break;
                    case 'revoke-substitute':
                        app(SubstituteApprovals::class)->revoke($order, (int) $d['substitute_approval_id'], $d['reason'], $actor);
                        break;
                    case 'launch':
                        $selected = app(OperatorWorkstationSelection::class)->storedWorkstationId($request);
                        Execution::require(! isset($d['request_key']) || $selected === null || $selected === (int) $d['station_id'], '请在当前登录的工位登记标签。');
                        $unitCode = $production->launch($order, $d['psn'] ?? '', $actor, (int) $d['station_id'], $d['sn'] ?? null,
                            $d['request_key'] ?? null, shiftSupport: true)->display_id;
                        break;
                    case 'label':
                        Execution::authorize($actor, Execution::OPERATE);
                        $card = Execution::card($unit);
                        $last = collect(Execution::plan($card->release_id)['steps'])->last();
                        $station = app(StationAssignments::class)->at($unit, $card, $last, $actor, (int) $d['station_id']);
                        Execution::require($unit->psn && (! $unit->serial_no || $unit->serial_no === $d['sn']), '请在正确工位绑定本台未占用的成品编号。');
                        $trace->bindProcessSerial($d['sn'], $unit->psn, $actor, ['work_order_id' => $unit->work_order_id, 'workstation_id' => $station]);
                        $unitCode = $d['sn'];
                        break;
                    case 'start':
                        Execution::require(! isset($d['unit_id']) || (int) $d['unit_id'] === $unit->id, '扫描的整机编号与当前流转卡不符。');
                        $production->start($unit, (int) $d['number'], (int) $d['station_id'], $actor, $d['time_mode'] ?? 'manual', shiftSupport: true);
                        break;
                    case 'return-station': $production->returnStation($unit, (int) $d['number'], (int) $d['station_id'], $actor, $d['reason'], shiftSupport: true);
                        break;
                    case 'training-test': app(\App\Services\Execution\LocalTrainingTester::class)->record($unit, (int) $d['number'], $d['verdict'], $actor);
                        break;
                    case 'route-task': app(\App\Services\Execution\RouteRequirements::class)->record($unit, (int) $d['number'], $d['kind'], $d['key'], (int) $d['station_id'], $d['reference'] ?? null, $d['notes'] ?? null, $actor);
                        break;
                    case 'station-actions':
                        $production->recordStationActions($unit, (int) $d['number'], (int) $d['station_id'], $d['checks'], $d['records'] ?? [], $actor, shiftSupport: true);
                        break;
                    case 'install-preassembly':
                        $production->installPreassembly($unit, (int) $d['number'], (int) $d['station_id'], $d['stock_feeders'], $actor, shiftSupport: true);
                        break;
                    case 'finish':
                        Execution::require(! isset($d['unit_id']) || (int) $d['unit_id'] === $unit->id, '扫描的整机编号与当前流转卡不符。');
                        $production->finish($unit, (int) $d['number'], (int) $d['station_id'], $d['checks'], $actor,
                            $d['feeders'] ?? [], $d['records'] ?? [], stockScans: $d['stock_feeders'] ?? [], shiftSupport: true);
                        break;
                    case 'bind': Execution::card($unit);
                        $trace->bindComponent($unit, $d['lot'], $actor, ['workstation_id' => (int) $d['station_id'],
                            'step_number' => $d['number'] ?? null, 'quantity' => (float) $d['quantity'],
                            'substitute_approval_id' => $d['substitute_approval_id'] ?? null], shiftSupport: true);
                        break;
                    case 'remove':
                        $card = Execution::card($unit);
                        $component = $unit->components()->findOrFail($d['component_id']);
                        if (isset($d['number']) && Execution::hasGraph(Execution::plan($card->release_id))) {
                            $boundStep = \App\Models\BatchStep::whereKey($component->batch_step_id)->value('step_number');
                            Execution::require((int) $boundStep === (int) $d['number'], '该部件不属于选中的工序。');
                        }
                        $trace->unbindComponent($component, $actor, $d['reason'], (int) $d['station_id'], shiftSupport: true);
                        break;
                    case 'ipqc': $quality->ipqc($unit, (int) $d['number'], (bool) $d['passed'], $d['scope'] === 'batch', $d['reason'], $actor, $request->integer('station_id') ?: null);
                        break;
                    case 'rework': $quality->openRework($unit, (int) $d['number'], (int) $d['test_step'], $d['reason'], $actor);
                        break;
                    case 'claim': case 'repair': $quality->repair($unit, $action, $d['reason'] ?? '', $actor,
                        $request->integer('station_id') ?: null, $d['scanned_unit'] ?? null);
                        break;
                    case 'supplement':
                        Execution::authorize($actor, Execution::QUALITY);
                        $station = Workstation::findOrFail($d['station_id']);
                        $file = $request->file('original');
                        $filePath = $file->store('execution-evidence/'.($actor->tenant_id ?? 0), 'local');
                        Execution::require((bool) $filePath, '原始测试记录保存失败。');
                        $proof = ['path' => $filePath, 'sha256' => hash_file('sha256', $file->getRealPath()), 'reason' => $d['reason']];
                        $run = new TestRun($unit->display_id, $unit->psn, $d['run_id'], $d['verdict'], null, CarbonImmutable::parse($d['ended_at']), $station->code, null, $actor->username);
                        $result = app(TestLogImporter::class)->import($run, [
                            'operator' => $actor, 'workstation' => $station, 'source' => 'quality_supplement', 'manual_evidence' => $proof,
                            'operation_number' => isset($d['number']) ? (int) $d['number'] : null,
                        ]);
                        if ($result['status'] === TestLogImporter::DUPLICATE) {
                            Storage::disk('local')->delete($filePath);
                        }
                        break;
                    case 'store-product': app(FinishedGoodsService::class)->store($unit, $d['bin'], $actor, $d['checks'] ?? [], $d['records'] ?? [], $d['feeders'] ?? [], $request->integer('station_id') ?: null);
                        break;
                    case 'reverse-product':
                        Execution::authorize($actor, InspectionPermissions::RECEIVE);
                        $link = DB::table('execution_stock_units')->where('card_id', Execution::card($unit)->id)->firstOrFail();
                        app(\App\Services\Warehouse\StockDocumentService::class)->cancel(\App\Models\StockDocument::findOrFail($link->stock_document_id), $actor, $d['reason']);
                        Execution::event($unit, $actor, 'finished_receipt_reversed', ['reason' => $d['reason']]);
                        break;
                    case 'resolution': $lotQuality->propose(PurchaseReceipt::findOrFail($d['receipt_id']), isset($d['quantity']) ? (float) $d['quantity'] : null, (bool) $d['deviation'], $d['reason'], $actor, $d['batches'] ?? null);
                        break;
                    case 'allow-return': $lotQuality->allowReturn(PurchaseReceipt::findOrFail($d['receipt_id']), $actor);
                        break;
                    case 'supplier-return': $lotQuality->returnToSupplier(PurchaseReceipt::findOrFail($d['receipt_id']), $d['reference'], (float) $d['quantity'], $d['reason'], $actor, $d['supplier_batch'] ?? null);
                        break;
                    case 'approve-resolution': $lotQuality->approve(PurchaseReceipt::findOrFail($d['receipt_id']), $d['side'], $actor);
                        break;
                    case 'shipment': $createdShipment = app(SalesDispatchService::class)->create($d['shipment_no'], $d['sales_order'], $d['rows'], $actor);
                        break;
                }
            }, $action === 'finish' ? 3 : 1);
        } catch (\Throwable $error) {
            if ($filePath && Storage::disk('local')->exists($filePath)) {
                Storage::disk('local')->delete($filePath);
            }
            if ($error instanceof \App\Services\Traceability\BindingException || $error instanceof \DomainException) {
                throw \Illuminate\Validation\ValidationException::withMessages(['execution' => $error->getMessage()]);
            }
            throw $error;
        }
        if ($createdShipment) {
            return redirect('/logistics/loading/'.$createdShipment->id);
        }

        return $this->redirectAfterAction($request, $action, $unitCode, $resultOrder, $warning);
    }

    private function redirectAfterAction(Request $request, string $action, ?string $unitCode, ?string $resultOrder = null, ?string $warning = null): RedirectResponse
    {
        $actor = $request->user();
        if ($request->boolean('return_traveler') && $unitCode && ($performed = Execution::lookup($unitCode, $actor))) {
            $name = $actor->hasRole('Admin') && \App\Support\ViewAs::current($request) !== \App\Support\ViewAs::OPERATOR
                ? 'admin.work-orders.traveler' : 'operator.work-order.traveler';

            return redirect()->route($name, ['workOrder' => $performed->work_order_id, 'unit' => $performed->id,
                'node' => $action === 'finish' ? null : $request->string('traveler_node')->limit(70)->toString(),
                'tab' => $request->string('traveler_tab')->limit(20)->toString(),
                'workstation' => $request->integer('traveler_workstation') ?: null])
                ->with('success', '作业记录已保存。');
        }
        $area = in_array($action, ['create-order', 'adjust-plan', 'register-scrap', 'authorize-replacement', 'create-craft', 'qualification-crafts'], true)
            ? 'setup' : $request->input('area', 'production');

        return redirect()->route('operator.execution.index', array_filter(['order' => $resultOrder, 'serial' => $unitCode, 'area' => $area]))
            ->with($warning ? 'warning' : 'success', $warning ?? '操作已登记。');
    }
}
