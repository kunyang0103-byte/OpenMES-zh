<?php

namespace App\Http\Controllers\Api\Mes\Engineering;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Engineering\CapabilityRequest;
use App\Http\Requests\Api\Mes\Engineering\EmptyRequest;
use App\Http\Requests\Api\Mes\Engineering\EngineeringEndpoint as Api;
use App\Http\Requests\Api\Mes\Engineering\LineRequest;
use App\Http\Requests\Api\Mes\Engineering\ListRequest;
use App\Http\Requests\Api\Mes\Engineering\WorkstationRequest;
use App\Models\ExecutionMaterialVoucher;
use App\Models\Line;
use App\Models\LinesideBalance;
use App\Models\StationTerminal;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\Execution;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\StationCrafts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LineWorkstationController extends Controller
{
    public function index(ListRequest $request): JsonResponse
    {
        $actor = $request->user();
        $query = Line::where('tenant_id', $actor->tenant_id)->orderBy('code')->orderBy('id')
            ->with($this->lineRelations($actor));
        $page = $request->paginate($request->filter($query));
        $stations = $page->getCollection()->flatMap(fn (Line $line) => $line->workstations);
        $data = $this->stationData($actor, $stations);

        return Api::page($page, fn (Line $line) => $this->line($line, $data));
    }

    public function show(Request $request, Line $line): JsonResponse
    {
        return $this->lineResponse($request, $line);
    }

    public function warehouses(Request $request): JsonResponse
    {
        $warehouses = Warehouse::where('tenant_id', $request->user()->tenant_id)
            ->active()
            ->forMaterials()
            ->orderBy('code')
            ->orderBy('id')
            ->get(['id', 'code', 'name', 'kind', 'is_default', 'is_active']);

        return Api::ok($warehouses);
    }

    public function store(LineRequest $request): JsonResponse
    {
        $line = Line::create([...$request->validated(), 'tenant_id' => $request->user()->tenant_id]);

        return $this->lineResponse($request, $line->refresh(), 201);
    }

    public function update(LineRequest $request, Line $line): JsonResponse
    {
        $line->update($request->validated());

        return $this->lineResponse($request, $line);
    }

    public function destroy(EmptyRequest $request, Line $line): JsonResponse
    {
        return DB::transaction(function () use ($request, $line) {
            $line = $this->lockLine($request, $line);
            $tenant = $request->user()->tenant_id;
            $stationIds = $line->workstations()->pluck('id')->all();
            $this->assertUnbound($tenant, $stationIds, $line->id);
            $warehouses = DB::table('lineside_warehouses as w')->where('w.tenant_id', $tenant)
                ->where(fn ($q) => $q->where('w.line_id', $line->id)->orWhereIn('w.id',
                    DB::table('lineside_warehouse_lines')->where('line_id', $line->id)->select('lineside_warehouse_id')))
                ->select('w.id');
            if (LinesideBalance::where('tenant_id', $tenant)->whereIn('lineside_warehouse_id', $warehouses)
                ->where('on_hand_qty', '!=', 0)->exists()) {
                throw ValidationException::withMessages(['line' => '该产线仍有线边库存，请先结清库存。']);
            }
            if (ExecutionMaterialVoucher::where('tenant_id', $tenant)
                ->where(fn ($q) => $q->where('line_id', $line->id)->orWhereHas('workOrder', fn ($order) => $order->where('line_id', $line->id)))
                ->whereNotIn('status', [ExecutionMaterialVoucher::CLOSED, ExecutionMaterialVoucher::CANCELLED])->exists()) {
                throw ValidationException::withMessages(['line' => '该产线存在未结发料单，无法删除。']);
            }
            if ($line->workOrders()->exists() || $line->workstations()->whereHas('templateSteps')->exists()) {
                return Api::error(409, 'STATE_CONFLICT', 'This line has work orders or template steps. Deactivate it to preserve its history.');
            }
            $line->delete();

            return Api::ok(['id' => $line->id, 'deleted' => true]);
        });
    }

    public function toggle(EmptyRequest $request, Line $line): JsonResponse
    {
        return DB::transaction(function () use ($request, $line) {
            $line = $this->lockLine($request, $line);
            $line->update(['is_active' => ! $line->is_active]);

            return $this->lineResponse($request, $line);
        });
    }

    public function syncProducts(LineRequest $request, Line $line): JsonResponse
    {
        return DB::transaction(function () use ($request, $line) {
            $line = $this->lockLine($request, $line);
            $line->productTypes()->sync($request->validated('product_type_ids'));

            return $this->lineResponse($request, $line);
        });
    }

    public function stationIndex(ListRequest $request): JsonResponse
    {
        $actor = $request->user();
        $query = $this->stations($actor)->with('executionCapabilities', 'workstationType')->orderBy('code')->orderBy('id')
            ->when($request->filled('line_id'), fn ($rows) => $rows->where('line_id', $request->validated('line_id')))
            ->when($request->filled('capability_id'), function ($rows) use ($request) {
                $id = $request->validated('capability_id');
                $rows->where(fn ($stations) => $stations->whereHas('workstationType', fn ($types) => $types->whereKey($id))
                    ->orWhereHas('executionCapabilities', fn ($types) => $types->whereKey($id)));
            });
        $page = $request->paginate($request->filter($query));
        $data = $this->stationData($actor, $page->getCollection());

        return Api::page($page, fn (Workstation $station) => $this->station($station, $data));
    }

    public function stationShow(Request $request, Workstation $workstation): JsonResponse
    {
        return $this->stationResponse($request, $workstation);
    }

    public function stationStore(WorkstationRequest $request, ?Line $line = null): JsonResponse
    {
        return DB::transaction(function () use ($request, $line) {
            $line = Line::where('tenant_id', $request->user()->tenant_id)->active()
                ->lockForUpdate()->findOrFail($line?->id ?? $request->validated('line_id'));
            $data = $request->safe()->except(['line_id', 'execution_capability_ids', 'craft_bindings']);
            $station = $line->workstations()->create($data);
            $station->executionCapabilities()->sync($request->validated('execution_capability_ids', []));

            return $this->stationResponse($request, $station->refresh(), 201);
        });
    }

    public function stationUpdate(WorkstationRequest $request, Workstation $workstation): JsonResponse
    {
        return DB::transaction(function () use ($request, $workstation) {
            $actor = $request->user();
            $station = $this->stations($actor)->lockForUpdate()->findOrFail($workstation->id);
            $data = $request->safe()->except(['execution_capability_ids', 'craft_bindings']);
            if (isset($data['execution_capacity']) && $data['execution_capacity'] < $station->execution_capacity
                && $data['execution_capacity'] < app(StationAssignments::class)->occupied($station->id, true)) {
                throw ValidationException::withMessages(['execution_capacity' => 'Capacity cannot be below the current workstation occupancy.']);
            }
            $station->update($data);
            if ($request->has('execution_capability_ids')) {
                $station->executionCapabilities()->sync($request->validated('execution_capability_ids'));
            }
            foreach ($request->validated('craft_bindings', []) as $binding) {
                StationCrafts::replace($actor, $binding['qualification_id'], $binding['craft_ids']);
            }

            return $this->stationResponse($request, $station);
        });
    }

    public function stationDestroy(EmptyRequest $request, Workstation $workstation): JsonResponse
    {
        return DB::transaction(function () use ($request, $workstation) {
            $station = $this->stations($request->user())->lockForUpdate()->findOrFail($workstation->id);
            $this->assertUnbound($request->user()->tenant_id, [$station->id]);
            if ($station->templateSteps()->exists() || app(StationAssignments::class)->occupied($station->id, true) > 0) {
                return Api::error(409, 'STATE_CONFLICT', 'This workstation has template steps or active work. Deactivate it to preserve its history.');
            }
            $station->delete();

            return Api::ok(['id' => $station->id, 'deleted' => true]);
        });
    }

    private function assertUnbound(?int $tenant, array $stations, ?int $line = null): void
    {
        $field = $line === null ? 'workstation' : 'line';
        if (StationTerminal::where('tenant_id', $tenant)
            ->whereIntegerInRaw('workstation_id', $stations)
            ->whereNotNull('token_hash')
            ->where('bound_at', '>', now()->subDays(StationBadgeAccess::BINDING_DAYS))
            ->exists()) {
            throw ValidationException::withMessages([$field => '工位仍绑定终端，请先解绑终端。']);
        }
        if (RouteDesignService::referencesStations($tenant, $stations, $line)) {
            throw ValidationException::withMessages([$field => '已发布工艺或工艺草稿仍在使用该设备位置，请改为停用。']);
        }
    }

    public function stationToggle(EmptyRequest $request, Workstation $workstation): JsonResponse
    {
        return DB::transaction(function () use ($request, $workstation) {
            $station = $this->stations($request->user())->lockForUpdate()->findOrFail($workstation->id);
            $station->update(['is_active' => ! $station->is_active]);

            return $this->stationResponse($request, $station);
        });
    }

    public function capabilityIndex(ListRequest $request): JsonResponse
    {
        $query = WorkstationType::availableTo($request->user()->tenant_id)->orderBy('code')->orderBy('id');

        return Api::page($request->paginate($request->filter($query)), self::capability(...));
    }

    public function capabilityStore(CapabilityRequest $request): JsonResponse
    {
        $capability = new WorkstationType($request->validated());
        $capability->tenant_key = $request->user()->tenant_id ?? 0;
        $capability->save();

        return Api::ok(self::capability($capability->refresh()), 201);
    }

    public function capabilityUpdate(CapabilityRequest $request, WorkstationType $capability): JsonResponse
    {
        $this->authorizeCapability($request, $capability);
        $capability->update($request->validated());

        return Api::ok(self::capability($capability));
    }

    public function capabilityToggle(EmptyRequest $request, WorkstationType $capability): JsonResponse
    {
        $this->authorizeCapability($request, $capability);

        return DB::transaction(function () use ($request, $capability) {
            $capability = WorkstationType::where('tenant_key', $request->user()->tenant_id ?? 0)->lockForUpdate()->findOrFail($capability->id);
            $capability->update(['is_active' => ! $capability->is_active]);

            return Api::ok(self::capability($capability));
        });
    }

    public function crafts(Request $request): JsonResponse
    {
        return Api::ok(StationCrafts::options($request->user()));
    }

    private function lockLine(Request $request, Line $line): Line
    {
        return Line::where('tenant_id', $request->user()->tenant_id)->lockForUpdate()->findOrFail($line->id);
    }

    private function stations(User $actor): Builder
    {
        return Workstation::whereHas('line', fn ($lines) => $lines->where('tenant_id', $actor->tenant_id));
    }

    private function authorizeCapability(Request $request, WorkstationType $capability): void
    {
        abort_unless($capability->tenant_key === ($request->user()->tenant_id ?? 0)
            && $request->user()->can('editCapability', $capability), 403);
    }

    private function lineRelations(User $actor): array
    {
        return [
            'warehouse' => fn ($rows) => $rows->withTrashed()->where('warehouses.tenant_id', $actor->tenant_id)->select('id', 'code', 'name', 'kind', 'is_active', 'deleted_at'),
            'workstations' => fn ($rows) => $rows->orderBy('code')->orderBy('id')->with('executionCapabilities', 'workstationType'),
            'productTypes' => fn ($rows) => $rows->where('product_types.tenant_id', $actor->tenant_id)->orderBy('product_types.code')->orderBy('product_types.id'),
        ];
    }

    private function lineResponse(Request $request, Line $line, int $status = 200): JsonResponse
    {
        $actor = $request->user();
        $line->load($this->lineRelations($actor));

        return Api::ok($this->line($line, $this->stationData($actor, $line->workstations)), $status);
    }

    private function stationResponse(Request $request, Workstation $station, int $status = 200): JsonResponse
    {
        $station->load('executionCapabilities', 'workstationType');

        return Api::ok($this->station($station, $this->stationData($request->user(), collect([$station]))), $status);
    }

    private function stationData(User $actor, Collection $stations): array
    {
        $ids = $stations->pluck('id');
        $terminals = DB::table('station_terminals')->where('tenant_id', $actor->tenant_id)->whereIn('workstation_id', $ids)
            ->whereNotNull('token_hash')->where('bound_at', '>', now()->subDays(StationBadgeAccess::BINDING_DAYS))
            ->orderBy('id')->get(['workstation_id', 'bound_at'])->groupBy('workstation_id');
        $qualifications = DB::table('execution_qualifications')->whereIn('workstation_id', $ids)
            ->whereIn('user_id', User::where('tenant_id', $actor->tenant_id)->select('id'))
            ->orderBy('id')->get(['id', 'workstation_id', 'user_id']);

        return [
            'terminals' => $terminals,
            'qualifications' => $qualifications->groupBy('workstation_id'),
            'operators' => Execution::can($actor, Execution::SUPERVISE)
                ? User::where('tenant_id', $actor->tenant_id)->whereIn('id', $qualifications->pluck('user_id'))->pluck('name', 'id')
                : collect(),
            'crafts' => StationCrafts::assigned($actor, $qualifications->pluck('id')),
        ];
    }

    private function line(Line $line, array $data): array
    {
        $stations = $line->workstations->map(fn (Workstation $station) => $this->station($station, $data));

        return $line->only('id', 'code', 'name', 'description', 'warehouse_id', 'is_active', 'planning_efficiency_pct') + [
            'warehouse' => $line->warehouse
                ? $line->warehouse->only('id', 'code', 'name', 'kind', 'is_active') + ['deleted_at' => $line->warehouse->deleted_at?->toISOString()]
                : null,
            'workstations' => $stations,
            'capability_ids' => $stations->pluck('capability_ids')->flatten()->unique()->sort()->values(),
            'capabilities' => $stations->flatMap(fn ($station) => $station['capabilities'])->unique('id')->sortBy('id')->values(),
            'product_types' => $line->productTypes->map(fn ($product) => $product->only('id', 'code', 'name', 'is_active')),
            'product_type_ids' => $line->productTypes->modelKeys(),
        ];
    }

    private function station(Workstation $station, array $data): array
    {
        $terminals = $data['terminals']->get($station->id, collect());
        $terminal = $terminals->first();
        $capabilities = $station->executionCapabilities->sortBy('id')->values();
        $primary = $station->workstationType;
        $available = $primary ? $capabilities->toBase()->prepend($primary)->unique('id')->values() : $capabilities;

        return $station->only('id', 'line_id', 'code', 'name', 'is_active', 'execution_capacity') + [
            'workstation_type_id' => $primary?->id,
            'execution_capability_ids' => $capabilities->modelKeys(),
            'capability_ids' => $available->pluck('id'),
            'capabilities' => $available->map(self::capability(...)),
            'terminal_paired' => $terminal !== null,
            'terminal_count' => $terminals->count(),
            'terminal' => ['paired' => $terminal !== null, 'bound_at' => $terminal?->bound_at, 'count' => $terminals->count()],
            'craft_bindings' => $data['qualifications']->get($station->id, collect())->map(fn ($qualification) => [
                'qualification_id' => $qualification->id,
                'user_name' => $data['operators']->get($qualification->user_id),
                'craft_ids' => $data['crafts']->get($qualification->id, collect())->pluck('id'),
            ]),
        ];
    }

    public static function capability(WorkstationType $type): array
    {
        return $type->only('id', 'code', 'name', 'description', 'is_active') + [
            'scope' => $type->tenant_key === null ? 'system' : 'tenant',
        ];
    }
}
