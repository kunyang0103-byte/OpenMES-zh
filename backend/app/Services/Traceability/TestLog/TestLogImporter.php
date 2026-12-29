<?php

namespace App\Services\Traceability\TestLog;

use App\Models\Line;
use App\Models\SerialUnit;
use App\Models\UnitStepHistory;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\UnitLabelService;
use App\Services\Traceability\SerialTraceService;
use App\Support\UnitSerialisation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Puts a parsed test run onto the unit's history: registers the unit on first
 * sight, stamps the row with the tester's own time (not the import's), resolves
 * the station, line and operator the log names to real records where they
 * exist, and leaves the verdict to the plant's fail policy (SerialTraceService).
 * Importing the same run twice is a no-op, keyed on the run id.
 */
class TestLogImporter
{
    public const IMPORTED = 'imported';

    public const DUPLICATE = 'duplicate';

    public function __construct(
        private readonly SerialTraceService $serials,
        private readonly UnitSerialisation $settings,
    ) {}

    /**
     * `operator` attributes every run to that user; `actor` is who to fall back
     * to when the log names nobody we know (the API token's user, for a tester).
     *
     * @param  array{work_order?: ?WorkOrder, workstation?: ?Workstation, operator?: ?User, actor?: ?User, source?: ?string, record_only?: bool}  $options
     * @return array{status: string, unit: SerialUnit, entry: ?UnitStepHistory}
     */
    public function import(TestRun $run, array $options = []): array
    {
        $serialNo = $this->settings->normalize($run->serialNo);
        $psn = $this->settings->normalize($run->psn);
        // A blank serial would match any unit still waiting for its label.
        if ($serialNo === null) {
            throw new InvalidArgumentException(__('The test run names no serial number.'));
        }

        return DB::transaction(function () use ($run, $serialNo, $psn, $options) {
            $known = $options['report_unit'] ?? SerialUnit::findByIdentifier($serialNo) ?? ($psn ? SerialUnit::findByIdentifier($psn) : null);
            if ($known?->workOrder?->execution_release_id) {
                $actor = $options['operator'] ?? $options['actor'] ?? null;
                $productionReport = $options['production_report'] ?? [];
                abort_unless($actor, 403);
                Execution::authorize($actor, ! empty($options['manual_evidence']) || ($productionReport['reviewed'] ?? false)
                    ? Execution::QUALITY : Execution::DEVICE);
                Execution::require($actor->tenant_id === $known->tenant_id, '设备结果所属组织与工单不符。');
                Execution::require((($run->verdictDeclared && ! ($run->verdict === 'pass' && $run->failedSteps)) || ($productionReport['reviewed'] ?? false))
                    && (! isset($options['workstation']) || ! $run->station || $options['workstation']->code === $run->station), '设备结果缺少明确判定，或工位和子测试判定冲突。');
                WorkOrder::whereKey($known->work_order_id)->lockForUpdate()->firstOrFail();
                Execution::require(! isset($options['work_order']) || $options['work_order']->id === $known->work_order_id, '测试结果关联的工单不符。');
                Execution::require(! $psn || $psn === $known->psn, '测试过程码与整机不符。');
                $card = Execution::card($known);
                if (UnitLabelService::required(Execution::plan($card->release_id))) {
                    Execution::require($serialNo === $known->serial_no, '设备上报的 SN 与本台锁定的最终 SN 不符。');
                }
            } elseif (($options['work_order'] ?? null)?->execution_release_id) {
                Execution::require(false, '受控工单需要先登记整机过程码。');
            }
            $unit = $known?->workOrder?->execution_release_id
                ? SerialUnit::lockForUpdate()->findOrFail($known->id)
                : SerialUnit::where('serial_no', $serialNo)->lockForUpdate()->first();
            // A unit started on its PSN and not labelled yet: the tester knows
            // both numbers, so the SN goes onto that unit instead of a new one.
            if (! $unit && $psn !== null) {
                $unit = SerialUnit::where('psn', $psn)->whereNull('serial_no')->lockForUpdate()->first();
                $unit?->update(['serial_no' => $serialNo]);
            }
            $unit ??= $this->serials->registerUnit($serialNo, [
                'psn' => $psn,
                'work_order_id' => ($options['work_order'] ?? null)?->id,
                'status' => SerialUnit::STATUS_IN_PRODUCTION,
            ]);

            $fill = [];
            if ($psn !== null && empty($unit->psn)) {
                $fill['psn'] = $psn;
            }
            if (isset($options['work_order']) && empty($unit->work_order_id)) {
                $fill['work_order_id'] = $options['work_order']->id;
            }
            if ($fill !== []) {
                $unit->update($fill);
            }

            if ($run->runId !== null && ($prior = $unit->history()->where('parameters->event', 'test')->where('parameters->run_id', $run->runId)->first())) {
                if ($unit->workOrder?->execution_release_id) {
                    Execution::require($prior->result === $run->verdict && ($prior->parameters['station'] ?? null) === $run->station
                        && ($prior->parameters['steps'] ?? []) == $run->steps, '同一设备运行号已收到不同的判定或测量结果。');
                }

                return ['status' => self::DUPLICATE, 'unit' => $unit, 'entry' => null];
            }

            $workstation = ($options['workstation'] ?? null) ?? ($run->station ? Workstation::where('code', $run->station)->first() : null);
            $operator = ($options['operator'] ?? null) ?? $this->operatorNamed($unit->tenant_id, $run->operator, $options['actor'] ?? null);
            Execution::require($operator->tenant_id === $unit->tenant_id, '操作员与整机不属于同一组织。');
            $line = $run->line ? Line::where('code', $run->line)->first() : null;

            $entry = $this->serials->recordStep($unit, $operator, null, [
                // An unknown station stays unknown - recordStep's fallback to the
                // operator's own station would attribute the test to the wrong bench.
                'workstation_id' => $workstation?->id,
                'exact_workstation' => true,
                'parameters' => array_filter([
                    'event' => 'test',
                    'run_id' => $run->runId,
                    'source' => $options['source'] ?? null,
                    'station' => $run->station,
                    'line' => $line?->code ?? $run->line,
                    'operator' => $run->operator,
                    'started_at' => $run->startedAt?->format('Y-m-d\TH:i:s.uP'),
                    'ended_at' => $run->endedAt?->format('Y-m-d\TH:i:s.uP'),
                    'steps' => $run->steps,
                    'failed_steps' => $run->failedSteps,
                    'report_id' => $options['production_report']['id'] ?? null,
                    'verdict_declared' => isset($options['production_report']) ? $run->verdictDeclared : null,
                    ...array_diff_key($run->extra, array_flip(['event', 'run_id', 'source', 'station', 'line', 'operator', 'started_at', 'ended_at', 'steps', 'failed_steps', 'report_id', 'verdict_declared'])),
                ], fn ($v) => $v !== null && $v !== []),
                'result' => $run->verdict,
                'skip_fail_policy' => ! empty($options['record_only']),
                'notes' => $this->notes($run),
                'processed_at' => $run->processedAt(),
            ], true, $options['manual_evidence'] ?? [], $options['production_report'] ?? [], $options['operation_number'] ?? null);

            return ['status' => self::IMPORTED, 'unit' => $unit->fresh(), 'entry' => $entry];
        });
    }

    /** The user the log names, by name, e-mail or username; else the fallback; a system account is not invented. */
    private function operatorNamed(?int $tenantId, ?string $name, ?User $fallback = null): User
    {
        $candidates = User::where('tenant_id', $tenantId);
        $user = $name ? (clone $candidates)->where(fn ($q) => $q->where('name', $name)
            ->orWhere('email', $name)->orWhere('username', $name))->first() : null;

        return $user ?? $fallback ?? $candidates->orderBy('id')->firstOrFail();
    }

    private function notes(TestRun $run): string
    {
        $text = match ($run->verdict) {
            TestRun::FAIL => __('Test verdict FAIL').($run->failedSteps ? ' - '.__('steps').': '.implode(', ', $run->failedSteps) : ''),
            TestRun::REWORK => __('Test verdict REWORK'),
            default => __('Test verdict PASS'),
        };

        return mb_strimwidth($text, 0, 500, '…');
    }
}
