<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Enums\PalletStatus;
use App\Http\Controllers\Web\Operator\StationTerminalWorkController;
use App\Http\Controllers\Web\Packaging\LabelPrintController;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionRequest;
use App\Http\Requests\Execution\StationTerminalWorkRequest;
use App\Models\ExecutionBadPartCase;
use App\Models\Pallet;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\StationTerminal;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\FinishedGoodsService;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\RouteRequirements;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\StationTerminalExecution;
use App\Services\Execution\StationTerminalWork;
use App\Services\Execution\Testing\TestReportService;
use App\Services\Execution\UnitQualityService;
use App\Services\Execution\UnitQualitySignature;
use App\Services\Execution\UnitShortageService;
use App\Services\Packaging\UnitPackingService;
use App\Services\Quality\MaterialLotStopService;
use App\Support\UnitSerialisation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TerminalInlineController
{
    public function __construct(private OrderTravelerController $orders, private UnitPackingService $packing, private FinishedGoodsService $goods) {}

    private function station(Request $request): Workstation
    {
        $actor = $request->user();
        abort_unless($actor && $actor->isUserAccount() && ! $actor->force_password_change, 403);
        abort_unless(filled($request->header('X-Station-Session')), 401);
        $binding = $request->attributes->get('stationTerminal');

        return Workstation::where('is_active', true)->whereHas('line', fn ($q) => $q->where('tenant_id', $actor->tenant_id))
            ->findOrFail($binding->workstation_id);
    }

    public function identifySecondary(StationTerminalWorkRequest $request, StationBadgeAccess $badges, UnitQualitySignature $signatures): JsonResponse
    {
        $terminal = $request->attributes->get('stationTerminal');
        $data = $request->validated();
        $signer = $badges->secondarySigner($terminal, $data);
        $unit = OrderTravelerController::unit($signer, $data['unit_id'], shiftSupport: true);
        $focus = $this->secondaryFocus($unit, $terminal, $signer, $data);

        $checks = $focus['checks'];
        unset($focus['checks']);

        return response()->json($signatures->prepareSecondary($terminal, $signer, $focus) + ['checks' => $checks]);
    }

    private function secondaryFocus(SerialUnit $unit, StationTerminal $terminal, User $signer, array $data): array
    {
        $station = $terminal->workstation;
        abort_unless($unit->workOrder->line_id === $station->line_id, 404);
        $card = Execution::card($unit);
        OrderTravelerController::checkFocus($card, $data);
        $job = app(StationTerminalWork::class)->forUnit($unit, $station, $signer, $data['step'] ?? null);
        $kind = $data['kind'];
        $next = $job['next'] ?? [];
        $permitted = match ($kind) {
            'ipqc' => $next['can_ipqc'] ?? false,
            'supervisor' => $next['can_supervisor_sign'] ?? false,
            'fqc' => ($job['mode'] ?? null) === 'fqc' && $job['can_fqc'],
        };
        Execution::require($permitted && ! isset($job['choices']), '该工位当前没有匹配的待签项目，请核对设备、工序及签认角色。');
        $action = $next['action_id'] ?? null;
        abort_if((isset($data['step']) && (int) $data['step'] !== $job['step'])
            || (isset($data['cycle']) && (int) $data['cycle'] !== $job['cycle'])
            || (isset($data['action_id']) && $data['action_id'] !== $action), 409, '待签工序或检验表已变化。');

        return ['kind' => $kind, 'unit_id' => $unit->id, 'step' => $job['step'], 'cycle' => $job['cycle'],
            'release' => $job['release'], 'action_id' => $action, 'checks' => $kind === 'fqc' ? ($job['checks'] ?? []) : [],
            'sheet_digest' => $action === null ? null : app(ProcessInspectionService::class)
                ->computeDigest($card, $job['step'], $job['cycle'], $action)];
    }

    public function executeSecondary(StationTerminalWorkRequest $request, StationBadgeAccess $badges, UnitQualitySignature $signatures): JsonResponse
    {
        $terminal = $request->attributes->get('stationTerminal');
        $data = $request->validated();

        $challenge = $signatures->secondaryChallenge($terminal, $data);
        $signer = $badges->secondarySigner($terminal, $challenge);
        // Database-backed failed attempts must survive a rejected signature.
        $signatures->verifyInspectionCredential($signer, $signer->id, $data['quality_method'], $data['quality_credential']);

        return DB::transaction(function () use ($terminal, $data, $badges, $signatures, $challenge) {
            $signer = $badges->secondarySigner($terminal, $challenge);
            $signatures->assertSecondaryCredential($signer, $data['quality_method'], $data['quality_credential']);
            $unit = OrderTravelerController::unit($signer, $challenge['unit_id'], lock: true, shiftSupport: true);
            abort_unless($unit->workOrder->line_id === $terminal->workstation->line_id, 404);
            $card = Execution::card($unit);
            OrderTravelerController::checkFocus($card, $challenge);
            $identity = null;
            if (isset($data['operation'])) {
                $identity = ['worker_session' => hash('sha256', 'secondary:'.$terminal->id.':'.$terminal->revision),
                    'operation_id' => strtolower($data['operation'])];
                $digest = hash_hmac('sha256', Execution::json($data), (string) config('app.key'));
                $receipt = DB::table('station_terminal_work_receipts')->where($identity)->first();
                if ($receipt) {
                    abort_unless($challenge['expires_at'] > now()->timestamp, 409, '次签核验已过期，请重新核验身份。');
                    abort_unless(hash_equals($receipt->digest, $digest), 409, '该请求编号已用于其他签认。');

                    return response()->json(json_decode($receipt->result, true, flags: JSON_THROW_ON_ERROR));
                }
            }
            abort_if(DB::table('execution_signatures')->where('id', $challenge['id'])->exists(), 409, '本次签认已使用，请重新核验身份。');
            $focus = $this->secondaryFocus($unit, $terminal, $signer, $challenge);
            abort_unless($focus['sheet_digest'] === $challenge['sheet_digest'] && $challenge['expires_at'] > now()->timestamp,
                409, '签认内容已变化或核验已过期，请重新核验身份。');
            $this->performSecondary($unit, $terminal, $signer, $challenge, $data);
            $result = ['status' => 'signed', 'kind' => $focus['kind'], 'unit_id' => $unit->id,
                'signer_id' => $signer->id, 'message' => '次签已完成。'];
            if ($identity) {
                DB::table('station_terminal_work_receipts')->insert([...$identity, 'digest' => $digest,
                    'result' => Execution::json($result), 'created_at' => now()]);
            }

            return response()->json($result);
        });
    }

    private function performSecondary(SerialUnit $unit, StationTerminal $terminal, User $signer, array $challenge, array $data): void
    {
        $station = $terminal->workstation_id;
        $step = $challenge['step'];
        $cycle = $challenge['cycle'];
        $action = $challenge['action_id'];
        $kind = $challenge['kind'];
        $method = $data['quality_method'];
        $card = Execution::card($unit);
        $inspection = app(ProcessInspectionService::class);
        $details = ['kind' => $kind, 'step' => $step, 'cycle' => $cycle, 'action_id' => $action,
            'primary_operator_id' => $terminal->active_user_id, 'signer_id' => $signer->id, 'method' => $method,
            'badge_id' => $challenge['badge_id'], 'badge_issued_version' => $challenge['badge_issued_version'],
            'signature_id' => $challenge['id'], 'terminal_id' => $terminal->id];
        DB::table('execution_signatures')->insert([
            'id' => $challenge['id'], 'action' => $kind, 'user_id' => $signer->id, 'serial_unit_id' => $unit->id,
            'card_id' => $card->id, 'cycle' => $card->cycle, 'method' => $method, 'verified_at' => now(),
            'payload_digest' => hash('sha256', Execution::json([$details, $data['items'] ?? [], $data['checks'] ?? []])),
        ]);
        if ($kind === 'ipqc') {
            Execution::require(! empty($data['items']) && collect($data['items'])->every(fn ($entry) => filled($entry['value'])),
                '请提交待复核的 IPQC 检验项及实测结果。');
            $inspection->recordItems($unit, $step, $cycle, $action, $data['items'], $station, $signer,
                shiftSupport: true, inspectorRole: 'ipqc');
        } elseif ($kind === 'supervisor') {
            $inspection->signInspection($unit, $step, $cycle, $action, 'supervisor', $station, $signer,
                ['quality_method' => $method, 'quality_credential' => $data['quality_credential']], shiftSupport: true, terminal: $terminal);
        } else {
            app(UnitQualityService::class)->signFqc($unit, $data['checks'] ?? [], $signer, $station, $challenge['id']);
        }
        Execution::event($unit, $signer, 'terminal_secondary_signed', $details, $station);
    }

    public function inspect(ExecutionRequest $request, ?int $evidence = null)
    {
        [$unit, $station] = $this->inspectionFocus($request, $evidence);

        return $this->orders->inspect($request, $unit->id, $evidence, $station->id);
    }

    public function inspectionFocus(ExecutionRequest $request, ?int $evidence): array
    {
        $station = $this->station($request);
        $data = $request->validated();
        $command = $request->command();
        if ($command === 'ng-hold') {
            abort_unless(ProcessInspectionService::canTriggerNgHold($request->user()), 403, '仅质量员或系统管理员可执行过程检验 NG 冻结。');
        }
        abort_if(isset($data['station_id']) && (int) $data['station_id'] !== $station->id, 403);
        $id = $data['unit_id'] ?? null;
        if ($id === null && $evidence !== null) {
            $id = DB::table(ProcessInspectionService::EVIDENCE)->where('tenant_id', $request->user()->tenant_id)->where('id', $evidence)
                ->firstOrFail(['serial_unit_id'])->serial_unit_id;
        }
        abort_unless($id, 422, 'Select the unit at this station.');
        $unit = app(ProcessInspectionService::class)->lockUnit((int) $id, $request->user(), shiftSupport: true);
        app(StationTerminalExecution::class)->authorizeInspection($unit, $station, $request->user(), $data,
            hash('sha256', $request->attributes->get('stationTerminal')->session_id),
            (in_array($command, ['sign', 'sign-prepare'], true) && in_array($data['role'] ?? null, ['mutual', 'supervisor'], true))
                || ($command === 'record' && ($data['inspector_role'] ?? 'self') === 'ipqc')
                || $command === 'ng-hold',
            in_array($command, ['evidence-upload', 'evidence-delete', 'mobile-token', 'ng-hold'], true));

        return [$unit, $station];
    }

    public function evidence(Request $request, int $evidence)
    {
        $station = $this->station($request);
        $actor = $request->user();

        return app(ProcessInspectionService::class)->streamEvidence($evidence, $actor, $station);
    }

    public function test(ExecutionRequest $request)
    {
        $station = $this->station($request);
        $actor = $request->user();
        $data = $request->validated();
        $task = $this->testContext($request, $station);
        $file = $request->file('original');
        $result = match ($request->command()) {
            'inline-manual' => $this->orders->manualReport($task->id, $data, $request),
            'inline-upload' => $this->orders->uploadReport($request, $station->id, $task->id),
            'inline-interrupt' => app(TestReportService::class)->interrupt($task->id, $data['reason'], $actor, $file?->get(), $file?->getClientOriginalName()),
        };

        return ExecutionJson::success($result, $request->command() === 'inline-interrupt' ? 200 : 201);
    }

    private function testContext(ExecutionRequest $request, Workstation $station): object
    {
        $actor = $request->user();
        $data = $request->validated();
        Execution::authorize($actor, Execution::DEVICE);
        $unit = OrderTravelerController::unit($actor, $data['unit_id'], lock: true);
        $card = Execution::card($unit);
        OrderTravelerController::checkFocus($card, $data);
        $task = DB::table('execution_test_tasks')->where(['id' => $data['task'], 'card_id' => $card->id])->firstOrFail();
        abort_if((int) $task->step_no !== (int) $data['step'] || (int) $task->cycle !== (int) $data['cycle']
            || (int) $task->workstation_id !== $station->id, 409, '当前测试任务与工位焦点整机不一致，请刷新后重试。');
        abort_unless((int) $task->tester_id === $actor->id, 403);
        $step = Execution::unitStep(Execution::plan($card->release_id), (int) $task->step_no);
        app(StationAssignments::class)->at($unit, $card, $step, $actor, $station->id, critical: true);

        return $task;
    }

    public function packaging(ExecutionRequest $request)
    {
        $station = $this->station($request);
        $unit = $this->packTarget($request, $station);

        return ExecutionJson::success([
            'unit' => OrderTravelerController::unitData($unit), 'package' => $this->goods->packageStatus($unit),
            'putaway' => OrderTravelerController::putawayState($unit, Execution::card($unit)),
            'cartons' => UnitCarton::where('tenant_id', $unit->tenant_id)->where('work_order_id', $unit->work_order_id)
                ->where('active_workstation_id', $station->id)->where('status', UnitCarton::STATUS_OPEN)->orderBy('id')->limit(100)->get(),
            'pallets' => Pallet::where('tenant_id', $unit->tenant_id)->where('work_order_id', $unit->work_order_id)
                ->where('active_workstation_id', $station->id)->where('batch_id', $unit->batch_id)
                ->where('status', PalletStatus::Open)->orderBy('id')->limit(100)->get(),
            'print_jobs' => $this->printQueue($request)->whereJsonContains('result->order_id', $unit->work_order_id)
                ->latest('created_at')->orderBy('operation_id')->limit(100)->pluck('result')
                ->map(fn (string $result) => json_decode($result, true, flags: JSON_THROW_ON_ERROR)),
        ]);
    }

    public function pack(ExecutionRequest $request, ?int $container = null)
    {
        $station = $this->station($request);
        $actor = $request->user();
        $data = $request->validated();
        $unit = $this->packTarget($request, $station, lock: true);
        $command = $request->command();
        if (! in_array($command, ['put-away', 'unpack', 'carton-discard'], true)) {
            $this->goods->assertPackable($unit);
        }
        [$carton, $pallet] = $this->packingContainers($request, $unit, $station, $container);
        if (in_array($command, ['carton-pallet', 'carton-close', 'pallet-close'], true)) {
            $this->assertContainerReady($unit, $carton, $pallet);
        }
        if ($command === 'carton-discard') {
            $this->packing->discardEmptyCarton($carton, $actor);

            return ExecutionJson::success(['discarded_carton_id' => $carton->id, 'print_jobs' => []]);
        }
        $result = match ($command) {
            'cartons' => $this->openCarton($request, $unit, $pallet, $station),
            'pallets' => $this->openPallet($unit, $station, $request, $data['code'] ?? null),
            'scan-unit' => $this->scanUnit($unit, $data['serial'], $carton, $pallet, $station, $request),
            'unpack' => $this->packing->unpackUnit($unit, $actor, $data['reason'], $station->id),
            'carton-pallet' => $this->packing->assignCartonToPallet($carton, $pallet, $actor, $station->id),
            'carton-close' => $this->packing->closeCarton($carton, $actor),
            'pallet-close' => $this->closePallet($pallet),
            'put-away' => $this->putAway($unit, $data, $station, $request),
        };

        $body = match (true) {
            $result instanceof UnitCarton, $result instanceof Pallet => ['container' => $this->container($result)],
            $result instanceof SerialUnit => ['unit' => OrderTravelerController::unitData($result), 'package' => $this->goods->packageStatus($result)],
            default => ['stock_document' => $result],
        };

        $closed = match ($command) {
            'carton-close', 'pallet-close' => [$result],
            'scan-unit' => [$result->carton?->fresh(), $result->pallet?->fresh()],
            'carton-pallet' => [$result, $result->pallet?->fresh()],
            default => [],
        };
        $jobs = collect($closed)->filter(fn ($row) => $row && $this->container($row)['status'] === 'closed')
            ->map(fn ($row) => $this->queueLabel($request, $unit, $row))->values();

        return ExecutionJson::success([...$body, 'print_jobs' => $jobs], in_array($command, ['cartons', 'pallets'], true) ? 201 : 200);
    }

    private function packingContainers(ExecutionRequest $request, SerialUnit $unit, Workstation $station, ?int $target, bool $replay = false): array
    {
        $data = $request->validated();
        $command = $request->command();
        $cartonId = match ($command) {
            'carton-pallet', 'carton-close', 'carton-discard' => $target,
            'unpack' => $unit->carton_id,
            'put-away', 'scan-unit' => $data['carton_id'] ?? $unit->carton_id,
            default => null,
        };
        $carton = $cartonId ? UnitCarton::where('tenant_id', $unit->tenant_id)->where('work_order_id', $unit->work_order_id)
            ->lockForUpdate()->findOrFail($cartonId) : null;
        if ($carton) {
            $this->assertPackingBench($request, $unit, $station, $carton);
            abort_if(in_array($command, ['carton-pallet', 'carton-close', 'put-away'], true) && (int) $unit->carton_id !== $carton->id,
                409, 'The carton does not contain the focused unit.');
        }
        $palletId = match ($command) {
            'pallet-close' => $target,
            'unpack' => $unit->pallet_id ?? $carton?->pallet_id,
            'put-away', 'scan-unit' => $data['pallet_id'] ?? $carton?->pallet_id ?? $unit->pallet_id,
            default => $data['pallet_id'] ?? null,
        };
        $pallets = Pallet::where('tenant_id', $unit->tenant_id)->where('work_order_id', $unit->work_order_id)
            ->where('batch_id', $unit->batch_id);
        $closing = $command === 'pallet-close' && ! $replay;
        $pallet = $palletId ? (clone $pallets)->when(! $closing, fn ($q) => $q->lockForUpdate())->findOrFail($palletId) : null;
        if ($pallet) {
            if ($closing) {
                $pallet = $this->packing->lockPalletForClose($pallet);
            }
            $this->assertPackingBench($request, $unit, $station, $pallet);
            abort_if(in_array($command, ['pallet-close', 'put-away'], true)
                && (int) ($unit->pallet_id ?? $carton?->pallet_id ?? $unit->carton?->pallet_id) !== $pallet->id, 409, '当前设备不在所选托盘内。');
        }
        if ($carton?->pallet_id && $carton->pallet_id !== $pallet?->id) {
            $parent = (clone $pallets)->lockForUpdate()->findOrFail($carton->pallet_id);
            $this->assertPackingBench($request, $unit, $station, $parent);
        }
        if ($command === 'scan-unit' && ! $carton && ! $pallet) {
            $pallet = $pallets->where('status', PalletStatus::Open)->where('active_workstation_id', $station->id)
                ->where('active_by_id', $request->user()->id)->latest('id')->lockForUpdate()->first();
        }

        return [$carton, $pallet];
    }

    private function assertPackingBench(ExecutionRequest $request, SerialUnit $unit, Workstation $station, UnitCarton|Pallet $container): void
    {
        if ($container->active_workstation_id !== null) {
            abort_unless((int) $container->active_workstation_id === $station->id, 404);

            return;
        }
        $pallet = $container instanceof Pallet;
        $type = $pallet ? 'pallet' : 'carton';
        $code = $pallet ? $container->pallet_no : $container->carton_no;
        $handledHere = $this->printQueue($request)->where('operation_id', $this->printJobId($type, $container->id))->exists()
            || $unit->history()->where('workstation_id', $station->id)->where('parameters->'.$type.'_no', $code)
                ->whereIn('parameters->event', ['packed', 'palletised'])->exists();
        abort_unless($handledHere, 404);
    }

    public function authorizeReplay(ExecutionRequest $request, array $saved): void
    {
        $station = $this->station($request);
        $command = $request->command();
        $data = $request->validated();
        if (in_array($command, ['record', 'evidence-upload', 'evidence-delete', 'mobile-token', 'ng-hold', 'sign', 'sign-prepare'], true)) {
            [$unit] = $this->inspectionFocus($request, $request->route('evidence'));
            if (($data['role'] ?? null) === 'mutual') {
                app(ProcessInspectionService::class)->authorizeTerminalMutualReplay($unit, (int) $data['step'], $data['action_id'],
                    $request->attributes->get('stationTerminal'), $request->user(), $data);
            }

            return;
        }
        if (in_array($command, ['inline-manual', 'inline-upload', 'inline-interrupt'], true)) {
            $this->testContext($request, $station);

            return;
        }
        if ($command === 'print-result') {
            $this->printContext($request, $station, $request->route('type'), (int) $request->route('container'));

            return;
        }
        if (in_array($command, ['jit-register', 'generate-label'], true)) {
            app(StationSnEscapeController::class)->authorizeReplay($request, $saved);

            return;
        }
        if (in_array($command, ['shortage-request', 'shortage-authorize', 'shortage-resolve', 'shortage-cancel'], true)) {
            app(UnitShortageController::class)->authorizeReplay($request, $saved);

            return;
        }
        if (in_array($command, ['rework-claim', 'rework-handover', 'rework-repair'], true)) {
            app(StationReworkController::class)->authorizeReplay($request, $saved);

            return;
        }
        if ($command === 'bad-part-evidence-upload') {
            app(BadPartEvidenceController::class)->authorizeReplay($request, $saved);

            return;
        }
        if ($command === 'label-reprint') {
            app(StationTerminalWorkController::class)->authorizeReprintReplay($request, $saved);

            return;
        }
        if ($command === 'bad-part-inline') {
            Execution::authorize($request->user(), Execution::OPERATE);
            abort_if(isset($data['station_id']) && (int) $data['station_id'] !== $station->id, 403);
            if (! isset($data['unit_id'])) {
                $order = Execution::order((int) $data['work_order_id'], $request->user(), lock: false, shiftSupport: true);
                abort_unless((int) $order->line_id === (int) $station->line_id, 404);

                return;
            }
            $unit = OrderTravelerController::unit($request->user(), (int) $data['unit_id'], shiftSupport: true);
            $card = Execution::card($unit);
            $step = Execution::unitStep(Execution::plan($card->release_id), (int) $data['step']);
            app(StationAssignments::class)->at($unit, $card, $step, $request->user(), $station->id, shiftSupport: true);

            return;
        }
        if ($command === 'put-away') {
            // The receipt is scoped to the original session. A posted package has already released ownership.
            Execution::authorize($request->user(), Execution::OPERATE);
            $unit = OrderTravelerController::unit($request->user(), $data['unit_id'], lock: true, shiftSupport: true);
            $this->qualifyPacking($unit, $station, $request);
            $card = Execution::card($unit);
            OrderTravelerController::checkFocus($card, $data);
            abort_unless(DB::table('execution_stock_units')->where('card_id', $card->id)
                ->where('stock_document_id', $saved['stock_document']['id'] ?? null)->exists(), 409);
        } else {
            $unit = $this->packTarget($request, $station, lock: true);
        }
        if ($command === 'carton-discard') {
            // The original session's receipt identifies the carton after its bench was cleared.
            abort_unless((int) $request->route('carton') === ($saved['discarded_carton_id'] ?? null), 409);
            UnitCarton::where('tenant_id', $unit->tenant_id)->where('work_order_id', $unit->work_order_id)
                ->where('status', UnitCarton::STATUS_CANCELLED)->findOrFail($saved['discarded_carton_id']);

            return;
        }
        $this->packingContainers($request, $unit, $station, $request->route('carton') ?? $request->route('pallet'), replay: true);
        if (in_array($command, ['cartons', 'pallets'], true)) {
            $model = $command === 'cartons' ? UnitCarton::class : Pallet::class;
            $container = $model::where('tenant_id', $unit->tenant_id)->where('work_order_id', $unit->work_order_id)
                ->lockForUpdate()->findOrFail($saved['container']['id']);
            $this->assertPackingBench($request, $unit, $station, $container);
        }
    }

    private function openCarton(ExecutionRequest $request, SerialUnit $unit, ?Pallet $pallet, Workstation $station): UnitCarton
    {
        $carton = $this->packing->openCarton($request->user(), $unit->workOrder, $pallet, $station->id);
        if ($code = $request->validated('code')) {
            abort_if(UnitCarton::where('tenant_id', $unit->tenant_id)->where('carton_no', $code)->whereKeyNot($carton->id)->exists(),
                409, '该箱号已被占用，请更换箱号或扫描已有纸箱。');
            $carton->update(['carton_no' => $code]);
        }

        return $carton;
    }

    private function packTarget(ExecutionRequest $request, Workstation $station, bool $lock = false): SerialUnit
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::OPERATE);
        $putAway = $request->command() === 'put-away';
        $unpack = $request->command() === 'unpack';
        $unit = OrderTravelerController::unit($actor, $request->validated('unit_id'), $lock && ! $putAway && ! $unpack, shiftSupport: true);
        if ($lock && $unpack) {
            Execution::order($unit->work_order_id, $actor, lock: true, shiftSupport: true);
            [$unit] = $this->packing->lockForRecovery($unit);
        }
        if ($lock && $putAway) {
            $unit = $this->goods->lockPackage($unit, $actor)->find($unit->id);
            abort_unless($unit, 404);
        }
        abort_unless((int) $unit->workOrder->line_id === (int) $station->line_id, 404);
        $card = Execution::card($unit);
        $data = $request->validated();
        OrderTravelerController::checkFocus($card, $data);
        $pack = RouteRequirements::packStep(Execution::plan($card->release_id));
        abort_unless($pack && (! isset($data['step']) || (int) $data['step'] === $pack['number']), 409);
        app(StationAssignments::class)->at($unit, $card, $pack, $actor, $station->id, shiftSupport: true);
        $requiresOwner = ! StationTerminalWork::usesLaborClock($pack);
        if ($requiresOwner || $putAway) {
            $session = hash('sha256', $request->header('X-Station-Session'));
            $state = StationTerminalWork::stepState($station, $card, $pack)
                ->when($lock, fn ($query) => $query->lockForUpdate())->first();
            if ($requiresOwner) {
                $unclaimedPreview = ! $lock && $request->isMethodSafe() && $state?->owner_session === null;
                abort_unless($unclaimedPreview || ($state?->owner_session === $session && (int) $state->owner_user_id === $actor->id),
                    403, '请由本台设备的在岗包装操作人办理。');
            }
            if ($putAway) {
                Execution::require($state?->finish_session === $session && (int) $state->finish_requested_by === $actor->id,
                    '请先回扫本台实物 SN 确认包装完工。');
            }
        }

        return $unit;
    }

    private function scanUnit(SerialUnit $unit, string $serial, ?UnitCarton $carton, ?Pallet $pallet, Workstation $station, Request $request): SerialUnit
    {
        abort_unless($unit->serial_no !== null && app(UnitSerialisation::class)->normalize($serial) === $unit->serial_no, 409);
        if (! $carton && ! $pallet) {
            $pallet = $this->openPallet($unit, $station, $request);
        }

        return $this->packing->packUnit($unit, $request->user(), $carton, $pallet, $station->id);
    }

    private function openPallet(SerialUnit $unit, Workstation $station, Request $request, ?string $code = null): Pallet
    {
        try {
            // Roll back the insert savepoint before rendering a duplicate-code error on PostgreSQL.
            return DB::transaction(fn () => Pallet::create(['tenant_id' => $unit->tenant_id, 'work_order_id' => $unit->work_order_id, 'batch_id' => $unit->batch_id,
                'pallet_no' => $code, 'qty' => 0, 'status' => PalletStatus::Open, 'active_by_id' => $request->user()->id,
                'active_workstation_id' => $station->id, 'activated_at' => now()]));
        } catch (UniqueConstraintViolationException) {
            abort(409, '托盘码已被占用，请更换后重试。');
        }
    }

    private function assertContainerReady(SerialUnit $unit, ?UnitCarton $carton, ?Pallet $pallet): void
    {
        $palletId = $pallet?->id ?? $carton?->pallet_id;
        $members = Execution::lockForNoKeyUpdate(SerialUnit::where('tenant_id', $unit->tenant_id)
            ->where(function ($query) use ($carton, $palletId) {
                if ($carton) {
                    $query->where('carton_id', $carton->id);
                }
                if ($palletId) {
                    $query->orWhere('pallet_id', $palletId)->orWhereHas('carton', fn ($q) => $q->where('pallet_id', $palletId));
                }
            })->orderBy('id'))->get();
        $ids = $members->modelKeys();
        $shortages = app(UnitShortageService::class);
        if ($blocked = $shortages->openCountsForUnits($ids)) {
            $shortages->assertNoOpenShortages($members->findOrFail(array_key_first($blocked)));
        }
        $cards = DB::table('execution_cards')->where('work_order_id', $unit->work_order_id)
            ->whereIn('serial_unit_id', $ids)->whereNotNull('fqc_at')->pluck('id');
        Execution::require($cards->count() === count($ids)
            && $members->every(fn ($member) => $member->work_order_id === $unit->work_order_id && empty($member->extra_data['hold'])
                && ! in_array($member->status, [SerialUnit::STATUS_BLOCKED, ...SerialUnit::TERMINAL_STATUSES], true))
            && ! MaterialLotStopService::heldUnits()->whereIn('u.serial_unit_id', $ids)->exists()
            && ! DB::table('execution_holds')->whereNull('cleared_at')->whereIn('batch_id', $members->pluck('batch_id')->filter()->unique()->all())
                ->where(fn ($q) => $q->whereNull('card_id')->orWhereIn('card_id', $cards))->exists()
            && ! DB::table('execution_reworks')->whereNull('closed_at')->whereIn('card_id', $cards)->exists()
            && ! ExecutionBadPartCase::whereIn('serial_unit_id', $ids)->whereNotIn('status', [ExecutionBadPartCase::CLOSED, ExecutionBadPartCase::CANCELLED])->exists(),
            '同箱或同托整机尚未全部放行，请先处理质量冻结、返工或坏件单。');
    }

    private function closePallet(Pallet $pallet): Pallet
    {
        if ($pallet->status !== PalletStatus::Closed) {
            abort_unless($pallet->isOpen() && ($pallet->units()->exists() || $pallet->cartons()->where('qty', '>', 0)->exists())
                && ! $pallet->cartons()->where('status', UnitCarton::STATUS_OPEN)->exists(), 409, '请先装入整机并关闭所有包装箱后再封托。');
            Pallet::whereKey($pallet->id)->update(['status' => PalletStatus::Closed, 'active_by_id' => null, 'active_workstation_id' => null, 'activated_at' => null]);
            $pallet->refresh();
            $this->packing->palletClosed($pallet);
        }

        return $pallet;
    }

    private function putAway(SerialUnit $unit, array $data, Workstation $station, Request $request)
    {
        OrderTravelerController::finishedBin($request->user(), $data['bin']);
        $package = $this->goods->requireSealedPackage($unit);
        foreach (['carton_id', 'pallet_id'] as $key) {
            abort_if(isset($data[$key]) && (int) $data[$key] !== (int) $package[$key], 409, 'The selected container does not match the unit.');
        }

        return $this->goods->storePackage($unit, $data['bin'], $request->user(), $data['checks'] ?? [], $data['records'] ?? [], $data['feeders'] ?? [], $station->id)->fresh();
    }

    private function container(UnitCarton|Pallet $row): array
    {
        $type = $row instanceof Pallet ? 'pallet' : 'carton';
        $status = $row->status instanceof PalletStatus ? $row->status->value : $row->status;
        $params = ['type' => $type, 'container' => $row->id];
        $pdf = $status === 'closed' ? route('mes-inline.packing-label-pdf', $params, false) : null;
        $zpl = $status === 'closed' ? route('mes-inline.packing-label', [...$params, 'format' => 'zpl'], false) : null;

        return ['id' => $row->id, 'type' => $type, 'code' => $row->pallet_no ?? $row->carton_no, 'status' => $status,
            'qty' => $row->qty, 'label_url' => $pdf, 'label_zpl_url' => $zpl];
    }

    private function printQueue(Request $request)
    {
        // Queued labels survive badge changes at the same terminal. The
        // namespace keeps these rows separate from worker operation receipts.
        $terminal = $request->attributes->get('stationTerminal');

        return DB::table('station_terminal_work_receipts')->where('worker_session', 'inline-print:'.$terminal->id);
    }

    private function queueLabel(Request $request, SerialUnit $unit, UnitCarton|Pallet $row): array
    {
        $container = $this->container($row);
        $digest = hash('sha256', 'inline-print:'.$container['type'].':'.$row->id);
        $id = $this->printJobId($container['type'], $row->id);
        $queue = $this->printQueue($request);
        $job = [
            'id' => $id, 'status' => 'queued', 'type' => $container['type'], 'subject_id' => $row->id,
            'order_id' => $unit->work_order_id, 'unit_id' => $unit->id, 'queued_at' => now()->toIso8601String(),
            'document_url' => $container['label_url'], 'zpl_url' => $container['label_zpl_url'],
        ];
        $queue->insertOrIgnore([
            'worker_session' => 'inline-print:'.$request->attributes->get('stationTerminal')->id,
            'operation_id' => $id, 'digest' => $digest, 'result' => Execution::json($job), 'created_at' => now(),
        ]);

        return json_decode($queue->where('operation_id', $id)->value('result'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function printJobId(string $type, int $container): string
    {
        $digest = hash('sha256', 'inline-print:'.$type.':'.$container);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(substr($digest, 0, 32), 4));
    }

    public function printResult(ExecutionRequest $request, string $type, int $container)
    {
        $station = $this->station($request);
        [$queue, $job] = $this->printContext($request, $station, $type, $container);
        abort_if($job['status'] === 'printed' && $request->validated('status') !== 'printed', 409);
        $job = [...$job, 'status' => $request->validated('status'), 'message' => $request->validated('message'),
            'reported_at' => now()->toIso8601String(), 'reported_by' => $request->user()->id];
        $queue->update(['result' => Execution::json($job)]);

        return ExecutionJson::success($job);
    }

    private function printContext(Request $request, Workstation $station, string $type, int $container): array
    {
        Execution::authorize($request->user(), Execution::OPERATE);
        $queue = $this->printQueue($request)->where('operation_id', $this->printJobId($type, $container));
        $row = (clone $queue)->lockForUpdate()->firstOrFail();
        $job = json_decode($row->result, true, flags: JSON_THROW_ON_ERROR);
        $unit = OrderTravelerController::unit($request->user(), $job['unit_id'], shiftSupport: true);
        $this->qualifyPacking($unit, $station, $request);

        return [$queue, $job];
    }

    private function qualifyPacking(SerialUnit $unit, Workstation $station, Request $request): void
    {
        abort_unless((int) $unit->workOrder->line_id === (int) $station->line_id, 404);
        $card = Execution::card($unit);
        $pack = RouteRequirements::packStep(Execution::plan($card->release_id));
        abort_unless($pack, 404);
        app(StationAssignments::class)->at($unit, $card, $pack, $request->user(), $station->id, shiftSupport: true);
    }

    public function printLabel(Request $request, string $type, int $container, string $format)
    {
        $station = $this->station($request);
        $actor = $request->user();
        Execution::authorize($actor, Execution::OPERATE);
        abort_unless(in_array($type, ['carton', 'pallet'], true) && in_array($format, ['pdf', 'zpl'], true), 404);
        $record = $this->printQueue($request)->where('operation_id', $this->printJobId($type, $container))->firstOrFail();
        $job = json_decode($record->result, true, flags: JSON_THROW_ON_ERROR);
        $this->qualifyPacking(OrderTravelerController::unit($actor, $job['unit_id'], shiftSupport: true), $station, $request);
        $model = $type === 'pallet' ? Pallet::class : UnitCarton::class;
        $row = $model::where('tenant_id', $actor->tenant_id)->findOrFail($container);
        $order = Execution::order($row->work_order_id, $actor, lock: false, shiftSupport: true);
        abort_unless((int) $order->line_id === (int) $station->line_id && $this->container($row)['status'] === 'closed', 404);
        $request->query->remove('template');
        $labels = app(LabelPrintController::class);
        if ($type === 'pallet') {
            return $format === 'pdf' ? $labels->palletPdf($request, $row) : $labels->palletZpl($request, $row);
        }
        if ($format === 'pdf') {
            return $labels->cartonPdf($request, $row);
        }

        $code = str_replace(['^', '~', "\r", "\n"], '', $row->carton_no);

        return response("^XA^FO30,30^BCN,90,Y,N,N^FD{$code}^FS^XZ", 200, ['Content-Type' => 'application/zpl']);
    }

    public function badPart(ExecutionRequest $request, BadPartController $cases)
    {
        $station = $this->station($request);

        return $cases->register($request, $station);
    }

    public function bins(Request $request)
    {
        $this->station($request);
        $actor = $request->user();
        Execution::authorize($actor, Execution::OPERATE);
        $rows = ReceivingLocation::where('tenant_id', $actor->tenant_id)->where('is_active', true)->with('warehouse')
            ->orderBy('code')->orderBy('id')->get()->filter(fn ($bin) => $bin->warehouse?->is_active && $bin->warehouse->tenant_id === $actor->tenant_id);

        return ExecutionJson::success([
            'finished_goods' => $rows->filter(fn ($bin) => ! $bin->is_quarantine && $bin->warehouse->acceptsProducts())->values()->map->only(['id', 'code', 'name']),
            'semi_finished' => $rows->filter(fn ($bin) => ! $bin->is_quarantine && $bin->warehouse->acceptsSemiFinished())->values()->map->only(['id', 'code', 'name']),
            'quarantine' => $rows->filter(fn ($bin) => $bin->is_quarantine && $bin->warehouse->acceptsMaterials())->values()->map->only(['id', 'code', 'name']),
        ]);
    }
}
