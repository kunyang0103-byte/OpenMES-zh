<?php

namespace App\Http\Controllers\Api\Mes\Engineering;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Engineering\ActionRequest;
use App\Http\Requests\Api\Mes\Engineering\EngineeringEndpoint as Api;
use App\Http\Requests\Api\Mes\Engineering\ListRequest;
use App\Http\Requests\Api\Mes\Engineering\OperationRequest;
use App\Models\ProcessSegment;
use App\Models\ProductRevision;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Execution\InspectionDefinition;
use App\Services\Execution\InspectionSampleTemplates;
use App\Services\Execution\StandardActions;
use App\Services\Execution\StationCrafts;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StandardActionController extends Controller
{
    public function __construct(private StandardActions $actions) {}

    public function index(ListRequest $request): JsonResponse
    {
        $versions = $this->actions->versions($request->user(), selectable: true)
            ->when($request->filled('segment_id'), fn ($rows) => $rows->where('segment_id', (int) $request->validated('segment_id')))
            ->when($request->filled('kind'), fn ($rows) => $rows->where('kind', $request->validated('kind')))
            ->when($request->filled('q'), function ($rows) use ($request) {
                $query = mb_strtolower($request->validated('q'));

                return $rows->filter(fn ($row) => str_contains(mb_strtolower($row['name']), $query)
                    || str_contains(mb_strtolower($row['code']), $query));
            });
        $page = $request->integer('page', 1);
        $perPage = $request->integer('per_page', 25);
        $paginator = new LengthAwarePaginator($versions->forPage($page, $perPage)->values(), $versions->count(), $perPage, $page);

        return Api::ok($paginator->items(), extra: [
            'meta' => Api::pagination($paginator) + ['executors' => StandardActions::EXECUTORS],
        ]);
    }

    public function store(ActionRequest $request, ?ProcessSegment $segment = null): JsonResponse
    {
        abort_if($segment && ! $segment->is_active, 404);
        $actor = $request->user();
        $id = $this->actions->add($actor, $request->validated(), $segment?->id);

        return Api::ok($this->actions->versions($actor)->firstWhere('id', $id), 201);
    }

    public function operationIndex(ListRequest $request): JsonResponse
    {
        $query = self::operations($request->user())
            ->when($request->filled('q'), fn ($rows) => $rows->whereLike('name', '%'.$request->validated('q').'%'));
        $page = $query->paginate($request->integer('per_page', 25), page: $request->integer('page', 1));

        return Api::page($page, self::operation(...));
    }

    public function operationStore(OperationRequest $request, ?ProductRevision $revision = null): JsonResponse
    {
        $actor = $request->user();
        if ($revision?->process_template_id !== null) {
            $template = $revision->processTemplate;
            abort_unless($template && $template->tenant_id === $actor->tenant_id && $template->product_type_id === $revision->product_type_id, 404);
        }
        $data = $request->validated();
        $step = $data['step'];
        if (isset($step['craft_id'])) {
            StationCrafts::definition($actor, $step['craft_id']);
        }
        $actions = $step['actions'] ?? [];
        $available = $this->actions->versions($actor, selectable: true)->keyBy('id');
        if ($actions === [] || collect($actions)->contains(fn ($action) => ! $available->has($action['action_version_id'] ?? 0))) {
            throw ValidationException::withMessages(['step.actions' => 'Select a valid standard action version for each action.']);
        }

        unset($step['sop_media_ids'], $step['failure_routing'], $step['quality_disposition']);
        $step['depends_on'] = [];
        $step['station_id'] = null;
        $local = array_column($actions, 'id');
        foreach ($actions as &$action) {
            $action['depends_on'] = array_values(array_intersect($action['depends_on'] ?? [], $local));
        }
        unset($action);
        $step['actions'] = $actions;

        $id = DB::table('execution_operation_templates')->insertGetId([
            'tenant_id' => $actor->tenant_id, 'name' => $data['name'], 'definition' => Execution::json($step),
            'created_by' => $actor->id, 'created_at' => now(),
        ]);

        return Api::ok(self::operation(self::operations($actor)->find($id)), 201);
    }

    public function operationDestroy(Request $request, int $operationTemplate): JsonResponse
    {
        $actor = $request->user();
        $deleted = DB::table('execution_operation_templates')
            ->where('tenant_id', $actor->tenant_id)
            ->where('id', $operationTemplate)
            ->delete();
        abort_unless($deleted > 0, 404);

        return Api::ok(['id' => $operationTemplate, 'deleted' => true]);
    }

    public function inspectionPresets(Request $request): JsonResponse
    {
        return Api::ok(self::presets());
    }

    public static function presets(): array
    {
        $presets = [];
        foreach (InspectionSampleTemplates::all() as $id => $sheet) {
            $presets[] = ['id' => $id, 'kind' => InspectionDefinition::KIND, 'name' => $sheet['title'], 'parameters' => $sheet];
        }

        return $presets;
    }

    public static function operations(User $actor): Builder
    {
        return DB::table('execution_operation_templates')->where('tenant_id', $actor->tenant_id)
            ->orderBy('name')->orderBy('id');
    }

    public static function operation(object $row): array
    {
        $step = json_decode($row->definition, true, 512, JSON_THROW_ON_ERROR);
        unset($step['sop_media_ids'], $step['failure_routing'], $step['quality_disposition']);

        return ['id' => (int) $row->id, 'name' => $row->name, 'step' => $step];
    }
}
