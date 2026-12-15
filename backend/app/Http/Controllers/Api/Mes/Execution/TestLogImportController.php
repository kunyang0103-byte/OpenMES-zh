<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Execution\TestLogImportRequest;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Scopes\TenantScope;
use App\Services\Execution\Execution;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\Testing\TestReportPolicy;
use App\Services\Execution\Testing\TestReportService;
use App\Services\Traceability\TestLog\MultiRunTestLogSplitter;
use App\Services\Traceability\TestLog\TestLogImporter;
use App\Services\Traceability\TestLog\TestLogParser;
use App\Services\Traceability\TestLog\TestRun;
use App\Support\UnitSerialisation;
use App\Sync\MesRealtimeBroadcaster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class TestLogImportController extends Controller
{
    use RespondsWithMesJson;

    public function __construct(
        private readonly TestLogParser $parser,
        private readonly TestLogImporter $importer,
        private readonly TestReportService $reports,
        private readonly UnitSerialisation $identifiers,
    ) {}

    public function import(TestLogImportRequest $request, int $workOrder, MultiRunTestLogSplitter $splitter): JsonResponse
    {
        $actor = $request->user();
        $order = Execution::order($workOrder, $actor, lock: false);
        $station = Workstation::withoutGlobalScope(TenantScope::class)->where('tenant_id', $actor->tenant_id)
            ->where('line_id', $order->line_id)->where('is_active', true)
            ->whereHas('line', fn ($q) => $q->withoutGlobalScope(TenantScope::class)->where('tenant_id', $actor->tenant_id)->where('is_active', true))
            ->findOrFail($request->integer('station_id'));
        $unit = $request->filled('unit_id') ? SerialUnit::where('tenant_id', $actor->tenant_id)
            ->where('work_order_id', $order->id)->findOrFail($request->integer('unit_id')) : null;
        $step = $request->filled('step') ? $request->integer('step') : null;
        $chunks = $splitter->split($request->file('file')?->get() ?? $request->validated('jsonl'));
        $parsed = $results = [];
        foreach ($chunks as $chunk) {
            try {
                $run = $this->parser->parseRecords($chunk['records']);
                $hint = $chunk['records'][0]['task_id'] ?? null;
                $byTask = $order->execution_release_id && is_string($hint) && Str::isUuid($hint);
                if ($run && (trim($run->serialNo) !== '' || $byTask)) {
                    $parsed[] = [$run, $chunk];

                    continue;
                }
            } catch (\InvalidArgumentException|\TypeError|\ErrorException) {
                // Report a localised error without exposing the source record.
            }
            $results[] = ['line' => $chunk['line'], 'status' => 'failed', 'message' => '无法解析测试轮次，请核对序列号和记录格式。'];
        }
        if (! $parsed) {
            throw ValidationException::withMessages(['jsonl' => '没有可解析的测试轮次，请检查格式和序列号。']);
        }

        usort($parsed, static function ($a, $b) {
            $left = $a[0]->processedAt();
            $right = $b[0]->processedAt();

            return ($left === null) <=> ($right === null) ?: $left <=> $right;
        });
        $imported = $duplicates = 0;
        foreach ($parsed as [$run, $chunk]) {
            $row = ['line' => $chunk['line'], 'run_id' => $run->runId, 'serial_no' => $run->serialNo, 'verdict' => $run->verdict];
            try {
                $result = DB::transaction(fn () => $this->record($run, $chunk, $actor, $order, $station, $unit, $step), 3);
                if ($result['status'] === TestLogImporter::DUPLICATE) {
                    $duplicates++;
                } else {
                    $imported++;
                }
                $results[] = $row + $result;
            } catch (Throwable $e) {
                $message = $e instanceof ValidationException ? collect($e->errors())->flatten()->first() : null;
                $results[] = $row + ['status' => 'failed', 'message' => $message && preg_match('/\p{Han}/u', $message)
                    ? $message : '导入失败，请核对工单、测试工位和单台信息。'];
            }
        }
        if ($imported) {
            MesRealtimeBroadcaster::notify($actor->tenant_id, ['orders', 'quality'], 'test_log_imported', $order->id);
        }

        return $this->ok(['total' => count($results), 'imported' => $imported, 'duplicates' => $duplicates,
            'failed' => count($results) - $imported - $duplicates, 'results' => $results]);
    }

    private function record(TestRun $run, array $chunk, User $actor, WorkOrder $order, Workstation $station, ?SerialUnit $unit, ?int $step): array
    {
        $sn = $this->identifiers->normalize($run->serialNo);
        $psn = $this->identifiers->normalize($run->psn);
        $source = 'jsonl_import';
        if ($order->execution_release_id) {
            $hint = $chunk['records'][0]['task_id'] ?? null;
            $units = SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id);
            if ($hint !== null) {
                Execution::require(is_string($hint) && Str::isUuid($hint), '测试任务号格式无效。');
                $task = DB::table('execution_test_tasks as t')->join('execution_cards as c', 'c.id', '=', 't.card_id')
                    ->where('t.id', $hint)->where('t.workstation_id', $station->id)->where('c.work_order_id', $order->id)
                    ->firstOrFail(['c.serial_unit_id', 't.step_no']);
                $unit ??= $units->findOrFail($task->serial_unit_id);
                $step ??= (int) $task->step_no;
                Execution::require($unit->id === (int) $task->serial_unit_id && $step === (int) $task->step_no, '测试任务与所选单台或工序不符。');
            } else {
                $unit ??= $units->where(fn ($q) => $q->where('serial_no', $sn)->orWhere('psn', $sn))->firstOrFail();
            }
            Execution::require(($sn === null || in_array($sn, [$unit->serial_no, $unit->psn], true)) && ($psn === null || $psn === $unit->psn),
                '测试序列号与所选单台不符。');
            $card = Execution::card($unit);
            $plan = Execution::plan($card->release_id);
            $steps = collect(Execution::unitSteps($plan))->filter(fn ($item) => $item['test']
                && ($step === null || $item['number'] === $step) && in_array($station->id, StationAssignments::stationIds($item), true));
            if ($steps->count() > 1) {
                $steps = $steps->whereIn('number', array_column(Execution::readySteps($card, $plan), 'number'));
            }
            Execution::require($steps->count() === 1, '请选择与测试工位匹配的唯一测试工序。');
            $step = $steps->first()['number'];
            if (TestReportPolicy::configured($steps->first())) {
                return $this->ingestReport($chunk, $card->id, $step, $station, $actor);
            }
            Execution::require($hint === null, '测试任务须关联已配置报告的工序。');
        }
        $result = $this->importer->import($run, [
            'work_order' => $order, 'operator' => $actor, 'actor' => $actor, 'workstation' => $station,
            'report_unit' => $unit, 'operation_number' => $step, 'source' => $source,
        ]);
        // The legacy importer can resolve an existing serial independently of report_unit.
        $actual = $result['unit'];
        Execution::require($actual->tenant_id === $actor->tenant_id && $actual->work_order_id === $order->id
            && (! $unit || $unit->is($actual)), '日志序列号与所选工单或单台不符。');

        return ['status' => $result['status']];
    }

    private function ingestReport(array $chunk, int $card, int $step, Workstation $station, User $actor): array
    {
        $matches = fn ($id) => is_string($id) && Str::isUuid($id) && DB::table('execution_test_tasks')
            ->where(['id' => $id, 'card_id' => $card, 'step_no' => $step, 'workstation_id' => $station->id])->exists();
        $stream = tmpfile();
        try {
            Execution::require($stream && fwrite($stream, $chunk['raw']) === strlen($chunk['raw']), '无法暂存测试报告。');
            $file = new UploadedFile(stream_get_meta_data($stream)['uri'], 'run-'.$chunk['line'].'.jsonl', 'application/x-ndjson', null, true);
            [$report, $new] = $this->reports->ingest($file->get(), $file->getClientOriginalName(), $station, $actor, 'upload');
            Execution::require(! $report->task_id || $matches($report->task_id), '报告关联了其他测试任务。');

            return ['status' => $new ? TestLogImporter::IMPORTED : TestLogImporter::DUPLICATE, 'report_status' => $report->status];
        } finally {
            if ($stream) {
                fclose($stream);
            }
        }
    }
}
