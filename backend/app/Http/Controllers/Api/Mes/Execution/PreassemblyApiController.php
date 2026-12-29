<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Http\Controllers\Web\PreassemblyController;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionRequest;
use App\Models\ReceivingLocation;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\PreassemblyInventory as Inventory;
use App\Services\Execution\SemiFinishedWorkbench;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class PreassemblyApiController
{
    public function __construct(private Inventory $inventory) {}

    private function guard(User $actor): void
    {
        abort_unless(Inventory::canPlan($actor) || Execution::can($actor, Execution::OPERATE) || Execution::can($actor, Execution::QUALITY), 403);
    }

    public function semiFinished(ExecutionRequest $request, SemiFinishedWorkbench $workbench)
    {
        $actor = $request->user();
        $this->guard($actor);

        return ExecutionJson::success($workbench->forUser($actor, $request->validated(), $request->perPage()));
    }

    public function index(ExecutionRequest $request)
    {
        $actor = $request->user();
        $this->guard($actor);
        $data = $request->validated();
        if (isset($data['batch'])) {
            return $this->show($request, $data['batch']);
        }
        $query = $this->inventory->batches($actor)
            ->when($data['work_order'] ?? null, fn ($q, $id) => $q->where('work_order_id', $id))
            ->when($data['revision_id'] ?? null, fn ($q, $id) => $q->where('product_revision_id', $id))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when(filled($data['q'] ?? null), function ($query) use ($actor, $data, $request) {
                $term = '%'.$data['q'].'%';
                $query->where(function ($match) use ($actor, $term, $data, $request) {
                    $match->whereLike('code', $term);
                    if ($request->query('tab') === 'parts') {
                        $match->orWhereIn('id', DB::table(Inventory::PARTS.' as p')
                            ->join('execution_cards as c', 'c.id', '=', 'p.source_card_id')
                            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
                            ->where('u.tenant_id', $actor->tenant_id)
                            ->where(fn ($q) => $q->whereLike('p.code', $term)->orWhereLike('u.serial_no', $term)->orWhereLike('u.psn', $term))
                            ->select('p.preassembly_batch_id'));
                    } elseif ($request->query('tab') === 'allocations') {
                        $match->orWhereIn('id', $this->visibleReservations($actor)
                            ->where(fn ($q) => $q->whereLike('feeder_key', $term)->orWhereLike('target.order_no', $term)
                                ->when(ctype_digit($data['q']) && strlen($data['q']) <= 16, fn ($q) => $q->orWhere('release_id', (int) $data['q'])))
                            ->select('preassembly_batch_id'));
                    }
                });
            });

        return ExecutionJson::page($query->latest('id')->paginate($request->perPage())->through($this->batchData(...)));
    }

    public function show(Request $request, int $batch)
    {
        $actor = $request->user();
        $this->guard($actor);
        $row = $this->inventory->batches($actor)->where('id', $batch)->firstOrFail();
        $targets = WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor)->select('id', 'line_id', 'order_no');
        $parts = DB::table(Inventory::PARTS.' as p')->join('execution_cards as c', 'c.id', '=', 'p.source_card_id')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->leftJoin(Inventory::BINDINGS.' as b', 'b.preassembly_part_id', '=', 'p.id')
            ->leftJoin('execution_cards as installed', 'installed.id', '=', 'b.card_id')
            ->leftJoinSub($targets, 'target', 'target.id', '=', 'installed.work_order_id')
            ->leftJoin('serial_units as host', fn ($join) => $join->on('host.id', '=', 'installed.serial_unit_id')
                ->on('host.work_order_id', '=', 'target.id')->where('host.tenant_id', $actor->tenant_id))
            ->where('u.tenant_id', $actor->tenant_id)->where('p.preassembly_batch_id', $batch)->orderBy('p.id')
            ->get(['p.id', 'p.code', 'p.recorded_at', 'b.bound_at', 'b.detached_at', 'u.id as unit_id', 'u.psn', 'u.serial_no',
                'target.line_id as target_line_id', 'target.id as order_id', 'target.order_no',
                'b.id as binding_id', 'b.step_no', 'b.workstation_id', 'host.id as host_id', 'host.serial_no as host_sn', 'host.psn as host_psn'])
            ->map(fn (object $part) => [
                ...Arr::only($this->partData($part), ['id', 'code', 'recorded_at', 'bound_at', 'detached_at',
                    'unit_id', 'psn', 'serial_no', 'target_line_id', 'label_url']),
                'binding' => $part->host_id && ! $part->detached_at ? [
                    'id' => $part->binding_id, 'step_no' => $part->step_no, 'workstation_id' => $part->workstation_id,
                    'order_id' => $part->order_id, 'order_no' => $part->order_no, 'serial_unit_id' => $part->host_id,
                    'serial_no' => $part->host_sn, 'psn' => $part->host_psn,
                ] : null,
            ]);
        $lines = $parts->whereNull('detached_at')->pluck('target_line_id')->filter()->unique();
        $stations = $lines->isEmpty() || ! Execution::can($actor, Execution::OPERATE) ? [] : Workstation::active()
            ->whereIn('line_id', $lines)->whereHas('line', fn ($q) => $q->where('tenant_id', $actor->tenant_id)->where('is_active', true))
            ->orderBy('code')->get(['id', 'line_id', 'code', 'name']);

        return ExecutionJson::success([...$this->batchData($row), 'parts' => $parts, 'workstations' => $stations,
            'reservations' => $this->reservations($batch, $actor)]);
    }

    public function catalog(ExecutionRequest $request)
    {
        $actor = $request->user();
        abort_unless(Inventory::canPlan($actor), 403);
        $id = $request->validated('target_order');
        $order = $id ? Execution::order($id, $actor, lock: false) : null;
        $demands = [];
        if ($order?->execution_release_id) {
            foreach (Execution::plan($order->execution_release_id)['steps'] as $step) {
                foreach ($step['traveler']['stock_feeders'] ?? [] as $feeder) {
                    $demands[] = [...$feeder, 'target_order' => $order->id, 'release' => $order->execution_release_id, 'step' => $step['number']];
                }
            }
        }

        return ExecutionJson::success(['options' => $this->inventory->catalog($actor), 'demands' => $demands,
            'locations' => ReceivingLocation::where('tenant_id', $actor->tenant_id)->where('is_active', true)
                ->where('is_quarantine', false)
                ->whereHas('warehouse', fn ($q) => $q->where('tenant_id', $actor->tenant_id)->where('is_active', true))
                ->orderBy('code')->get(['id', 'code', 'name'])]);
    }

    public function create(ExecutionRequest $request)
    {
        $actor = $request->user();
        $data = $request->validated();
        $row = $this->inventory->create($data, $actor);

        return ExecutionJson::success($this->batchData($row), 201);
    }

    public function updateBatch(ExecutionRequest $request, int $batch)
    {
        $actor = $request->user();
        $data = $request->validated();
        if ($request->command() === 'batch-receive') {
            $this->inventory->receive($batch, $data['serial'], $actor);
            $unit = Execution::lookup($data['serial'], $actor);
            $card = Execution::card($unit);
            $part = DB::table(Inventory::PARTS)->where('preassembly_batch_id', $batch)->where('source_card_id', $card->id)->firstOrFail();
            $row = $this->inventory->batches($actor)->where('id', $batch)->firstOrFail();

            return ExecutionJson::success(['batch' => $this->batchData($row), 'part' => $this->partData($part)]);
        }
        $this->inventory->inspect($batch, (bool) $data['passed'], $data['note'], $actor);

        return ExecutionJson::success($this->batchData($this->inventory->batches($actor)->where('id', $batch)->firstOrFail()));
    }

    public function allocate(ExecutionRequest $request)
    {
        $data = $request->validated();
        $actor = $request->user();
        $this->inventory->allocate($data['batch'], $data, $actor);

        return ExecutionJson::success([
            'batch' => $this->batchData($this->inventory->batches($actor)->where('id', $data['batch'])->firstOrFail()),
            'reservations' => $this->reservations($data['batch'], $actor),
        ]);
    }

    public function detach(ExecutionRequest $request, int $binding)
    {
        $data = $request->validated();
        $actor = $request->user();

        return DB::transaction(function () use ($binding, $data, $actor) {
            $unit = Execution::unit($data['serial'], $actor);
            $this->inventory->detach($unit, $binding, $data['code'], $data['station'], $data['reason'], $actor);
            $part = $this->inventory->unitBindings(Execution::card($unit)->id)->firstWhere('id', $binding);

            return ExecutionJson::success(['binding_id' => $binding, 'detached_at' => $part->detached_at, 'part' => $this->partData($part)]);
        }, 3);
    }

    public function label(Request $request, string $code)
    {
        return app(PreassemblyController::class)->label($request, $code);
    }

    public function disposition(ExecutionRequest $request, int $binding)
    {
        return ExecutionJson::success($this->inventory->decideRemoval($request, $binding, $request->validated(),
            $request->user(), $request->command() === 'preassembly-disposition-prepare'));
    }

    private function batchData(object $row): array
    {
        $revision = DB::table('product_revisions as r')->join('product_types as p', 'p.id', '=', 'r.product_type_id')
            ->leftJoin('receiving_locations as l', fn ($join) => $join->where('l.id', $row->location_id)
                ->where('l.tenant_id', $row->tenant_key ?: null))
            ->where('r.id', $row->product_revision_id)->first(['p.code as item', 'r.revision_code as revision', 'l.code as location_code']);

        return [...(array) $row, ...((array) $revision), 'revision_id' => $row->product_revision_id, 'location' => $row->location_id,
            'quantity' => $row->planned_qty, 'received' => $this->inventory->physical($row->id), 'available' => $this->inventory->available($row)];
    }

    private function partData(object $row): array
    {
        return [...(array) $row, 'label_url' => route('mes-execution.preassembly-label', ['code' => $row->code], false)];
    }

    private function visibleReservations(User $actor)
    {
        $orders = WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor)->select('id', 'order_no');

        return $this->inventory->reservations()->join('execution_releases as r', 'r.id', '=', 'release_id')
            ->joinSub($orders, 'target', 'target.id', '=', 'r.work_order_id');
    }

    private function reservations(int $batch, User $actor)
    {
        $rows = $this->visibleReservations($actor)->where('preassembly_batch_id', $batch)
            ->orderBy(Inventory::RESERVATIONS.'.id')->get([Inventory::RESERVATIONS.'.*', 'target.order_no as target_order_no']);
        if ($rows->isEmpty()) {
            return $rows;
        }

        // Read each visible frozen plan once, even when several slots use the same release.
        $plans = DB::table('execution_releases')->whereIn('id', $rows->pluck('release_id')->unique())->pluck('plan', 'id');
        $labels = [];
        foreach ($plans as $releaseId => $plan) {
            $frozen = json_decode($plan, true, 512, JSON_THROW_ON_ERROR);
            foreach ($frozen['steps'] ?? [] as $step) {
                foreach ($step['traveler']['stock_feeders'] ?? [] as $feeder) {
                    $labels[$releaseId][$step['number']][$feeder['key']] = $feeder['label'] ?? null;
                }
            }
        }

        return $rows->each(function ($row) use ($labels) {
            $row->feeder_label = $labels[$row->release_id][$row->step_no][$row->feeder_key] ?? null;
        });
    }
}
