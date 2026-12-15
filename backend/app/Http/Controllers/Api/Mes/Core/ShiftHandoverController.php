<?php

namespace App\Http\Controllers\Api\Mes\Core;

use App\Enums\PalletStatus;
use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Requests\Api\Mes\Core\ShiftHandoverRequest;
use App\Models\ExecutionBadPartCase;
use App\Models\Issue;
use App\Models\Line;
use App\Models\PackagingScanLog;
use App\Models\Pallet;
use App\Models\ScrapEntry;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\ShiftHandover;
use App\Models\WorkOrder;
use App\Models\WorkOrderShiftEntry;
use App\Services\Packaging\ShiftHandoverCalculator;
use App\Support\ShiftHandoverPresenter;
use App\Support\ShiftWindow;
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
        $page = ShiftHandover::where('tenant_id', $tenant)->when($line, fn ($q) => $q->where('line_id', $line))
            ->with(ShiftHandoverPresenter::relations())->latest('confirmed_at')->latest('id')
            ->paginate($request->integer('per_page', 25));

        return $this->ok($page->getCollection()->map(ShiftHandoverPresenter::summary(...)), meta: [
            'lines' => Line::where('tenant_id', $tenant)->active()->orderBy('name')->get(['id', 'name', 'code']),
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
        $balance = $line ? $this->calculator->compute($line) : $this->plantBalance($tenant);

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

    private function plantBalance(?int $tenant): array
    {
        // compute(null) omits the work-order predicate on shift entries, scrap and scan logs.
        // Scope those tables via their parent, and resolve the window from this plant's schedule.
        $window = ShiftWindow::current(null, Shift::forActiveTenantLines($tenant));
        $shift = $window->shift?->id;
        $period = [$window->start, $window->end];
        $orders = WorkOrder::where('tenant_id', $tenant)->select('id');
        $produced = (int) round((float) WorkOrderShiftEntry::whereIn('work_order_id', $orders)
            ->whereDate('production_date', $window->businessDate)->when($shift, fn ($q) => $q->where('shift_id', $shift))->sum('quantity'));
        $scrap = (int) round((float) ScrapEntry::whereIn('work_order_id', $orders)
            ->whereBetween('reported_at', $period)->when($shift, fn ($q) => $q->where('shift_id', $shift))->sum('quantity'));
        $good = max(0, $produced - $scrap);
        $packed = PackagingScanLog::whereIn('work_order_id', $orders)->whereBetween('scanned_at', $period)->count();
        $unpacked = max(0, $good - $packed);
        $pallets = Pallet::where('tenant_id', $tenant)->whereIn('work_order_id', $orders);
        $shipped = (int) (clone $pallets)->where('status', PalletStatus::Shipped->value)->whereBetween('shipped_at', $period)->sum('qty');
        $open = $pallets->where('status', PalletStatus::Open->value);
        $openQty = (int) $open->sum('qty');

        return [
            'line_id' => null,
            'shift_id' => $shift,
            'shift' => $window->shiftPayload(),
            'window' => [
                'start' => $window->start->toIso8601String(),
                'end' => $window->end->toIso8601String(),
                'business_date' => $window->businessDate,
            ],
            'produced_qty' => $produced,
            'scrap_qty' => $scrap,
            'good_qty' => $good,
            'packed_qty' => $packed,
            'wip_open_pallets_qty' => $openQty,
            'wip_open_pallets_count' => $open->count(),
            'wip_unpacked_qty' => $unpacked,
            'wip_total_qty' => $openQty + $unpacked,
            'shipped_qty' => $shipped,
            'discrepancies' => array_filter([
                'unpacked' => ['label' => '良品尚未包装', 'value' => $unpacked, 'severity' => 'warning'],
                'awaiting_shipment' => ['label' => '已包装尚未发运', 'value' => $packed - $shipped, 'severity' => 'info'],
                'over_packed' => ['label' => '包装数量超过良品数量，请核对', 'value' => $packed - $good, 'severity' => 'danger'],
            ], fn ($item) => $item['value'] > 0),
            'open_pallets' => $open->with('workOrder:id,order_no')->latest('updated_at')->limit(100)->get()
                ->map(fn ($pallet) => ['id' => $pallet->id, 'pallet_no' => $pallet->pallet_no,
                    'order_no' => $pallet->workOrder?->order_no, 'qty' => (int) $pallet->qty])->all(),
        ];
    }
}
