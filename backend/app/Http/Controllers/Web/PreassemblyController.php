<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\ReceivingLocation;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\PreassemblyInventory as Inventory;
use App\Support\UnitSerialisation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Picqer\Barcode\BarcodeGeneratorSVG;

class PreassemblyController extends Controller
{
    public function __construct(private Inventory $inventory) {}

    public function index(Request $request): Response
    {
        $actor = $request->user();
        abort_unless(self::canView($request), 403);
        $order = $request->filled('work_order') ? Execution::order($request->integer('work_order'), $actor, false) : null;
        $batch = $request->filled('batch') ? $this->inventory->batches($actor)->where('id', $request->integer('batch'))->firstOrFail() : null;
        if ($order && ! $batch) {
            $batch = $this->inventory->batches($actor)->where('work_order_id', $order->id)->first();
        }
        $planning = Inventory::canPlan($actor);
        $term = trim($request->string('code')->value());
        $positions = $planning ? ReceivingLocation::where('tenant_id', $actor->tenant_id)->where('is_active', true)
            ->where('is_quarantine', false)
            ->whereHas('warehouse', fn ($q) => $q->where('is_active', true))->orderBy('code')->get(['id', 'code', 'name']) : [];

        return Inertia::render('production/Preassembly', [
            'order' => $order?->only(['id', 'order_no']), 'demands' => $order ? $this->demands($order, $request) : [],
            'batch' => $batch ? $this->batchDetail($batch, $request) : null,
            'batches' => $order || $batch || $term !== '' ? null : $this->inventory->batches($actor)->orderByDesc('id')->paginate(30)
                ->through(fn ($row) => $this->summary($row)),
            'trace' => $term !== '' ? $this->trace($term, $request) : null,
            'code' => $term, 'locations' => $positions, 'catalog' => $planning && ! $order && ! $batch && $term === '' ? $this->inventory->catalog($actor) : [],
            'canPlan' => $planning, 'canCreate' => $planning && $actor->can('create', WorkOrder::class),
            'canReceive' => Execution::can($actor, Execution::OPERATE), 'canInspect' => Execution::can($actor, Execution::QUALITY),
            'back' => $actor->hasRole('Admin') ? '/admin/work-orders' : ($actor->hasRole('Supervisor') ? '/supervisor/work-orders' : '/operator/queue'),
        ]);
    }

