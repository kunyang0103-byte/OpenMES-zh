<?php

namespace App\Http\Controllers\Api\Mes\Core;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Core\WallboardRequest;
use App\Models\ExecutionShiftStaffing;
use App\Models\Line;
use App\Models\Shift;
use App\Models\User;
use App\Models\Workstation;
use App\Models\WorkstationState;
use App\Services\Execution\WallboardService;
use App\Support\ShiftWindow;
use App\Sync\MesRealtimeBroadcaster;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WallboardController extends Controller
{
    use RespondsWithMesJson;

    private const PREVIEW_KEY = 'mes-staffing-preview:';

    public function __construct(private WallboardService $wallboard) {}

    public function index(WallboardRequest $request): JsonResponse
    {
        $actor = $request->user();
        $filters = $request->validated();
        $lines = $this->selectedLines($actor, $filters);
        $shifts = Shift::forActiveTenantLines($actor->tenant_id);
        $day = $filters['business_date'] ?? $filters['date']
            ?? ShiftWindow::current($filters['line_id'] ?? null, $shifts)->businessDate;
        $staffing = $this->staffing($actor)->where('business_date', $day)->whereIn('line_id', $lines->pluck('id'))->get()->groupBy('line_id');
        $stations = Workstation::active()->whereIn('line_id', $lines->pluck('id'))->orderBy('code')->orderBy('id')->get()->groupBy('line_id');
        if (isset($filters['shift_id'])) {
            abort_unless($shifts->contains('id', $filters['shift_id']), 404);
        }
        $windows = $lines->mapWithKeys(fn ($line) => [$line->id => $this->selectedWindow($line, $day, $filters, $shifts)]);
        $names = $windows->map(fn ($window) => $window ? self::shiftRef($window)['name'] : null);
        $snapshot = $this->wallboard->snapshot($actor->tenant_id, $day, lineShifts: $names->all());
        $metricsByLine = collect($snapshot['lines'])->keyBy('line_id');
        $holds = collect($snapshot['holds'])->countBy('line_id');
        $stationStates = $this->stationStates($windows, $stations);
        $result = [];
        foreach ($lines as $line) {
            $window = $windows->get($line->id);
            if (! $window && (isset($filters['shift_id']) || isset($filters['shift']))) {
                continue;
            }
            $shift = $window ? self::shiftRef($window) : null;
            $shiftName = $names->get($line->id);
            $metrics = $metricsByLine->get($line->id);
            if (! $metrics) {
                continue;
            }
            $record = $staffing->get($line->id, collect())->firstWhere('shift_name', $shiftName);
            $stationRows = $stations->get($line->id, collect());
            $result[] = [
                ...$metrics,
                'line' => $line->only('id', 'code', 'name'),
                'shift' => $shift,
                'planned_qty' => $metrics['planned_output'],
                'completed_qty' => $metrics['good_output_today'],
                'open_holds' => $holds->get($line->id, 0),
                'state' => $metrics['status'],
                'staffing' => $record ? $this->present($record, $line->code, $window?->shift?->code) : null,
                'stations' => $stationRows->map(fn (Workstation $station) => [
                    ...$station->only('id', 'code'), 'state' => $stationStates[$station->id] ?? 'unknown',
                ])->values(),
            ];
        }

        $availableShifts = collect([
            ExecutionShiftStaffing::DEFAULT_SHIFT,
            '夜班',
            ...$shifts->pluck('name')->all(),
        ])->filter()->unique()->values()->all();

        return $this->ok(['as_of' => now()->toIso8601String(), 'business_date' => $day, 'available_shifts' => $availableShifts, 'lines' => $result]);
    }

    public function staffingIndex(WallboardRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $actor = $request->user();
        $lines = $this->selectedLines($actor, $filters)->keyBy('id');
        $shifts = Shift::forActiveTenantLines($actor->tenant_id)->keyBy('id');
        $query = $this->staffing($actor)->whereIn('line_id', $lines->keys());
        $day = $filters['business_date'] ?? $filters['date'] ?? null;
        if ($day !== null) {
            $query->where('business_date', $day);
        }
        if (isset($filters['shift_id'])) {
            abort_unless($shifts->has($filters['shift_id']), 404);
            $query->where('shift_id', $filters['shift_id']);
        }
        if (isset($filters['shift'])) {
            $query->where('shift_name', $filters['shift']);
        }
        if (isset($filters['q'])) {
            $needle = '%'.$filters['q'].'%';
            $matchedLines = $this->visibleLines($actor)->where(fn ($line) => $line
                ->whereLike('code', $needle)->orWhereLike('name', $needle))->select('id');
            $query->where(fn ($rows) => $rows->whereIn('line_id', $matchedLines)->orWhereLike('notes', $needle));
        }

        return $this->page($query->latest('business_date')->orderBy('line_id')->orderBy('id')->paginate($filters['per_page'] ?? 25),
            fn (ExecutionShiftStaffing $row) => $this->present($row, $lines->get($row->line_id)->code, $shifts->get($row->shift_id)?->code));
    }

    public function save(WallboardRequest $request): JsonResponse
    {
        $actor = $request->user();
        $input = $request->validated();

        return $this->receipt($request, $input, function () use ($actor, $input) {
            $canonical = isset($input['entry']);
            $lineKey = $input['entry']['line_code'] ?? $input['line_id'];
            $line = Line::where('tenant_id', $actor->tenant_id)->active()
                ->where($canonical ? 'code' : 'id', $lineKey)->lockForUpdate()->firstOrFail();
            $this->authorize('view', $line);
            $day = $input['entry']['business_date'] ?? $input['business_date'] ?? $input['date'];
            $schedule = Shift::forActiveTenantLines($actor->tenant_id);
            $shift = $this->selectedWindow($line, $day, $input, $schedule, $input['entry']['shift_code'] ?? null);
            $namedShift = $input['shift_name'] ?? $input['shift'] ?? null;
            if (! $shift && ($canonical || isset($input['shift_id']) || $namedShift)) {
                throw ValidationException::withMessages(['shift' => 'The shift is unavailable for this line and date.']);
            }
            $name = $shift ? self::shiftRef($shift)['name'] : ExecutionShiftStaffing::DEFAULT_SHIFT;
            if ($shift?->shift && Shift::effectiveOn($line->id, $schedule, isoDow: Carbon::parse($day)->isoWeekday())->where('name', $name)->count() > 1) {
                throw ValidationException::withMessages(['shift' => 'The selected shift name is ambiguous for this line and date.']);
            }
            $pk = ['business_date' => $day, 'line_id' => $line->id, 'shift_name' => $name];
            $row = $this->staffing($actor)->where($pk)->lockForUpdate()->first();
            $expected = (int) ($input['version'] ?? 0);
            if ($row ? ($expected === 0 || $expected !== self::version($row)) : $expected !== 0) {
                $this->conflict('STATE_CONFLICT', 'The staffing entry has changed. Reload before saving.');
            }
            $fields = $input['entry'] ?? $input;
            $saved = $this->wallboard->upsertStaffing($actor->tenant_id, [
                ...$pk, 'shift_id' => $shift?->shift?->id,
                'planned_headcount' => $fields['planned_headcount'] ?? $row?->planned_headcount ?? 0,
                'actual_headcount' => $fields['headcount'] ?? $fields['actual_headcount'] ?? $row?->actual_headcount ?? 0,
                'crew_multiplier' => $fields['crew_multiplier'],
                'target_output' => $fields['target_output'] ?? null, 'notes' => $fields['notes'] ?? null,
            ], $actor);

            return $this->ok($this->present($saved->refresh(), $line->code, $shift?->shift?->code), status: $row ? 200 : 201);
        });
    }

    public function preview(WallboardRequest $request): JsonResponse
    {
        $actor = $request->user();
        $result = $this->wallboard->previewJsonImport($actor->tenant_id, $request->importPayload());
        if ($result['errors']) {
            throw ValidationException::withMessages($result['errors']);
        }
        $visible = $this->visibleLines($actor)->pluck('id');
        $rows = [];
        foreach ($result['rows'] as $row) {
            if ($row['line'] && ! $visible->contains($row['line']['id'])) {
                $row['errors'] = ['line_code' => ['该产线不可用。']];
            }
            $keys = ['line_id' => $row['line']['id'] ?? null, ...Arr::only($row['data'], ['business_date', 'shift_id', 'shift_name'])];
            $record = $row['errors'] ? null : $this->staffing($actor)->where(Arr::except($keys, 'shift_id'))->first();
            $entry = $row['errors'] ? null : $this->normalizedImportRow($row);
            $rows[] = [
                'row' => $row['index'] + 1, 'entry' => $entry, 'line_id' => $row['errors'] ? null : $keys['line_id'],
                'shift_id' => $row['errors'] ? null : ($keys['shift_id'] ?? null),
                'action' => match (true) {
                    (bool) $row['errors'] => 'error',
                    ! $record => 'insert',
                    $this->sameStaffing($record, $row['data']) => 'unchanged',
                    default => 'update',
                },
                'errors' => (object) $row['errors'],
                'version' => $record ? self::version($record) : null,
                'occurrence' => $keys,
            ];
        }
        $canImport = $rows !== [] && ! collect($rows)->contains('action', 'error');
        $token = (string) Str::uuid();
        $expires = now()->addMinutes(30);
        if ($canImport) {
            Cache::put(self::PREVIEW_KEY.$token, [
                'expires' => $expires->timestamp, 'actor' => $actor->id, 'tenant' => $actor->tenant_id,
                'rows' => $rows,
            ], $expires);
        }

        return $this->ok([
            'token' => $canImport ? $token : null, 'expires_at' => $expires->toIso8601String(),
            'can_import' => $canImport, 'rows' => array_map(fn ($row) => Arr::except($row, ['version', 'occurrence']), $rows),
        ]);
    }

    public function import(WallboardRequest $request): JsonResponse
    {
        $actor = $request->user();
        $input = $request->validated();

        return $this->receipt($request, $input, function () use ($actor, $input) {
            $preview = Cache::get(self::PREVIEW_KEY.$input['token']);
            if (! $preview || $preview['actor'] !== $actor->id
                || $preview['tenant'] !== $actor->tenant_id || $preview['expires'] <= now()->timestamp) {
                $this->conflict('STALE_PREVIEW', 'The staffing preview expired. Preview the import again.');
            }
            $rows = collect($preview['rows']);
            $lines = $this->visibleLines($actor)->whereIn('id', $rows->pluck('line_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $entries = $rows->pluck('entry')->all();
            $payload = ['template' => 'execution_shift_staffing', 'version' => 1, 'rows' => $entries];
            $resolved = $this->wallboard->previewJsonImport($actor->tenant_id, $payload);
            if ($resolved['error_count']) {
                $this->conflict('STALE_PREVIEW', 'A line or shift changed. Preview the import again.');
            }

            $writes = [];
            $staffing = [];
            foreach ($rows as $index => $row) {
                $current = $resolved['rows'][$index];
                $occurrence = $row['occurrence'];
                $line = $lines->get($row['line_id']);
                $record = $this->staffing($actor)->where(Arr::except($occurrence, 'shift_id'))->lockForUpdate()->first();
                if (! $line || $line->code !== $row['entry']['line_code'] || $current['line']['id'] !== $line->id
                    || $current['data']['shift_id'] !== $occurrence['shift_id'] || $current['data']['shift_name'] !== $occurrence['shift_name']
                    || ($record ? self::version($record) : null) !== $row['version']) {
                    $this->conflict('STALE_PREVIEW', 'A staffing row changed. Preview the import again.');
                }
                if ($row['action'] === 'unchanged') {
                    $staffing[$index] = $this->present($record, $line->code, $current['data']['shift_code']);
                } else {
                    $writes[$index] = $row['entry'];
                }
            }
            if ($writes !== []) {
                $saved = $this->wallboard->commitJsonImport($actor->tenant_id, [...$payload, 'rows' => array_values($writes)], $actor);
                foreach (array_keys($writes) as $offset => $index) {
                    $entry = $writes[$index];
                    $staffing[$index] = $this->present($saved['staffing'][$offset]->refresh(), $entry['line_code'], $entry['shift_code'] ?? null);
                }
            }
            ksort($staffing);

            return $this->ok([
                'inserted' => $rows->where('action', 'insert')->count(), 'updated' => $rows->where('action', 'update')->count(),
                'unchanged' => $rows->where('action', 'unchanged')->count(), 'rows' => array_values($staffing),
            ]);
        });
    }

    public function export(WallboardRequest $request): JsonResponse
    {
        $actor = $request->user();
        $filters = $request->validated();
        $day = $filters['business_date'] ?? $filters['date'] ?? today()->toDateString();
        $lines = $this->selectedLines($actor, $filters)->keyBy('code');
        $shifts = Shift::forActiveTenantLines($actor->tenant_id);
        $template = $this->wallboard->exportTemplate($actor->tenant_id, $day);
        $rows = [];
        foreach ($template['lines'] as $example) {
            $line = $lines->get($example['line_code']);
            if (! $line) {
                continue;
            }
            $window = $this->selectedWindow($line, $day, $filters, $shifts);
            if ($window) {
                $shift = $window->shift;
                $rows[] = [
                    'business_date' => $day, 'line_code' => $line->code,
                    ...($shift ? ['shift_code' => $shift->code] : ['shift_name' => self::shiftRef($window)['name']]),
                    'headcount' => min(9999, $example['actual_headcount']), 'crew_multiplier' => (float) $example['crew_multiplier'],
                ];
            }
        }

        $payload = ['template' => 'execution_shift_staffing', 'version' => 1, 'rows' => $rows];
        if (($filters['locale'] ?? null) === 'zh-CN') {
            $payload = ["\u{6A21}\u{677F}" => 'execution_shift_staffing', "\u{7248}\u{672C}" => 1, "\u{884C}" => array_map(
                fn ($row) => array_combine(["\u{751F}\u{4EA7}\u{65E5}\u{671F}", "\u{4EA7}\u{7EBF}\u{7F16}\u{7801}",
                    isset($row['shift_code']) ? "\u{73ED}\u{6B21}\u{7F16}\u{7801}" : "\u{73ED}\u{6B21}",
                    '实到人数', '工时系数'], array_values($row)), $rows)];
        }

        return response()->json($payload, headers: ['Content-Disposition' => 'attachment; filename="shift-staffing.json"']);
    }

    public static function shiftRef(ShiftWindow $window): array
    {
        return [
            'id' => $window->shift?->id, 'name' => $window->shift?->name ?? ($window->start->hour === 6 ? ExecutionShiftStaffing::DEFAULT_SHIFT : "\u{591C}\u{73ED}"),
            'start' => $window->start->toIso8601String(), 'end' => $window->end->toIso8601String(),
            'business_date' => $window->businessDate,
        ];
    }

    public static function version(ExecutionShiftStaffing $row): int
    {
        return $row->version;
    }

    private function receipt(WallboardRequest $request, array $input, callable $commit): JsonResponse
    {
        return DB::transaction(function () use ($request, $input, $commit) {
            $actor = $request->user();
            $key = 'mes-staffing-receipt:'.hash('sha256', implode('|', [$actor->tenant_id, $actor->id, $request->method(), $request->path(), strtolower($input['request_key'])]));
            $digest = $this->receiptDigest(Arr::except($input, 'request_key'));
            // Use the existing database cache table on the domain connection so
            // the receipt and staffing rows commit, roll back, and retry together.
            $now = now()->toImmutable();
            $expires = $now->addDays(30)->timestamp;
            // Lock even on conflict so pruning cannot remove the row before we read it.
            // A replay must preserve the original value and must not extend its lifetime.
            DB::table('cache')->upsert(['key' => $key, 'value' => '', 'expiration' => $expires], ['key'], ['key']);
            $receipt = DB::table('cache')->where('key', $key)->lockForUpdate()->first();
            if ($receipt->expiration > $now->timestamp && $receipt->value !== '') {
                [$previous, $status, $body] = json_decode($receipt->value, true, flags: JSON_THROW_ON_ERROR);
                if (! hash_equals($previous, $digest)) {
                    $this->conflict('IDEMPOTENCY_MISMATCH', '本次提交标识已用于其他内容，请核对数据后重新提交。');
                }
                $lineIds = $request->routeIs('mes.core.staffing.import')
                    ? array_unique(array_column($body['data']['rows'], 'line_id'))
                    : [$body['data']['line_id']];
                abort_unless(Line::where('tenant_id', $actor->tenant_id)->active()->whereKey($lineIds)->count() === count($lineIds), 404);
                abort_unless($this->visibleLines($actor)->whereKey($lineIds)->count() === count($lineIds), 403);

                return response()->json($body, $status);
            }

            $response = $commit();
            MesRealtimeBroadcaster::notify($actor->tenant_id, 'wallboard', 'staffing_updated');
            DB::table('cache')->where('key', $key)->update([
                'value' => json_encode([$digest, $response->getStatusCode(), $response->getData()], JSON_THROW_ON_ERROR),
                'expiration' => $expires,
            ]);

            return $response;
        }, 3);
    }

    private function receiptDigest(array $input): string
    {
        foreach (['version', 'entry.headcount', 'entry.target_output', 'line_id', 'shift_id', 'headcount', 'actual_headcount', 'planned_headcount', 'target_output'] as $field) {
            if (($value = Arr::get($input, $field)) !== null) {
                Arr::set($input, $field, (int) $value);
            }
        }
        foreach (['crew_multiplier', 'entry.crew_multiplier'] as $field) {
            if (($value = Arr::get($input, $field)) !== null) {
                Arr::set($input, $field, (float) $value);
            }
        }

        return hash('sha256', json_encode(Arr::sortRecursive($input), JSON_THROW_ON_ERROR));
    }

    private function conflict(string $code, string $message): never
    {
        throw new HttpResponseException($this->fail($code, $message, 409));
    }

    private function visibleLines(User $actor): Builder
    {
        return Line::where('tenant_id', $actor->tenant_id)->active()
            ->when(! $actor->hasAnyRole(['Admin', 'Supervisor']), fn ($query) => $query
                ->whereIn('id', $actor->lines()->where('lines.tenant_id', $actor->tenant_id)->pluck('lines.id')));
    }

    /** Only the last state in the selected occurrence is displayed on a station tile. */
    private function stationStates(Collection $windows, Collection $stations): array
    {
        $windows = $windows->filter();
        if ($windows->isEmpty() || $stations->isEmpty()) {
            return [];
        }
        $byStation = $stations->flatten(1)->pluck('line_id', 'id');
        $rows = WorkstationState::whereIntegerInRaw('workstation_id', $byStation->keys())
            ->where('started_at', '<', $windows->max('end'))->where('started_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $windows->min('start')))
            ->orderBy('started_at')->orderBy('id')->select('workstation_id', 'state', 'started_at', 'ended_at');
        $states = [];
        foreach ($rows->cursor() as $row) {
            $window = $windows->get($byStation[$row->workstation_id]);
            if ($window && $window->start->lte(now()) && $row->started_at->lt($window->end)
                && (! $row->ended_at || $row->ended_at->gt($window->start))) {
                $states[$row->workstation_id] = $row->state;
            }
        }

        return $states;
    }

    private function selectedLines(User $actor, array $filters): Collection
    {
        if (isset($filters['line_id'])) {
            $line = Line::where('tenant_id', $actor->tenant_id)->active()->findOrFail($filters['line_id']);
            $this->authorize('view', $line);

            return collect([$line]);
        }

        return $this->visibleLines($actor)->orderBy('code')->orderBy('id')->get();
    }

    private function selectedWindow(Line $line, string $day, array $filters, Collection $shifts, ?string $code = null): ?ShiftWindow
    {
        $date = Carbon::parse($day);
        $eligible = Shift::effectiveOn($line->id, $shifts, isoDow: $date->isoWeekday());
        $name = $filters['shift_name'] ?? $filters['shift'] ?? null;
        $match = match (true) {
            $code !== null => $eligible->firstWhere('code', $code),
            isset($filters['shift_id']) => $eligible->firstWhere('id', $filters['shift_id']),
            $name !== null => $eligible->firstWhere('name', $name) ?? $eligible->firstWhere('code', $name),
            default => null,
        };
        if ($match) {
            return ShiftWindow::startingOn($match, $date);
        }
        if (in_array($name, [ExecutionShiftStaffing::DEFAULT_SHIFT, "\u{591C}\u{73ED}"], true) && $eligible->isEmpty()) {
            return ShiftWindow::fallbackAround($date->setHour($name === ExecutionShiftStaffing::DEFAULT_SHIFT ? 6 : 18));
        }
        if ($name !== null || $code !== null || isset($filters['shift_id'])) {
            return null;
        }
        $current = $eligible->isEmpty() ? ShiftWindow::fallbackAround(now()) : ShiftWindow::at($line->id, now(), $shifts);
        if ($current?->businessDate === $day) {
            return $current;
        }

        return ShiftWindow::startingOnDate($line->id, $date, $shifts)
            ?? ($eligible->isEmpty() ? ShiftWindow::fallbackAround($date->setHour(6)) : null);
    }

    private function staffing(User $actor): Builder
    {
        return ExecutionShiftStaffing::where('tenant_id', $actor->tenant_id);
    }

    private function normalizedImportRow(array $row): array
    {
        $data = $row['data'];

        return array_filter([
            'business_date' => $data['business_date'], 'line_code' => $row['line']['code'],
            'shift_code' => $data['shift_code'], 'shift_name' => $data['shift_code'] ? null : $data['shift_name'],
            'headcount' => (int) $data['actual_headcount'], 'crew_multiplier' => (float) $data['crew_multiplier'],
            'planned_headcount' => $data['planned_headcount'] ? (int) $data['planned_headcount'] : null,
            'target_output' => isset($data['target_output']) ? (int) $data['target_output'] : null, 'notes' => $data['notes'],
        ], fn ($value) => $value !== null);
    }

    private function sameStaffing(ExecutionShiftStaffing $row, array $input): bool
    {
        return (int) $input['planned_headcount'] === $row->planned_headcount
            && (int) $input['actual_headcount'] === $row->actual_headcount
            && (float) $input['crew_multiplier'] === (float) $row->crew_multiplier
            && ($input['target_output'] === null ? null : (int) $input['target_output']) === $row->target_output
            && $input['notes'] === $row->notes;
    }

    private function present(ExecutionShiftStaffing $row, string $lineCode, ?string $shiftCode): array
    {
        $updater = User::where('tenant_id', $row->tenant_id)->withTrashed()->find($row->updated_by);

        return [
            ...$row->only('id', 'line_id', 'shift_id', 'shift_name', 'planned_headcount', 'actual_headcount', 'target_output', 'notes'),
            'business_date' => $row->business_date->toDateString(), 'line_code' => $lineCode, 'shift_code' => $shiftCode,
            'headcount' => $row->actual_headcount, 'crew_multiplier' => (float) $row->crew_multiplier,
            'version' => self::version($row), 'updated_at' => $row->updated_at?->toIso8601String(),
            'updated_by' => $updater?->only('id', 'name'),
        ];
    }
}
