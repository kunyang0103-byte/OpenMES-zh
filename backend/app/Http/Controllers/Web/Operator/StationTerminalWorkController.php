<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Api\Mes\Execution\OrderTravelerController;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionReplayAuthorization;
use App\Http\Requests\Api\Mes\Execution\ExecutionRequest;
use App\Http\Requests\Execution\CrewCheckinRequest;
use App\Http\Requests\Execution\StationTerminalWorkRequest;
use App\Http\Requests\Web\Operator\StationWorkScanRequest;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\ProductionTimeService;
use App\Services\Execution\RouteSopMedia;
use App\Services\Execution\SemiFinishedStockService;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\StationExceptionService;
use App\Services\Execution\StationTerminalExecution;
use App\Services\Execution\StationTerminalWork;
use App\Services\Execution\StepCrew;
use App\Services\Execution\UnitLabelService;
use App\Services\Execution\UnitQualitySignature;
use App\Services\Packaging\LabelGenerator;
use App\Support\DownloadName;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class StationTerminalWorkController
{
    public function __construct(private StationTerminalWork $work, private StationTerminalExecution $execution) {}

    public function page(): Response
    {
        return Inertia::render('operator/StationTerminal');
    }

    public function work(StationTerminalWorkRequest $request): JsonResponse
    {
        if (! Execution::can($request->user(), Execution::OPERATE)) {
            return $this->json(['job' => null, 'waiting' => '当前工牌仅具产线物料签收权限，请在物料签收台操作。', 'queue' => [], 'station_exceptions' => []]);
        }
        $focus = $request->validated();

        return $this->json($this->work->desk(
            $this->station($request),
            $request->user(),
            $request->integer('unit') ?: null,
            $this->session($request),
            isset($focus['step']) ? $focus : null,
        ));
    }

    public function scan(StationWorkScanRequest $request): JsonResponse
    {
        Execution::authorize($request->user(), Execution::OPERATE);
        $data = $request->validated();

        return $this->mutate($request, $data, fn () => $this->execution->scan(
            $this->station($request), $request->user(), $data, $this->session($request), $request->attributes->get('stationTerminal')));
    }

    public function openException(StationTerminalWorkRequest $request, StationExceptionService $exceptions): JsonResponse
    {
        Execution::authorize($request->user(), Execution::OPERATE);
        $data = $request->validated();

        return $this->mutate($request, $data, fn () => $exceptions->open($this->station($request), $request->user(), $data));
    }

    public function resolveException(StationTerminalWorkRequest $request, int $exception, StationExceptionService $exceptions): JsonResponse
    {
        Execution::authorize($request->user(), Execution::OPERATE);
        $data = $request->validated();

        return $this->mutate($request, $data, fn () => $exceptions->resolve(
            $this->station($request), $exception, $request->user(), $data, $this->session($request)));
    }

    public function action(StationTerminalWorkRequest $request): JsonResponse
    {
        Execution::authorize($request->user(), Execution::OPERATE);
        $data = $request->validated();
        $perform = fn () => $this->execution->action($this->station($request), $request->user(), $request, $data, $this->session($request));

        if ($data['kind'] === 'inspection_issue_token') {
            return $this->deskResult($request, $perform());
        }

        return $data['kind'] === 'fqc_prepare' ? $this->json($perform()) : $this->mutate($request, $data, $perform);
    }

    public function inspectionPhoto(Request $request, int $evidence, ProcessInspectionService $inspection)
    {
        return $inspection->streamEvidence($evidence, $request->user(), $this->station($request));
    }

    public function crew(CrewCheckinRequest $request, StepCrew $crew): JsonResponse
    {
        Execution::authorize($request->user(), Execution::OPERATE);
        $station = $this->station($request);
        $actor = $request->user();
        $data = $request->validated();
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)
            ->whereIn('work_order_id', $this->work->orders($station, $actor)->select('id'))->findOrFail($data['unit']);
        $members = $crew->change($unit, $data, $station->id, $actor, $request->routeIs('station-terminal.crew-checkin'), shiftSupport: true);

        $focus = isset($data['cycle'], $data['release']) ? $data : null;

        return $this->json(['crew_checkins' => $members, ...$this->work->desk($station, $actor, $unit->id, $this->session($request), $focus)]);
    }

    public function sopMedia(StationTerminalWorkRequest $request, int $media)
    {
        $data = $request->validated();
        $station = $this->station($request);
        $actor = $request->user();
        $order = $this->work->orders($station, $actor)->findOrFail($data['order']);
        $stepNumber = (int) $data['step'];
        if (isset($data['unit'])) {
            $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)->findOrFail($data['unit']);
            $job = $this->work->forUnit($unit, $station, $actor, $stepNumber, $this->session($request));
        } else {
            $job = $this->work->orderJob($order, $station, $actor);
        }
        abort_unless($job && (int) $job['step'] === $stepNumber, 404);
        $row = $this->work->sopMedia($job, $station, $actor)->get($media);
        abort_unless($row, 404);

        return RouteSopMedia::stream($row, $request->boolean('thumb'));
    }

    public function referencePhoto(Request $request, int $order, int $step, int $photo)
    {
        $station = $this->station($request);
        $actor = $request->user();
        $order = $this->work->orders($station, $actor)->findOrFail($order);
        if ($unitId = $request->integer('unit')) {
            $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)->findOrFail($unitId);
            $job = $this->work->forUnit($unit, $station, $actor, $step, $this->session($request));
        } else {
            $job = $this->work->orderJob($order, $station, $actor);
        }
        abort_unless($job && (int) $job['step'] === $step, 404);
        $reference = $this->work->referencePhotos($job, $station, $actor)->firstWhere('id', $photo);
        abort_unless($reference && Storage::exists($reference->storage_path), 404);

        return Storage::response($reference->storage_path, null, [
            'Content-Type' => $reference->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function reprintLabel(StationTerminalWorkRequest $request, UnitLabelService $labels, StationBadgeAccess $badges, UnitQualitySignature $signatures): JsonResponse
    {
        $operator = $request->user();
        Execution::authorize($operator, Execution::OPERATE);
        abort_if($operator->force_password_change, 403);
        $terminal = $request->attributes->get('stationTerminal');
        $station = $this->station($request);
        $data = $request->validated();
        abort_if(isset($data['station_id']) && (int) $data['station_id'] !== $station->id, 403);

        $authorizer = $operator;
        $stamp = [];
        if ($data['mode'] === 'unreadable') {
            $signer = $badges->secondarySigner($terminal, [
                'kind' => 'label_reprint', 'method' => 'badge', 'badge_code' => $data['badge_code'],
            ]);
            $authorizer = $signatures->verifyInspectionCredential($operator, $signer->id, $data['quality_method'], $data['quality_credential']);
            $stamp = UnitQualitySignature::badgeStamp($signer, lookup: false);
        }

        $unit = OrderTravelerController::unit($operator, $data['unit_id'], lock: true, shiftSupport: true);
        abort_unless((int) $unit->workOrder->line_id === (int) $station->line_id, 404);
        if ($authorizer->id !== $operator->id) {
            Execution::order($unit->work_order_id, $authorizer, lock: false, shiftSupport: true);
        }
        $receipt = $labels->authorizeReprint($unit, $station->id, $data['mode'], $data['scan'] ?? null,
            $data['reason'], $data['evidence'] ?? null, $data['request_key'], $authorizer, shiftSupport: true);
        // The label service owns the receipt under the authorizer. Bind its use to this operator and badge session.
        Execution::event($unit, $operator, 'terminal_label_reprint', [
            'receipt_id' => $receipt, 'terminal_id' => $terminal->id, 'terminal_revision' => $terminal->revision,
            'signer_id' => $authorizer->id, 'method' => $data['quality_method'] ?? 'session', ...$stamp,
        ], $station->id);
        $pdf = route('station-terminal.label', ['unit' => $unit->id, 'receipt' => $receipt], false);

        return ExecutionJson::success(['receipt_id' => $receipt, 'unit_id' => $unit->id, 'pdf' => $pdf, 'document_url' => $pdf]);
    }

    public function authorizeReprintReplay(ExecutionRequest $request, array $saved): void
    {
        abort_unless($request->attributes->has('stationTerminal') && isset($saved['unit_id'], $saved['receipt_id']), 403);
        $station = $this->station($request);
        $unit = OrderTravelerController::unit($request->user(), $saved['unit_id'], lock: true, shiftSupport: true);
        abort_unless((int) $unit->workOrder->line_id === (int) $station->line_id, 404);
        $authorizer = $this->reprintAuthorizer($request, $unit, $saved['receipt_id']);
        abort_unless(app(UnitLabelService::class)->authorizePrint($unit, $authorizer, $saved['receipt_id'], $station->id, shiftSupport: true), 403);
    }

    private function reprintAuthorizer(Request $request, SerialUnit $unit, int $receipt): User
    {
        $operator = $request->user();
        Execution::authorize($operator, Execution::OPERATE);
        $terminal = $request->attributes->get('stationTerminal');
        abort_unless(! $operator->force_password_change && $terminal->active_user_id === $operator->id
            && filled($terminal->session_id) && $request->header('X-Station-Session') === $terminal->session_id, 403);
        $approval = $unit->history()->where('workstation_id', $terminal->workstation_id)->where('operator_id', $operator->id)
            ->where('parameters->event', 'terminal_label_reprint')->where('parameters->receipt_id', $receipt)
            ->latest('id')->firstOrFail()->parameters;
        abort_unless($approval['terminal_id'] === $terminal->id && $approval['terminal_revision'] === $terminal->revision, 403);

        return $approval['signer_id'] === $operator->id
            ? $operator
            : app(StationBadgeAccess::class)->secondarySigner($terminal, ['kind' => 'label_reprint', ...$approval]);
    }

    public function label(Request $request, int $unit, UnitLabelService $labels, LabelGenerator $generator)
    {
        $station = $this->station($request);
        $actor = $request->user();
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->whereIn('work_order_id', $this->work->orders($station, $actor)->select('id'))
            ->findOrFail($unit);
        $receipt = $request->has('receipt') ? $request->integer('receipt') : null;
        $authorizer = $receipt === null ? $actor : $this->reprintAuthorizer($request, $unit, $receipt);
        abort_unless($labels->authorizePrint($unit, $authorizer, $receipt, $station->id, shiftSupport: true), 403);
        $template = $labels->printTemplate($actor->tenant_id);
        abort_unless($template, 422, '请配置包含条码或二维码的整机标签模板。');

        $response = $generator->pdfForSerialUnits(collect([$unit]), $template)
            ->stream('label-unit-'.DownloadName::safe($unit->display_id, 'unit').'.pdf');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function station(Request $request): Workstation
    {
        $station = $request->attributes->get('stationTerminal')->workstation;
        app(ShiftSupport::class)->guardStation($request->user(), (int) $station->line_id, $station->id);

        return $station;
    }

    private function mutate(Request $request, array $data, Closure $perform): JsonResponse
    {
        $identity = ['worker_session' => $this->session($request), 'operation_id' => strtolower($data['operation'])];
        if (isset($data['photo'])) {
            $photo = $data['photo'];
            $data['photo'] = [
                'name' => $photo->getClientOriginalName(), 'sha256' => hash_file('sha256', $photo->getRealPath()),
            ];
        }
        $digest = hash_hmac('sha256', Execution::json([
            'path' => $request->path(), 'body' => $data,
        ]), (string) config('app.key'));
        [$result, $replayed] = DB::transaction(function () use ($request, $data, $identity, $digest, $perform) {
            $receipt = DB::table('station_terminal_work_receipts')->where($identity)->first();
            if ($receipt) {
                abort_unless(hash_equals($receipt->digest, $digest), 409, '此请求编号已用于其他扫码或作业。');
                $result = json_decode($receipt->result, true, 512, JSON_THROW_ON_ERROR);
                $this->authorizeReplay($request, $data, $result, $receipt->created_at);
                unset($result['access'], $result['station_claim']);

                return [$result, true];
            }
            $access = app(ExecutionReplayAuthorization::class)->accessStamp($request->user());
            $result = $perform();
            $claim = $this->receiptClaim($request, $result);
            DB::table('station_terminal_work_receipts')->insert([...$identity, 'digest' => $digest,
                'result' => Execution::json($result + ['access' => $access, 'station_claim' => $claim]), 'created_at' => now()]);

            return [$result, false];
        });

        return $this->deskResult($request, $result + ['replayed' => $replayed]);
    }

    private function authorizeReplay(Request $request, array $data, array $result, string $recordedAt): void
    {
        $station = $this->station($request);
        $actor = $request->user();
        $orders = $this->work->orders($station, $actor);
        $unit = null;
        if ($unitId = $result['unit'] ?? $data['unit'] ?? null) {
            $unit = SerialUnit::where('tenant_id', $actor->tenant_id)
                ->whereIn('work_order_id', (clone $orders)->select('id'))->lockForUpdate()->findOrFail($unitId);
        }
        if (isset($data['order_id'])) {
            $orders->findOrFail($data['order_id']);
        }
        $status = $result['status'] ?? null;
        $hasAccessStamp = isset($result['access']);
        if ($hasAccessStamp) {
            abort_unless(hash_equals($result['access'], app(ExecutionReplayAuthorization::class)->accessStamp($actor)), 403);
        } elseif ($status !== 'duplicate' || ! $unit) {
            Execution::qualify($actor, $station->id, critical: false, shiftSupport: true);
        }
        $focus = $result['focus'] ?? null;
        // Choosing an operation or issuing a label does not claim a step.
        if (! $unit || in_array($status, ['choose', 'issued', 'exception_opened', 'exception_resolved'], true)) {
            return;
        }
        $card = Execution::card($unit);
        if (isset($result['semi_finished_stock'])) {
            SemiFinishedStockService::assertCurrentReceipt($actor, $unit->id, $result['semi_finished_stock']);
        }
        $legacyFocus = ! isset($focus['step']);
        if ($legacyFocus) {
            $focus = $this->legacyReplayFocus($request, $data, $unit, $card, $status, $recordedAt);
        }
        $release = $focus['release'] ?? null;
        abort_if($release !== null && (int) $release !== (int) $card->release_id, 403);
        $step = Execution::unitStep(Execution::plan($card->release_id), (int) $focus['step']);
        $cycle = isset($focus['cycle']) ? (int) $focus['cycle'] : null;
        $assignments = app(StationAssignments::class);
        $operation = ['card_id' => $card->id, 'step_no' => $step['number'], 'cycle' => $cycle ?? Execution::stepCycle($card, $step['number'])];
        abort_if(DB::table('execution_passes')->where($operation)->whereNotNull('invalidated_at')->exists(), 403);

        $remoteDuplicate = false;
        if (isset($step['stations'])) {
            $claim = $assignments->record($card, $step, $cycle);
            $mustHaveClaim = $legacyFocus || ! array_key_exists('station_claim', $result) || $result['station_claim'] !== null;
            if ($mustHaveClaim) {
                abort_unless($claim, 403);
                abort_if((int) $claim->cycle !== Execution::stepCycle($card, $step['number'])
                    && $assignments->record($card, $step)?->id !== $claim->id, 403);

                $remoteDuplicate = $status === 'duplicate' && (int) $claim->workstation_id !== $station->id;
                if (isset($result['station_claim'])) {
                    abort_unless($result['station_claim'] === $this->claimIdentity($claim), 403);
                } else {
                    $remoteSigner = $remoteDuplicate || $status === 'signer' || ($data['kind'] ?? null) === 'sign';
                    $claimedAt = Carbon::parse($claim->claimed_at);
                    abort_if($claimedAt->copy()->startOfSecond()->gt($recordedAt)
                        || (! $remoteSigner && (int) $claim->workstation_id !== $station->id), 403);
                    if ($remoteDuplicate) {
                        // Use the original presentation, if still available, to order events within the receipt's second.
                        if ($claimedAt->gt($recordedAt)) {
                            $presentedAt = DB::table('station_terminal_presentations')->where($operation)
                                ->where('workstation_id', $station->id)->where('session_hash', $this->session($request))
                                ->where('scanned_at', '<', Carbon::parse($recordedAt)->addSecond())->value('scanned_at')
                                ?? DB::table('station_terminal_step_state')->where($operation)
                                    ->where('workstation_id', $station->id)->where('presented_session', $this->session($request))
                                    ->where('scanned_at', '<', Carbon::parse($recordedAt)->addSecond())->value('scanned_at');
                            abort_if($presentedAt && $claimedAt->gt($presentedAt), 403);
                        }
                        // The active production run still has to belong to the claimed station.
                        if (StationTerminalWork::usesLaborClock($step)) {
                            $run = app(ProductionTimeService::class)->status($card, $step['number'], $actor);
                            abort_unless((int) ($run['station_id'] ?? 0) === (int) $claim->workstation_id, 403);
                        } else {
                            abort_unless(DB::table('station_terminal_step_state')->where($operation)
                                ->where('workstation_id', $claim->workstation_id)->whereNotNull('owner_session')->exists(), 403);
                        }
                    }
                }
                if ($remoteDuplicate) {
                    $job = $this->work->forUnit($unit, $station, $actor, $step['number'], $this->session($request));
                    abort_unless($claim->released_at === null && ($job['next']['kind'] ?? null) === 'sign'
                        && $job['step'] === $step['number'] && $job['cycle'] === $operation['cycle'], 403);
                    try {
                        Execution::qualify($actor, $station->id, critical: false, shiftSupport: true);
                    } catch (ValidationException) {
                        abort(403);
                    }
                }
            } elseif ($status === 'duplicate') {
                abort_if($operation['cycle'] !== Execution::stepCycle($card, $step['number'])
                    || DB::table('execution_station_claims')->where($operation)->exists(), 403);
            }
        }
        if (! $hasAccessStamp && ! $remoteDuplicate) {
            $assignments->qualify($unit->workOrder, $step, $station->id, $actor, shiftSupport: true);
        }
        if (($data['kind'] ?? null) === 'inspection_sign' && ($data['role'] ?? null) === 'mutual') {
            app(ProcessInspectionService::class)->authorizeTerminalMutualReplay($unit, $data['step'], $data['action_id'],
                $request->attributes->get('stationTerminal'), $actor, $data);
        }
    }

    private function legacyReplayFocus(Request $request, array $data, SerialUnit $unit, object $card, ?string $status, string $recordedAt): array
    {
        if (isset($data['selected_step'])) {
            return ['step' => $data['selected_step'], 'cycle' => $data['selected_cycle'], 'release' => $data['selected_release']];
        }
        if (isset($data['step']) && (int) ($data['unit'] ?? 0) === $unit->id) {
            return $data;
        }

        // Barcode-only receipts predate operation focus. Recover it from the
        // pass that finished with the receipt or the scan presented in this session.
        $second = Carbon::parse($recordedAt)->startOfSecond();
        $end = $second->copy()->addSecond();
        if ($status === 'completed') {
            $query = DB::table('execution_passes')->where('card_id', $card->id)
                ->where('finished_by', $request->user()->id)
                ->where('finished_at', '>=', $second->copy()->subSecond())->where('finished_at', '<', $end);
        } else {
            $from = $status === 'duplicate' ? $second->copy()->subSeconds(2) : $second;
            $location = ['card_id' => $card->id, 'workstation_id' => $this->station($request)->id];
            $between = fn ($table) => DB::table($table)->where($location)->where('scanned_at', '>=', $from)
                ->where('scanned_at', '<', $end)->select('step_no', 'cycle');
            $query = $between('station_terminal_presentations')->where('session_hash', $this->session($request))
                ->union($between('station_terminal_step_state')->where('presented_session', $this->session($request)));
        }
        $operations = $query->limit(2)->get(['step_no', 'cycle']);
        abort_unless($operations->count() === 1, 403);

        return ['step' => (int) $operations[0]->step_no, 'cycle' => (int) $operations[0]->cycle, 'release' => (int) $card->release_id];
    }

    private function receiptClaim(Request $request, array $result): ?array
    {
        $focus = $result['focus'] ?? null;
        if (! $focus || ! ($unitId = $result['unit'] ?? null) || in_array($result['status'] ?? null, ['exception_opened', 'exception_resolved'], true)) {
            return null;
        }
        $unit = SerialUnit::where('tenant_id', $request->user()->tenant_id)->findOrFail($unitId);
        $card = Execution::card($unit);
        $step = Execution::unitStep(Execution::plan($card->release_id), (int) $focus['step']);
        $claim = app(StationAssignments::class)->record($card, $step, (int) $focus['cycle']);

        return $claim ? $this->claimIdentity($claim) : null;
    }

    private function claimIdentity(object $claim): array
    {
        return ['id' => (int) $claim->id, 'station' => (int) $claim->workstation_id];
    }

    private function deskResult(Request $request, array $result): JsonResponse
    {
        if (in_array($result['status'] ?? null, ['completed', 'preparation_required', 'misscan_cancelled'], true)) {
            return $this->json($result + [
                'job' => null, 'waiting' => null, 'queue' => [],
                'station_exceptions' => app(StationExceptionService::class)->openForStation($this->station($request), $request->user()->tenant_id),
            ]);
        }

        return $this->json($result + $this->work->desk(
            $this->station($request), $request->user(), $result['unit'] ?? null, $this->session($request), $result['focus'] ?? null));
    }

    private function session(Request $request): ?string
    {
        $id = $request->header('X-Station-Session');

        return $id === null ? null : hash('sha256', $id);
    }

    private function json(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }
}