    public function create(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'request_id' => 'required|uuid', 'quantity' => 'required|integer|min:1|max:9999', 'location' => 'required|integer|min:1',
            'target_order' => 'nullable|integer|min:1', 'release' => 'required_with:target_order|nullable|integer|min:1',
            'step' => 'required_with:target_order|nullable|integer|min:1', 'feeder' => 'required_with:target_order|nullable|string|max:48',
            'option' => 'required_without:target_order|nullable|string|size:64',
        ]);
        $batch = $this->inventory->create($data, $request->user());

        return to_route('preassembly.index', ['batch' => $batch->id])->with('success', '已下达支线预装工单。');
    }

    public function receive(Request $request, int $batch): RedirectResponse
    {
        $data = $request->validate(['serial' => 'required|string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH]);
        $this->inventory->receive($batch, $data['serial'], $request->user());

        return back()->with('success', '已记录预装件交接。');
    }

    public function inspect(Request $request, int $batch): RedirectResponse
    {
        $data = $request->validate(['passed' => 'required|boolean', 'note' => 'required|string|max:1500']);
        $this->inventory->inspect($batch, (bool) $data['passed'], $data['note'], $request->user());

        return back()->with('success', '已登记预装批次检验。');
    }

    public function allocate(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'batch' => 'required|integer|min:1', 'request_id' => 'required|uuid', 'quantity' => 'required|integer|min:1|max:9999',
            'reason' => 'required|string|max:1500', 'from' => 'required_without:target_order|nullable|integer|min:1', 'target_order' => 'nullable|integer|min:1',
            'release' => 'required_with:target_order|nullable|integer|min:1', 'step' => 'required_with:target_order|nullable|integer|min:1',
            'feeder' => 'required_with:target_order|nullable|string|max:48',
        ]);
        $this->inventory->allocate($data['batch'], $data, $request->user());

        return back()->with('success', '已登记预装库存调配。');
    }

    public function detach(Request $request, int $binding): RedirectResponse
    {
        $data = $request->validate(['serial' => 'required|string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH, 'code' => 'required|string|max:32',
            'station' => 'required|integer|min:1', 'reason' => 'required|string|max:1000']);
        $actor = $request->user();
        Execution::authorize($actor, Execution::OPERATE);
        DB::transaction(function () use ($actor, $binding, $data) {
            $unit = Execution::unit($data['serial'], $actor);
            $this->inventory->detach($unit, $binding, $data['code'], $data['station'], $data['reason'], $actor);
        }, 3);

        return back()->with('success', '已登记拆下预装件，待质量判定。');
    }

    public function label(Request $request, string $code): \Illuminate\Http\Response
    {
        abort_unless(self::canView($request), 403);
        $trace = $this->trace($code, $request);
        abort_unless($trace && $trace['source'], 404);
        $svg = (new BarcodeGeneratorSVG)->getBarcode($trace['code'], BarcodeGeneratorSVG::TYPE_CODE_128, 2, 55);

        return response($svg, 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'private, no-store']);
    }

    private static function canView(Request $request): bool
    {
        $actor = $request->user();

        return Inventory::canPlan($actor) || Execution::can($actor, Execution::QUALITY) || Execution::can($actor, Execution::OPERATE);
    }

    private function summary(object $batch): array
    {
        $product = DB::table('product_revisions as r')->join('product_types as p', 'p.id', '=', 'r.product_type_id')
            ->where('r.id', $batch->product_revision_id)->first(['p.code as item', 'r.revision_code as revision']);
        $location = ReceivingLocation::whereKey($batch->location_id)->value('code');

        return [...(array) $batch, ...((array) $product), 'location' => $location,
            'received' => $this->inventory->physical($batch->id), 'available' => $this->inventory->available($batch)];
    }

    private function batchDetail(object $batch, Request $request): array
    {
        $summary = $this->summary($batch);
        $summary['parts'] = DB::table(Inventory::PARTS.' as p')->join('execution_cards as c', 'c.id', '=', 'p.source_card_id')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')->leftJoin(Inventory::BINDINGS.' as d', 'd.preassembly_part_id', '=', 'p.id')
            ->where('p.preassembly_batch_id', $batch->id)->orderBy('p.id')->paginate(50, ['p.code', 'u.psn', 'u.serial_no', 'p.recorded_at', 'd.bound_at', 'd.detached_at'], 'parts_page')
            ->withQueryString();
        $summary['reservations'] = $this->inventory->reservations($batch->id)->join('execution_releases as r', 'r.id', '=', Inventory::RESERVATIONS.'.release_id')
            ->join('work_orders as o', 'o.id', '=', 'r.work_order_id')->whereIn('o.id', $this->visibleOrders($request)->select('id'))
            ->get([Inventory::RESERVATIONS.'.*', 'o.order_no', 'o.id as order_id', 'r.version']);
        $summary['events'] = DB::table(Inventory::EVENTS.' as e')->join('users as u', 'u.id', '=', 'e.actor_id')
            ->where('e.preassembly_batch_id', $batch->id)->orderByDesc('e.id')
            ->paginate(25, ['e.*', 'u.name as actor'], 'events_page')->withQueryString();

        return $summary;
    }

    private function demands(WorkOrder $order, Request $request): array
    {
        return DB::table('execution_releases')->where('work_order_id', $order->id)->orderByDesc('version')->get()
            ->flatMap(function ($release) use ($order, $request) {
                return collect(json_decode($release->plan, true, 512, JSON_THROW_ON_ERROR)['steps'])->flatMap(function ($step) use ($order, $release, $request) {
                    return collect($step['traveler']['stock_feeders'] ?? [])->map(function ($feeder) use ($order, $release, $step, $request) {
                        $data = $this->inventory->target($order, $release->id, $step['number'], $feeder['key']);
                        $selected = $request->integer('release') === (int) $release->id && $request->integer('step') === (int) $step['number']
                            && $request->string('feeder')->value() === $feeder['key'];
                        $batches = $selected && Inventory::canPlan($request->user()) ? $this->inventory->batches($request->user())
                            ->where('product_revision_id', $feeder['product_revision_id'])->where('workstation_id', $feeder['station'])->where('status', 'released')
                            ->when($feeder['requires_quality'], fn ($q) => $q->whereNotNull('inspected_by'))->orderByDesc('id')->get()
                            ->map(fn ($batch) => $this->allocationChoices($batch, $request))->filter(fn ($batch) => $batch['available'] > 0 || $batch['reservations']->isNotEmpty())->values()
                            : [];

                        return [...$data, 'label' => $step['name'], 'step' => $step['number'], 'release' => $release->id,
                            'version' => $release->version, 'selected' => $selected, 'batches' => $batches];
                    });
                });
            })->values()->all();
    }

    private function allocationChoices(object $batch, Request $request): array
    {
        return [...$this->summary($batch), 'reservations' => $this->inventory->reservations($batch->id)
            ->join('execution_releases as r', 'r.id', '=', Inventory::RESERVATIONS.'.release_id')->join('work_orders as o', 'o.id', '=', 'r.work_order_id')
            ->whereIn('o.id', $this->visibleOrders($request)->select('id'))->where('remaining_qty', '>', 0)
            ->where(fn ($q) => $q->where('r.id', '!=', $request->integer('release'))->orWhere('step_no', '!=', $request->integer('step'))
                ->orWhere('feeder_key', '!=', $request->string('feeder')->value()))->get([Inventory::RESERVATIONS.'.id', 'remaining_qty', 'order_no'])];
    }

    private function trace(string $code, Request $request): ?array
    {
        if (! Inventory::isStockCode($code)) {
            return null;
        }
        $piece = DB::table(Inventory::PARTS.' as p')->join(Inventory::BATCHES.' as b', 'b.id', '=', 'p.preassembly_batch_id')
            ->leftJoin(Inventory::BINDINGS.' as d', 'd.preassembly_part_id', '=', 'p.id')
            ->where('p.code', Str::upper($code))->where('b.tenant_key', $request->user()->tenant_id ?? 0)
            ->first(['p.code', 'b.code as batch_code', 'b.id as batch_id', 'p.source_card_id', 'd.id as binding_id', 'd.card_id',
                'd.bound_at', 'd.step_no', 'd.feeder_key', 'd.detached_at', 'd.detach_reason']);
        if (! $piece) {
            return null;
        }
        $source = $this->traceCard($piece->source_card_id, $request);
        $destination = $piece->card_id ? $this->traceCard($piece->card_id, $request) : null;
        if (! $source && ! $destination) {
            return null;
        }
        $decision = $piece->detached_at ? DB::table('execution_component_recoveries')->where('preassembly_binding_id', $piece->binding_id)->value('decision') : null;

        return ['code' => $piece->code, 'batch' => $piece->batch_code, 'batch_id' => $source ? $piece->batch_id : null,
            'source' => $source, 'destination' => $destination, 'bound' => (bool) $piece->card_id, 'bound_at' => $piece->bound_at,
            'step' => $piece->step_no, 'feeder' => $piece->feeder_key, 'detached_at' => $piece->detached_at, 'decision' => $decision];
    }

    private function traceCard(int $card, Request $request): ?array
    {
        $row = DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')->join('work_orders as o', 'o.id', '=', 'c.work_order_id')
            ->where('c.id', $card)->whereIn('o.id', $this->visibleOrders($request)->select('id'))->first(['u.id', 'u.psn', 'u.serial_no', 'o.id as order_id', 'o.order_no']);

        return $row ? [...(array) $row, 'url' => route('operator.work-order.traveler', ['workOrder' => $row->order_id, 'unit' => $row->id], false)] : null;
    }

    private function visibleOrders(Request $request)
    {
        return WorkOrder::where('tenant_id', $request->user()->tenant_id)->forUser($request->user());
    }
}
