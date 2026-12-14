<?php

namespace App\Services\Execution;

use App\Models\ExecutionStationException as StationException;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\Workstation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StationExceptionService
{
    private const RELATIONS = [
        'workstation:id,code,name', 'workOrder:id,order_no', 'serialUnit:id,serial_no,psn', 'reporter:id,name', 'resolver:id,name',
    ];

    public function __construct(private ProductionTimeService $time) {}

    public function open(Workstation $station, User $actor, array $data): array
    {
        $this->authorizeStation($station, $actor);
        $category = (string) ($data['category'] ?? '');
        Execution::require(in_array($category, StationException::CATEGORIES, true), '请选择有效的异常停工类型。');
        $description = trim((string) ($data['description'] ?? ''));
        Execution::require($description !== '', '请填写异常情况说明。');

        return DB::transaction(function () use ($station, $actor, $data, $category, $description) {
            // 与扫码开工按相同顺序锁定工单和设备，避免登记异常与扫码复工相互等待。
            $unit = $stepNo = $cycle = $timeRunId = $focus = null;
            if (! empty($data['unit'])) {
                $units = SerialUnit::where('tenant_id', $actor->tenant_id)->whereKey((int) $data['unit']);
                $order = app(StationTerminalWork::class)->orders($station, $actor)
                    ->whereIn('id', (clone $units)->select('work_order_id'))->lockForUpdate()->first();
                $unit = $order ? $units->where('work_order_id', $order->id)->lockForUpdate()->first() : null;
                Execution::require($unit !== null, '所选设备不属于本工位可执行范围。');
            }
            // 同一工位串行检查重复登记，包括没有设备行可锁的扫码前异常。
            $station = Workstation::where('tenant_id', $actor->tenant_id)->where('line_id', $station->line_id)
                ->lockForUpdate()->findOrFail($station->id);
            $pausedClock = false;
            $open = $this->openQuery($station, $actor->tenant_id);
            if ($unit) {
                $card = Execution::card($unit);
                $stepNo = (int) $data['step'];
                $cycle = (int) $data['cycle'];
                $release = (int) $data['release'];
                Execution::require((int) $card->release_id === $release && Execution::stepCycle($card, $stepNo) === $cycle,
                    '设备当前工序或轮次已变化，请刷新工位后重试。');
                $step = Execution::readyStep($card, Execution::plan($release), $stepNo);
                Execution::require($step && in_array($station->id, StationAssignments::stationIds($step), true)
                    && (app(StationAssignments::class)->actual($card, $step) ?? $station->id) === $station->id,
                    '所选设备不属于本工位可执行范围。');
                Execution::require(! $open->where('serial_unit_id', $unit->id)->where('step_no', $stepNo)->exists(),
                    '当前设备在本工位已有未解除的停工异常。');
                $clock = $this->time->status($card, $stepNo, $actor);
                if (($data['pause_clock'] ?? true) && $clock && $clock['state'] === 'active' && (int) $clock['station_id'] === $station->id) {
                    $note = '['.StationException::CATEGORY_LABELS[$category].'] '.$description;
                    $timeRunId = (int) $clock['id'];
                    $this->time->stop($unit, $timeRunId, $actor, 'paused', mb_substr($note, 0, 500), (int) $clock['revision'], shiftSupport: true);
                    $pausedClock = true;
                }
                $focus = ['step' => $stepNo, 'cycle' => $cycle, 'release' => $release];
            } else {
                Execution::require(! $open->whereNull('serial_unit_id')->where('category', $category)->exists(),
                    '本工位已有同类未解除异常，请先解除或补充处理。');
            }

            $record = StationException::create([
                'tenant_id' => $actor->tenant_id, 'line_id' => $station->line_id, 'workstation_id' => $station->id,
                'work_order_id' => $unit?->work_order_id, 'serial_unit_id' => $unit?->id,
                'step_no' => $stepNo, 'cycle' => $cycle, 'time_run_id' => $timeRunId,
                'category' => $category, 'status' => StationException::STATUS_OPEN, 'paused_clock' => $pausedClock,
                'unit_code_input' => trim((string) ($data['unit_code_input'] ?? '')) ?: null, 'description' => $description,
                'reported_by' => $actor->id, 'started_at' => now(),
            ]);
            if ($unit) {
                Execution::event($unit, $actor, 'terminal_exception_opened', [
                    'exception_id' => $record->id, 'category' => $category, 'paused_clock' => $pausedClock,
                    'step' => $stepNo, 'cycle' => $cycle, 'description' => $description,
                ], $station->id);
            }

            return [
                'status' => 'exception_opened', 'message' => $pausedClock ? '已登记异常并暂停本台工时计时。' : '已登记工位异常。',
                'exception' => $this->present($record), 'clock_paused' => $pausedClock, 'unit' => $unit?->id,
                ...($focus ? ['focus' => $focus] : []),
            ];
        }, 3);
    }

    public function resolve(Workstation $station, int $exceptionId, User $actor, array $data = [], ?string $session = null): array
    {
        $this->authorizeStation($station, $actor);

        return DB::transaction(function () use ($station, $exceptionId, $actor, $data, $session) {
            $records = StationException::where('tenant_id', $actor->tenant_id)->where('workstation_id', $station->id)
                ->where('line_id', $station->line_id)->whereKey($exceptionId);
            // 先锁工单，再重读并锁定异常，确保与扫码自动解除互斥。
            $orderId = (clone $records)->where('status', StationException::STATUS_OPEN)->value('work_order_id');
            if ($orderId !== null) {
                Execution::order((int) $orderId, $actor, lock: true, shiftSupport: true);
            }
            $record = $records->lockForUpdate()->firstOrFail();
            if ($record->status === StationException::STATUS_RESOLVED) {
                return [
                    'status' => 'exception_resolved', 'message' => '该工位异常已解除。', 'exception' => $this->present($record),
                    'clock_resumed' => false, 'unit' => $record->serial_unit_id,
                ];
            }

            $this->close($record, $actor, trim((string) ($data['resolution_note'] ?? '')) ?: null);
            $resumeRequested = $record->paused_clock && ($data['resume_clock'] ?? true);
            $clockResumed = false;
            $unit = $focus = null;
            if ($record->serial_unit_id) {
                $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $record->work_order_id)
                    ->lockForUpdate()->find($record->serial_unit_id);
            }
            if ($unit) {
                $card = DB::table('execution_cards')->where('serial_unit_id', $unit->id)->first();
                if ($card && $record->step_no) {
                    $focus = [
                        'step' => $record->step_no, 'cycle' => Execution::stepCycle($card, $record->step_no),
                        'release' => (int) $card->release_id,
                    ];
                    if ($resumeRequested && $record->time_run_id && $focus['cycle'] === $record->cycle) {
                        $clockResumed = $this->resume($record, $unit, $card, $actor, $session);
                    }
                }
                $this->logResolution($record, $unit, $actor, $clockResumed);
            }

            return [
                'status' => 'exception_resolved',
                'message' => $clockResumed ? '异常已解除，已自动恢复本台工时计时。'
                    : ($resumeRequested ? '异常已解除（当前工时未能自动恢复，请核对设备状态或重新扫码）。' : '工位异常已解除。'),
                'exception' => $this->present($record->fresh()), 'clock_resumed' => $clockResumed, 'unit' => $unit?->id,
                ...($focus ? ['focus' => $focus] : []),
            ];
        }, 3);
    }

    private function resume(StationException $record, SerialUnit $unit, object $card, User $actor, ?string $session): bool
    {
        // 仅恢复本异常暂停的同一轮工时，换班后由现场扫码接续。
        $run = DB::table('execution_time_runs as r')->join('execution_passes as p', 'p.id', '=', 'r.pass_id')
            ->where('r.id', $record->time_run_id)->where('r.state', 'paused')->where('r.workstation_id', $record->workstation_id)
            ->where('p.card_id', $card->id)->where('p.step_no', $record->step_no)->where('p.cycle', $record->cycle)
            ->whereNull('p.finished_at')->whereNull('p.invalidated_at')->lockForUpdate()->first(['r.id']);
        if (! $run) {
            return false;
        }
        $clock = $this->time->status($card, $record->step_no, $actor);
        if (($clock['state'] ?? null) !== 'paused' || (int) $clock['id'] !== (int) $run->id) {
            return false;
        }

        try {
            app(UnitProductionService::class)->startTerminal($unit, $record->step_no, $record->workstation_id, $actor,
                shiftSupport: true, session: $session);

            return true;
        } catch (ValidationException) {
            // 质量冻结或工时冲突会回滚开工子事务，保留异常解除记录。
            return false;
        }
    }

    public function autoResolveForUnitStep(Workstation $station, SerialUnit $unit, int $stepNo, User $actor, string $note = '现场重新扫码恢复作业'): void
    {
        $this->authorizeStation($station, $actor);
        abort_unless($unit->tenant_id === $actor->tenant_id, 404);
        DB::transaction(function () use ($station, $unit, $stepNo, $actor, $note) {
            $records = $this->openQuery($station, $unit->tenant_id)->where('serial_unit_id', $unit->id)
                ->where('step_no', $stepNo)->orderBy('id')->lockForUpdate()->get();
            foreach ($records as $record) {
                $this->close($record, $actor, $note);
                $this->logResolution($record, $unit, $actor, $record->paused_clock);
            }
        });
    }

    private function authorizeStation(Workstation $station, User $actor): void
    {
        Execution::authorize($actor, Execution::OPERATE);
        abort_unless($station->tenant_id === $actor->tenant_id, 404);
        app(ShiftSupport::class)->guardStation($actor, (int) $station->line_id, $station->id);
    }

    private function close(StationException $record, User $actor, ?string $note): void
    {
        $now = now();
        $record->update([
            'status' => StationException::STATUS_RESOLVED, 'resolved_by' => $actor->id, 'resolved_at' => $now,
            'resolution_note' => $note, 'duration_seconds' => max(0, (int) $record->started_at->diffInSeconds($now)),
        ]);
    }

    private function logResolution(StationException $record, SerialUnit $unit, User $actor, bool $resumed): void
    {
        Execution::event($unit, $actor, 'terminal_exception_resolved', [
            'exception_id' => $record->id, 'duration_seconds' => $record->duration_seconds,
            'clock_resumed' => $resumed, 'resolution_note' => $record->resolution_note,
        ], $record->workstation_id);
    }

    private function openQuery(Workstation $station, ?int $tenantId): Builder
    {
        return StationException::where('tenant_id', $tenantId)->where('workstation_id', $station->id)->where('line_id', $station->line_id)
            ->where('status', StationException::STATUS_OPEN);
    }

    public function openForStation(Workstation $station, ?int $tenantId): array
    {
        return $this->openQuery($station, $tenantId)->with(self::RELATIONS)->latest('started_at')->latest('id')
            ->get()->map($this->present(...))->all();
    }

    public function forUnit(SerialUnit $unit): array
    {
        return StationException::where('tenant_id', $unit->tenant_id)->where('serial_unit_id', $unit->id)
            ->with(self::RELATIONS)->latest('started_at')->latest('id')->get()->map($this->present(...))->all();
    }

    public function listForTenant(User $actor, array $filters, int $perPage, int $page): LengthAwarePaginator
    {
        $query = StationException::where('tenant_id', $actor->tenant_id)->with(self::RELATIONS);
        if (! $actor->hasAnyRole(['Admin', 'Supervisor'])) {
            $query->whereIn('line_id', $actor->lines()->select('lines.id'));
        }
        foreach (['status', 'category', 'line_id', 'workstation_id', 'work_order_id', 'serial_unit_id'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }

        return $query->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")->latest('started_at')->latest('id')
            ->paginate($perPage, page: $page)->through($this->present(...));
    }

    public function present(StationException $row): array
    {
        $row->loadMissing(self::RELATIONS);

        return [
            ...$row->only('id', 'line_id', 'workstation_id', 'work_order_id', 'serial_unit_id', 'step_no', 'cycle', 'time_run_id',
                'category', 'status', 'paused_clock', 'unit_code_input', 'description', 'reported_by', 'resolved_by',
                'resolution_note', 'duration_seconds'),
            'workstation_code' => $row->workstation?->code, 'workstation_name' => $row->workstation?->name,
            'order_no' => $row->workOrder?->order_no, 'serial_no' => $row->serialUnit?->serial_no ?? $row->serialUnit?->psn,
            'category_label' => StationException::CATEGORY_LABELS[$row->category],
            'reported_by_name' => $row->reporter?->name, 'started_at' => $row->started_at->toIso8601String(),
            'resolved_by_name' => $row->resolver?->name, 'resolved_at' => $row->resolved_at?->toIso8601String(),
        ];
    }
}
