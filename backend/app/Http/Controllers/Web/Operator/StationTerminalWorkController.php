<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Requests\Api\Mes\Execution\ExecutionReplayAuthorization;
use App\Http\Requests\Execution\StationTerminalWorkRequest;
use App\Http\Requests\Web\Operator\StationWorkScanRequest;
use App\Models\LabelTemplate;
use App\Models\SerialUnit;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\StationTerminalExecution;
use App\Services\Execution\StationTerminalWork;
use App\Services\Execution\UnitLabelService;
use App\Services\Packaging\LabelGenerator;
use App\Support\DownloadName;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
        $focus = $request->validated();

        return $this->json($this->work->desk($this->station($request), $request->user(),
            $request->integer('unit') ?: null, $this->session($request), isset($focus['step']) ? $focus : null));
    }

    public function scan(StationWorkScanRequest $request): JsonResponse
    {
        $data = $request->validated();

        return $this->mutate($request, $data, fn () => $this->execution->scan($this->station($request), $request->user(), $data, $this->session($request)));
    }

    public function action(StationTerminalWorkRequest $request): JsonResponse
    {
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

    public function label(Request $request, int $unit, UnitLabelService $labels, LabelGenerator $generator)
    {
        $station = $this->station($request);
        $actor = $request->user();
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->whereIn('work_order_id', $this->work->orders($station, $actor)->select('id'))
            ->findOrFail($unit);
        abort_unless($labels->authorizePrint($unit, $actor, null, $station->id, shiftSupport: true), 403);
        $template = LabelTemplate::defaultFor(LabelTemplate::TYPE_SERIAL_UNIT, $actor->tenant_id);
        abort_unless($template && ($template->hasField('barcode') || $template->hasField('qr')), 422, '请配置包含条码或二维码的整机标签模板。');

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
                ->whereIn('work_order_id', (clone $orders)->select('id'))->findOrFail($unitId);
        }
        if (isset($data['order_id'])) {
            $orders->findOrFail($data['order_id']);
        }
        if (isset($result['access'])) {
            abort_unless(hash_equals($result['access'], app(ExecutionReplayAuthorization::class)->accessStamp($actor)), 403);
        } else {
            Execution::qualify($actor, $station->id, critical: false);
        }
        $focus = $result['focus'] ?? null;
        if (! $focus && $unit && (int) ($data['unit'] ?? 0) === $unit->id
            && (($result['status'] ?? null) === 'completed' || ! isset($result['access']))) {
            $focus = $data;
        }
        if ($unit && isset($focus['step'])) {
            $card = Execution::card($unit);
            $release = $focus['release'] ?? null;
            abort_if($release !== null && (int) $release !== (int) $card->release_id, 403);
            $step = Execution::unitStep(Execution::plan($card->release_id), (int) $focus['step']);
            $assignments = app(StationAssignments::class);
            if (isset($step['stations']) && (! array_key_exists('station_claim', $result) || $result['station_claim'] !== null)) {
                $cycle = $focus['cycle'] ?? null;
                $claim = $assignments->record($card, $step, $cycle === null ? null : (int) $cycle);
                abort_unless($claim, 403);
                if ((int) $claim->cycle !== Execution::stepCycle($card, $step['number'])) {
                    $current = $assignments->record($card, $step);
                    abort_unless($current?->id === $claim->id, 403);
                }

                if (isset($result['station_claim'])) {
                    abort_unless($result['station_claim'] === $this->claimIdentity($claim), 403);
                } else {
                    // Older receipts identify the operation without a claim ID. A
                    // remote signer's terminal can differ from the claimed station.
                    $remoteSigner = ($result['status'] ?? null) === 'signer' || ($data['kind'] ?? null) === 'sign';
                    abort_if(Carbon::parse($claim->claimed_at)->startOfSecond()->gt($recordedAt)
                        || (! $remoteSigner && (int) $claim->workstation_id !== $station->id), 403);
                }
            }
            if (! isset($result['access'])) {
                $assignments->qualify($unit->workOrder, $step, $station->id, $actor, shiftSupport: true);
            }
        }
        if ($unit && ($data['kind'] ?? null) === 'inspection_sign' && ($data['role'] ?? null) === 'mutual') {
            app(ProcessInspectionService::class)->authorizeTerminalMutualReplay($unit, $data['step'], $data['action_id'],
                $request->attributes->get('stationTerminal'), $actor, $data);
        }
    }

    private function receiptClaim(Request $request, array $result): ?array
    {
        $focus = $result['focus'] ?? null;
        if (! $focus || ! ($unitId = $result['unit'] ?? null)) {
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
