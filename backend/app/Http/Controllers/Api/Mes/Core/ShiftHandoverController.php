<?php

namespace App\Http\Controllers\Api\Mes\Core;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Requests\Api\Mes\Core\ShiftHandoverRequest;
use App\Models\ExecutionBadPartCase;
use App\Models\Issue;
use App\Models\SerialUnit;
use App\Models\ShiftHandover;
use App\Models\WorkOrder;
use App\Scopes\TenantScope;
use App\Services\Packaging\ShiftHandoverCalculator;
use App\Support\ShiftHandoverPresenter;
use App\Sync\MesRealtimeBroadcaster;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ShiftHandoverController
{
    use RespondsWithMesJson;

    private const DUPLICATE = '该班次本营业日已提交过交接班记录。';

    public function __construct(private ShiftHandoverCalculator $calculator) {}

    public function index(ShiftHandoverRequest $request): JsonResponse
    {
        $tenant = $request->user()->tenant_id;
        $line = $request->lineId();
        $lines = TenantScope::linesFor($tenant, $request->user());
        $page = ShiftHandover::where('tenant_id', $tenant)
            ->when(! TenantScope::unrestrictedLines($request->user()), fn ($q) => $q->whereIn('line_id', (clone $lines)->select('id')))
            ->when($line, fn ($q) => $q->where('line_id', $line))
            ->with(ShiftHandoverPresenter::relations())->latest('confirmed_at')->latest('id')
            ->paginate($request->integer('per_page', 25));

        return $this->ok($page->getCollection()->map(ShiftHandoverPresenter::summary(...)), meta: [
            'lines' => $lines->active()->orderBy('name')->get(['id', 'name', 'code']),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ]);
    }

    public function preview(ShiftHandoverRequest $request): JsonResponse
    {
        return $this->ok($this->balance($request->user()->tenant_id, $request->lineId()));
    }

    public function store(ShiftHandoverRequest $request): JsonResponse
    {
        $actor = $request->user();
        $tenant = $actor->tenant_id;
        $line = $request->lineId();

        try {
            $record = DB::transaction(function () use ($request, $actor, $tenant, $line) {
                // The table has no unique key. Serialize confirmations even before the first
                // snapshot exists, including the standalone plant which has no tenant row.
                DB::table('users')->where('tenant_id', $tenant)->orderBy('id')->lockForUpdate()->first(['id']);
                $balance = $this->balance($tenant, $line);
                $window = $balance['window'];
                if ($request->validated('window_start', $window['start']) !== $window['start']) {
                    throw ValidationException::withMessages(['window_start' => '班次已切换，请刷新预览后重新确认。']);
                }
                $start = Carbon::parse($window['start']);
                $exists = ShiftHandover::where('tenant_id', $tenant)->where('line_id', $line)
                    ->where('shift_id', $balance['shift_id'])->whereDate('business_date', $window['business_date'])
                    // The fallback day and night shifts both have a null shift id.
                    ->when($balance['shift_id'] === null, fn ($q) => $q->where('shift_start', $start))->exists();
                if ($exists) {
                    throw ValidationException::withMessages(['shift_id' => self::DUPLICATE]);
                }

                return ShiftHandover::create([
                    ...Arr::only($balance, ['shift_id', 'line_id', 'produced_qty', 'scrap_qty', 'good_qty', 'packed_qty',
                        'wip_open_pallets_qty', 'wip_unpacked_qty', 'shipped_qty', 'discrepancies']),
                    'business_date' => $window['business_date'],
                    'shift_start' => $start,
                    'shift_end' => Carbon::parse($window['end']),
                    'breakdown' => [
                        ...Arr::only($balance, ['shift', 'wip_total_qty', 'open_pallets', 'mes_snapshot']),
                        'open_pallets_count' => $balance['wip_open_pallets_count'],
                    ],
                    'notes' => $request->validated('notes'),
                    'tenant_id' => $tenant,
                    'confirmed_by' => $actor->id,
                    'confirmed_at' => now(),
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['shift_id' => self::DUPLICATE]);
        }

        MesRealtimeBroadcaster::notify($tenant, 'wallboard', 'handover_created', $record->id);

        return $this->ok(ShiftHandoverPresenter::present($record->load(ShiftHandoverPresenter::relations())), '交接班已确认。', status: 201);
    }

    private function balance(?int $tenant, ?int $line): array
    {
        $orders = WorkOrder::where('tenant_id', $tenant)->when($line, fn ($q) => $q->where('line_id', $line))->select('id');
        $balance = $this->calculator->compute($line, $tenant);

        // These are live stocks at handover, including outstanding work from earlier shifts.
        $balance['mes_snapshot'] = [
            'wip_units' => SerialUnit::where('tenant_id', $tenant)->when($line, fn ($q) => $q->whereIn('work_order_id', $orders))
                ->whereNotIn('status', SerialUnit::TERMINAL_STATUSES)->count(),
            'open_bad_parts' => ExecutionBadPartCase::where('tenant_id', $tenant)->whereIn('work_order_id', $orders)
                ->whereNotIn('status', [ExecutionBadPartCase::CLOSED, ExecutionBadPartCase::CANCELLED])->count(),
            'open_issues' => Issue::whereIn('work_order_id', $orders)
                ->whereIn('status', [Issue::STATUS_OPEN, Issue::STATUS_ACKNOWLEDGED])->count(),
        ];

        return $balance;
    }
}
