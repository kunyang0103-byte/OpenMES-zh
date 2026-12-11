<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Enums\PalletStatus;
use App\Http\Controllers\Web\Packaging\LabelPrintController;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionRequest;
use App\Models\Pallet;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\UnitCarton;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\FinishedGoodsService;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\RouteRequirements;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\StationTerminalExecution;
use App\Services\Execution\Testing\TestReportService;
use App\Services\Packaging\UnitPackingService;
use App\Support\UnitSerialisation;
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

    public function inspect(ExecutionRequest $request, ?int $evidence = null)
    {
        [$unit, $station] = $this->inspectionFocus($request, $evidence);

        return $this->orders->inspect($request, $unit->id, $evidence, $station->id);
    }

    public function inspectionFocus(ExecutionRequest $request, ?int $evidence): array
    {
        $station = $this->station($request);
        $data = $request->validated();
        abort_if(isset($data['station_id']) && (int) $data['station_id'] !== $station->id, 403);
        $id = $data['unit_id'] ?? null;
        if ($id === null && $evidence !== null) {
            $id = DB::table(ProcessInspectionService::EVIDENCE)->where('tenant_id', $request->user()->tenant_id)->where('id', $evidence)
                ->firstOrFail(['serial_unit_id'])->serial_unit_id;
        }
        abort_unless($id, 422, 'Select the unit at this station.');
        $unit = app(ProcessInspectionService::class)->lockUnit((int) $id, $request->user(), shiftSupport: true);
        $command = $request->command();
        app(StationTerminalExecution::class)->authorizeInspection($unit, $station, $request->user(), $data,
            hash('sha256', $request->attributes->get('stationTerminal')->session_id),
            (in_array($command, ['sign', 'sign-prepare'], true) && in_array($data['role'] ?? null, ['mutual', 'supervisor'], true))
                || ($command === 'record' && ($data['inspector_role'] ?? 'self') === 'ipqc'),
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
            || (int) $task->workstation_id !== $station->id, 409, 'The test task does not match the current station focus.');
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
        $this->goods->assertPackable($unit);
        $command = $request->command();
        [$carton, $pallet] = $this->packingContainers($request, $unit, $station, $container);
        $result = match ($command) {
            'cartons' => $this->openCarton($request, $unit, $pallet, $station),
            'pallets' => $this->openPallet($unit, $station, $request, $data['code'] ?? null),
            'scan-unit' => $this->scanUnit($unit, $data['serial'], $carton, $pallet, $station, $request),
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

    private function packingContainers(ExecutionRequest $request, SerialUnit $unit, Workstation $station, ?int $target): array
    {
        $data = $request->validated();
        $command = $request->command();
        $cartonId = match ($command) {
            'carton-pallet', 'carton-close' => $target,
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
            'put-away', 'scan-unit' => $data['pallet_id'] ?? $carton?->pallet_id ?? $unit->pallet_id,
            default => $data['pallet_id'] ?? null,
        };
        $pallets = Pallet::where('tenant_id', $unit->tenant_id)->where('work_order_id', $unit->work_order_id)
            ->where('batch_id', $unit->batch_id);
        $pallet = $palletId ? (clone $pallets)->lockForUpdate()->findOrFail($palletId) : null;
        if ($pallet) {
            $this->assertPackingBench($request, $unit, $station, $pallet);
            abort_if(in_array($command, ['pallet-close', 'put-away'], true)
                && (int) ($unit->pallet_id ?? $carton?->pallet_id) !== $pallet->id, 409, 'The pallet does not contain the focused unit.');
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
        if ($command === 'bad-part-inline') {
            $unit = OrderTravelerController::unit($request->user(), (int) $data['unit_id']);
            $card = Execution::card($unit);
            $step = Execution::unitStep(Execution::plan($card->release_id), (int) $data['step']);
            app(StationAssignments::class)->at($unit, $card, $step, $request->user(), $station->id);

            return;
        }
        $unit = $this->packTarget($request, $station, lock: true);
        $this->packingContainers($request, $unit, $station, $request->route('carton') ?? $request->route('pallet'));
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
                409, 'This carton code is already assigned.');
            $carton->update(['carton_no' => $code]);
        }

        return $carton;
    }

    private function packTarget(ExecutionRequest $request, Workstation $station, bool $lock = false): SerialUnit
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::OPERATE);
        $unit = OrderTravelerController::unit($actor, $request->validated('unit_id'), $lock);
        abort_unless((int) $unit->workOrder->line_id === (int) $station->line_id, 404);
        $card = Execution::card($unit);
        $data = $request->validated();
        OrderTravelerController::checkFocus($card, $data);
        $pack = RouteRequirements::packStep(Execution::plan($card->release_id));
        abort_unless($pack && (! isset($data['step']) || (int) $data['step'] === $pack['number']), 409);
        app(StationAssignments::class)->at($unit, $card, $pack, $actor, $station->id);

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
        return Pallet::create(['tenant_id' => $unit->tenant_id, 'work_order_id' => $unit->work_order_id, 'batch_id' => $unit->batch_id,
            'pallet_no' => $code, 'qty' => 0, 'status' => PalletStatus::Open, 'active_by_id' => $request->user()->id,
            'active_workstation_id' => $station->id, 'activated_at' => now()]);
    }

    private function closePallet(Pallet $pallet): Pallet
    {
        if ($pallet->status !== PalletStatus::Closed) {
            abort_unless($pallet->isOpen() && ($pallet->units()->exists() || $pallet->cartons()->where('qty', '>', 0)->exists())
                && ! $pallet->cartons()->where('status', UnitCarton::STATUS_OPEN)->exists(), 409, 'Pack units and close all cartons before closing the pallet.');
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
        $unit = OrderTravelerController::unit($request->user(), $job['unit_id']);
        $this->qualifyPacking($unit, $station, $request);

        return [$queue, $job];
    }

    private function qualifyPacking(SerialUnit $unit, Workstation $station, Request $request): void
    {
        abort_unless((int) $unit->workOrder->line_id === (int) $station->line_id, 404);
        $card = Execution::card($unit);
        $pack = RouteRequirements::packStep(Execution::plan($card->release_id));
        abort_unless($pack, 404);
        app(StationAssignments::class)->at($unit, $card, $pack, $request->user(), $station->id);
    }

    public function printLabel(Request $request, string $type, int $container, string $format)
    {
        $station = $this->station($request);
        $actor = $request->user();
        Execution::authorize($actor, Execution::OPERATE);
        abort_unless(in_array($type, ['carton', 'pallet'], true) && in_array($format, ['pdf', 'zpl'], true), 404);
        $record = $this->printQueue($request)->where('operation_id', $this->printJobId($type, $container))->firstOrFail();
        $job = json_decode($record->result, true, flags: JSON_THROW_ON_ERROR);
        $this->qualifyPacking(OrderTravelerController::unit($actor, $job['unit_id']), $station, $request);
        $model = $type === 'pallet' ? Pallet::class : UnitCarton::class;
        $row = $model::where('tenant_id', $actor->tenant_id)->findOrFail($container);
        $order = Execution::order($row->work_order_id, $actor, lock: false);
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
            'quarantine' => $rows->filter(fn ($bin) => $bin->is_quarantine && $bin->warehouse->acceptsMaterials())->values()->map->only(['id', 'code', 'name']),
        ]);
    }
}
