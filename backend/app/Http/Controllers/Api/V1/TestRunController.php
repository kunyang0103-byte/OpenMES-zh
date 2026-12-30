<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IngestTestRunRequest;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Scopes\TenantScope;
use App\Services\Execution\Execution;
use App\Services\Execution\Testing\DeviceTestReport;
use App\Services\Execution\Testing\TestReportService;
use App\Services\Traceability\TestLog\TestLogImporter;
use App\Services\Traceability\TestLog\TestLogParser;
use App\Support\UnitSerialisation;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Test results straight from the tester. The station posts the run it just
 * finished - the same lines it writes to its JSONL log, or a plain JSON
 * object - and the importer records it on the unit's history exactly as the
 * file import would: the unit is registered on first sight, the verdict runs
 * the plant's fail policy, a pallet the unit is on re-reads its quality, and
 * a run sent twice is recorded once.
 */
class TestRunController extends Controller
{
    public function __construct(
        private readonly TestLogParser $parser,
        private readonly TestLogImporter $importer,
        private readonly DeviceTestReport $deviceReport,
        private readonly TestReportService $reports,
    ) {}

    public function store(IngestTestRunRequest $request): JsonResponse
    {
        abort_unless(! $request->user()->isWorkstationAccount() && ($request->user()->hasAnyRole(['Admin', 'Supervisor', 'Operator', 'Tester'])
            || Execution::can($request->user(), Execution::DEVICE)), 403);
        $actor = $request->user();
        if (Execution::can($actor, Execution::DEVICE)) {
            $raw = $request->getContent();
            Execution::require(strlen($raw) <= 10 * 1024 * 1024, '原始报告不得超过 10 MB。');
            [$deviceRun, $taskId] = $this->deviceReport->decode($raw);
            $stationCode = $request->input('workstation') ?? $deviceRun?->station;
            $exact = $deviceRun ? Execution::lookup($deviceRun->serialNo, $actor)
                ?? ($deviceRun->psn ? Execution::lookup($deviceRun->psn, $actor) : null) : null;
            if ($taskId || ($deviceRun && trim($deviceRun->serialNo) === '') || ($exact && $this->reports->usesReports($exact, $deviceRun))
                || (! $deviceRun && $stationCode)) {
                return $this->storeReport($request);
            }
        }
        $records = $request->records();
        if ($records === []) {
            return response()->json(['message' => __('The request holds no test-run records.')], 422);
        }

        try {
            $run = $this->parser->parseRecords($records);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => __('Test log not recognised: :reason', ['reason' => $e->getMessage()])], 422);
        }
        if ($run === null) {
            return response()->json(['message' => __('The records do not hold a complete test run.')], 422);
        }

        $order = $request->filled('work_order')
            ? WorkOrder::forUser($actor)->where('order_no', $request->input('work_order'))->firstOrFail() : null;
        $code = $request->input('workstation') ?? $run->station;
        $station = $code ? Workstation::where('code', $code)->whereIn('line_id', TenantScope::linesFor($actor->tenant_id, $actor)->select('id'))->first() : null;
        // An unknown station is legal in an instrument log. Never allow the
        // importer's fallback lookup to select an existing, inaccessible one.
        abort_if($code && ! $station && ($request->filled('workstation') || Workstation::where('code', $code)->exists()), 404);
        $this->checkUnits($actor, $run->serialNo, $run->psn);

        try {
            $result = DB::transaction(function () use ($run, $order, $station, $request, $actor) {
                $result = $this->importer->import($run, array_filter([
                    'work_order' => $order,
                    'workstation' => $station,
                    'operator' => $actor,
                    'source' => $request->input('source') === 'local_training_simulator' ? 'api' : $request->input('source', 'api'),
                ]));
                $this->checkUnit($actor, $result['unit']);

                return $result;
            });
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $duplicate = $result['status'] === TestLogImporter::DUPLICATE;
        $unit = $result['unit'];

        return response()->json([
            'message' => $duplicate ? __('Test run already recorded') : __('Test run recorded'),
            'status' => $result['status'],
            'data' => [
                'unit' => ['id' => $unit->id, 'serial_no' => $unit->serial_no, 'psn' => $unit->psn, 'status' => $unit->status, 'work_order_id' => $unit->work_order_id],
                'run_id' => $run->runId,
                'verdict' => $run->verdict,
                'history_id' => $result['entry']?->id,
            ],
        ], $duplicate ? 200 : 201);
    }

    public function storeReport(IngestTestRunRequest $request): JsonResponse
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::DEVICE);
        $raw = $request->getContent();
        Execution::require(strlen($raw) <= 10 * 1024 * 1024, '原始报告不得超过 10 MB。');
        [$run, $taskId] = $this->deviceReport->decode($raw);
        if ($run) {
            $this->checkUnits($actor, $run->serialNo, $run->psn);
        }
        $station = $this->reports->deviceStation($request->input('workstation') ?? $run?->station, $taskId, $actor);
        abort_unless(TenantScope::linesFor($actor->tenant_id, $actor)->whereKey($station->line_id)->exists(), 404);
        [$report, $new] = $this->reports->ingest($raw, 'device-report.json', $station, $actor, 'api');

        return response()->json([
            'status' => $new ? $report->status : 'duplicate',
            'data' => ['report_id' => $report->id, 'status' => $report->status, 'run_id' => $report->run_key,
                'history_id' => $report->history_id, 'sha256' => $report->sha256],
        ], ! $new ? 200 : ($report->status === 'recorded' ? 201 : 202));
    }

    private function checkUnits(User $actor, string $serial, ?string $psn): void
    {
        $settings = app(UnitSerialisation::class);
        $values = array_filter([$settings->normalize($serial), $settings->normalize($psn)], fn ($value) => $value !== null);
        $units = SerialUnit::where(fn ($q) => $q->whereIn('serial_no', $values)->orWhereIn('psn', $values))->get();
        foreach ($units as $unit) {
            $this->checkUnit($actor, $unit);
        }
    }

    private function checkUnit(User $actor, SerialUnit $unit): void
    {
        abort_unless($unit->tenant_id === $actor->tenant_id, 404);
        if ($unit->work_order_id !== null) {
            Execution::order($unit->work_order_id, $actor, lock: false);
        }
        if ($unit->batch_id !== null) {
            abort_unless($unit->batch()->whereHas('workOrder', fn ($q) => $q->forUser($actor))->exists(), 404);
        }
    }
}
