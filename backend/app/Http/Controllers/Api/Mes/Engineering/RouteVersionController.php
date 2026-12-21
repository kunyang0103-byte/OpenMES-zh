<?php

namespace App\Http\Controllers\Api\Mes\Engineering;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Engineering\ApplyBlueprintRequest;
use App\Http\Requests\Api\Mes\Engineering\EngineeringEndpoint as Api;
use App\Http\Requests\Api\Mes\Engineering\ListRequest;
use App\Http\Requests\Api\Mes\Engineering\RouteRequest;
use App\Models\BomItem;
use App\Models\Line;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\User;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\Execution;
use App\Services\Execution\RouteBlueprintLibrary;
use App\Services\Execution\RouteCompiler;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\RouteGraph;
use App\Services\Execution\StandardActions;
use App\Services\Execution\StationCrafts;
use App\Services\Material\ManufacturedMaterialService;
use App\Services\Material\TemplateBomSyncService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RouteVersionController extends Controller
{
    public function __construct(private RouteDesignService $designs, private StandardActions $actions) {}

    public function index(ListRequest $request): JsonResponse
    {
        $actor = $request->user();
        $rows = ProductRevision::selectable()->with(['productType', 'processTemplate'])
            ->whereHas('productType', fn ($products) => $products->where('tenant_id', $actor->tenant_id))
            ->whereHas('processTemplate', fn ($templates) => $templates->where('tenant_id', $actor->tenant_id)
                ->whereColumn('process_templates.product_type_id', 'product_revisions.product_type_id'))
            ->when($request->filled('q'), function ($revisions) use ($request) {
                $q = '%'.$request->validated('q').'%';
                $revisions->where(fn ($rows) => $rows->whereLike('revision_code', $q)->orWhereHas('productType',
                    fn ($products) => $products->whereLike('code', $q)->orWhereLike('name', $q)));
            })->orderBy('product_type_id')->orderBy('revision_code')->orderBy('id');
        if ($request->validated('quality_review_status') === 'pending') {
            // Eligibility depends on compilation and the previous signed fingerprint.
            // Inspect only drafts, in bounded batches, before counting/paginating.
            $page = $request->integer('page', 1);
            $perPage = $request->integer('per_page', 25);
            $offset = ($page - 1) * $perPage;
            $items = [];
            $total = 0;
            $rows->whereExists(fn ($query) => $query->from('execution_route_versions')
                ->whereColumn('product_revision_id', 'product_revisions.id')->where('version', 0))
                ->chunk(100, function (Collection $batch) use ($actor, $offset, $perPage, &$items, &$total) {
                    foreach ($this->routeRows($batch, $actor) as $row) {
                        if ($row['quality_review_status'] !== 'pending') {
                            continue;
                        }
                        if ($total >= $offset && count($items) < $perPage) {
                            $items[] = $row;
                        }
                        $total++;
                    }
                });

            return Api::page(new LengthAwarePaginator($items, $total, $perPage, $page));
        }

        $page = $request->paginate($rows);
        $page->setCollection($this->routeRows($page->getCollection(), $actor));

        return Api::page($page);
    }

    private function routeRows(Collection $revisions, User $actor): \Illuminate\Support\Collection
    {
        $versions = DB::table('execution_route_versions')->whereIn('product_revision_id', $revisions->modelKeys())
            ->latest('version')->get()->groupBy('product_revision_id');
        $authors = User::withTrashed()->where('tenant_id', $actor->tenant_id)
            ->whereKey($versions->flatten(1)->where('version', 0)->pluck('edited_by')->filter()->unique()->values()->all())
            ->pluck('name', 'id');

        return $revisions->map(function (ProductRevision $revision) use ($actor, $versions, $authors) {
            $rows = $versions->get($revision->id, collect());
            $latest = $rows->first(fn ($row) => $row->version > 0);
            $draft = $rows->firstWhere('version', 0);
            $inspection = $draft ? $this->inspect($revision, $draft, $actor) : null;

            return $revision->only('id', 'product_type_id', 'process_template_id', 'revision_code', 'lifecycle_status') + [
                'product' => $revision->productType->only('id', 'code', 'name', 'is_active'),
                'template' => $revision->processTemplate->only('id', 'name', 'version', 'is_active'),
                'published' => $latest ? $this->version($latest) : null,
                'has_draft' => $draft !== null,
                'draft_author_name' => $authors->get($draft?->edited_by),
                'quality_review_status' => match (true) {
                    $inspection === null => ($latest?->quality_by ? 'reviewed' : 'not_required'),
                    ! $inspection['valid'] => 'invalid',
                    $inspection['reviewed'] => 'reviewed',
                    $inspection['requires_quality'] => 'pending',
                    default => 'not_required',
                },
            ];
        });
    }

    public function show(RouteRequest $request, ProductRevision $revision): JsonResponse
    {
        $actor = $request->user();
        $template = $this->template($revision, $actor);
        $versions = RouteDesignService::versions($revision->id)->latest('version')->get();
        $draft = $versions->firstWhere('version', 0);
        $published = $versions->first(fn ($row) => $row->version > 0);
        $selected = $request->validated('version');
        $row = $selected === null ? ($draft ?? $published) : $versions->firstWhere('version', (int) $selected);
        abort_if($selected !== null && $row === null, 404);
        $frozen = $row && $row->version > 0 ? RouteDesignService::frozen($row) : null;

        $view = [
            'revision' => $revision->only('id', 'revision_code', 'product_type_id', 'process_template_id', 'lifecycle_status', 'description', 'change_reason', 'external_ref') + [
                'effective_from' => $revision->effective_from?->toDateString(),
                'effective_to' => $revision->effective_to?->toDateString(),
            ],
            'draft' => $draft ? $this->draft($draft) : null,
            'published' => $frozen === null ? null : $this->frozen($frozen),
            'selected_version' => (int) ($row->version ?? 0),
            'versions' => $versions->filter(fn ($version) => $version->version > 0)->map($this->version(...))->values(),
        ];
        if (! $this->workspaceRoute($request)) {
            if ($frozen === null && $published !== null) {
                $view['published'] = $this->frozen(RouteDesignService::frozen($published));
            }

            return Api::ok($view);
        }

        return Api::ok($view + [
            'product' => $revision->productType->only('id', 'code', 'name', 'is_active'),
            'template' => $template?->only('id', 'name', 'version', 'is_active'),
            'design' => $row ? RouteDesignService::definition($row) : null,
            'draft_token' => $row && (int) $row->version === 0 ? $row->edit_token : null,
            'inspection' => match (true) {
                $row === null => null,
                $frozen === null => $this->inspect($revision, $row, $actor),
                default => $this->publishedInspection($row, $frozen),
            },
            ...$this->referenceData($actor, $revision),
        ]);
    }

    public function options(Request $request, ProductRevision $revision): JsonResponse
    {
        $this->template($revision, $request->user());

        return Api::ok(array_intersect_key($this->referenceData($request->user(), $revision), array_flip([
            'lines', 'stations', 'capabilities', 'crafts', 'materials', 'erp_ref', 'erp_rows', 'template_bom', 'actions', 'operation_templates',
        ])));
    }

    public function blueprints(RouteBlueprintLibrary $library): JsonResponse
    {
        return Api::ok($library->listing());
    }

    public function applyBlueprint(ApplyBlueprintRequest $request, ProductRevision $revision): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validated();
        $draft = $this->designs->applyBlueprint(
            $revision, $actor, $data['blueprint'], isset($data['line_id']) ? (int) $data['line_id'] : null, $data['edit_token'] ?? null,
        );
        if (! $draft) {
            return $this->conflict($this->currentDraft($revision));
        }

        return Api::ok($this->draft($draft) + ['inspection' => $this->inspect($revision, $draft, $actor)]);
    }

    public function start(RouteRequest $request, ProductRevision $revision): JsonResponse
    {
        $actor = $request->user();
        $template = $this->template($revision, $actor);

        return DB::transaction(function () use ($request, $revision, $actor, $template) {
            // Preserve the template-then-revision lock order in RouteDesignService.
            if ($template) {
                ProcessTemplate::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($template->id);
            }
            $revision = $this->lockRevision($revision, $actor);
            $lockedTemplate = $this->template($revision, $actor);
            if (! $revision->isReleased() || $lockedTemplate?->id !== $template?->id || ! $lockedTemplate?->is_active
                || ! $revision->productType->is_active) {
                return Api::error(409, 'STATE_CONFLICT', 'Release the product revision with an active process template before creating a route draft.');
            }
            $draft = $this->currentDraft($revision);
            if ($draft) {
                return Api::error(409, 'STATE_CONFLICT', 'This revision already has a route draft.', [
                    'details' => ['current_token' => $draft->edit_token],
                ]);
            }
            $this->designs->start($revision, $actor, $request->validated('version'));
            $draft = $this->currentDraft($revision);

            $data = $this->draft($draft);
            if ($this->workspaceRoute($request)) {
                $data['inspection'] = $this->inspect($revision, $draft, $actor);
            }

            return Api::ok($data, 201);
        });
    }

    public function save(RouteRequest $request, ProductRevision $revision): JsonResponse
    {
        return $this->withDraft($request, $revision, function (ProductRevision $revision, object $draft, User $actor, ?ProcessTemplate $lockedTemplate) use ($request) {
            $requestId = $request->validated('request_id') ?? (string) Str::ulid();
            $identity = $this->receiptIdentity($revision, $actor, $requestId);
            if (DB::table('mes_route_save_receipts')->where($identity)->exists()) {
                return Api::error(409, 'IDEMPOTENCY_MISMATCH', 'This request ID already has a save receipt.');
            }
            $token = $this->designs->save($revision, $request->validated('design'), $draft->edit_token, $actor);
            $saved = $this->currentDraft($revision);
            $receipt = ['request_id' => $requestId, 'previous_token' => $draft->edit_token, 'token' => $token];
            DB::table('mes_route_save_receipts')->insert([...$identity, ...$receipt, 'created_at' => now()]);

            $data = [
                'draft' => $this->draft($saved),
                'save' => $receipt,
            ];
            if ($lockedTemplate) {
                $data['template_bom_sync'] = app(TemplateBomSyncService::class)->syncFromSnapshot(
                    $lockedTemplate, $revision, $saved->source, $saved->source === 'trial' ? 0 : null,
                    mode: 'merge', allowEmpty: true,
                );
            }
            if ($this->workspaceRoute($request)) {
                $data['inspection'] = $this->inspect($revision, $saved, $actor);
            }

            return Api::ok($data);
        }, lockTemplate: $request->boolean('sync_template_bom'));
    }

    public function receipt(Request $request, ProductRevision $revision, string $requestId): JsonResponse
    {
        $actor = $request->user();
        $this->template($revision, $actor);
        $receipt = DB::table('mes_route_save_receipts')->where($this->receiptIdentity($revision, $actor, $requestId))
            ->firstOrFail(['request_id', 'previous_token', 'token']);

        return Api::ok($receipt);
    }

    public function discard(RouteRequest $request, ProductRevision $revision): JsonResponse
    {
        return $this->withDraft($request, $revision, function (ProductRevision $revision, object $draft, User $actor) {
            $this->designs->discard($revision, $draft->edit_token, $actor);

            return Api::ok(['revision_id' => $revision->id, 'draft' => null]);
        });
    }

    public function approve(RouteRequest $request, ProductRevision $revision): JsonResponse
    {
        return $this->withDraft($request, $revision, function (ProductRevision $revision, object $draft, User $actor) use ($request) {
            if ((int) $draft->edited_by === $actor->id) {
                return Api::error(403, 'INDEPENDENT_REVIEW_REQUIRED', 'An independent quality reviewer must approve the route.');
            }
            $this->requireActiveSetup($revision, $actor);
            $fingerprint = $request->validated('fingerprint');
            $inspection = $this->inspect($revision, $draft, $actor);
            if ($inspection['valid'] && ! hash_equals($inspection['fingerprint'], $fingerprint)) {
                return Api::error(409, 'STALE_FINGERPRINT', 'The reviewed route has changed. Inspect the current draft before approving.');
            }
            $this->designs->approve($revision, $draft->edit_token, $fingerprint, $actor);
            $approved = $this->currentDraft($revision);

            return Api::ok(['draft' => $this->draft($approved), 'inspection' => $this->inspect($revision, $approved, $actor)]);
        });
    }

    public function publish(RouteRequest $request, ProductRevision $revision): JsonResponse
    {
        return $this->withDraft($request, $revision, function (ProductRevision $revision, object $draft, User $actor) {
            $this->requireActiveSetup($revision, $actor);
            $number = $this->designs->publish($revision, $draft->edit_token, $actor);
            $published = RouteDesignService::versions($revision->id)->where('version', $number)->firstOrFail();

            return Api::ok($this->version($published) + [
                'revision_id' => $revision->id, 'fingerprint' => $published->quality_fingerprint,
                'frozen' => $this->frozen(RouteDesignService::frozen($published)),
            ], 201);
        });
    }

    public function inspection(RouteRequest $request, ProductRevision $revision): JsonResponse
    {
        $actor = $request->user();
        $this->template($revision, $actor);
        $draft = $this->currentDraft($revision);
        if (! $draft || ! hash_equals($draft->edit_token, $request->validated('token'))) {
            return $this->conflict($draft);
        }

        $inspection = $this->inspect($revision, $draft, $actor);
        // 单独请求校验时拒绝超出主数据的采集要求。草稿保存和读取仍可返回待修改的设计。
        foreach (array_keys($inspection['errors'] ?? []) as $field) {
            if (Str::is('bom.*.capture_mode', $field)) {
                throw ValidationException::withMessages($inspection['errors']);
            }
        }

        return Api::ok($inspection);
    }

    public function validateDesign(RouteRequest $request, ProductRevision $revision): JsonResponse
    {
        return Api::ok($this->inspectDesign($revision, $request->validated('design'), $request->user()));
    }

    public function simulate(RouteRequest $request, ProductRevision $revision): JsonResponse
    {
        $emptyProjection = ['applicable_steps' => [], 'execution_order' => [], 'parallel_branches' => []];
        $design = $request->validated('design');
        $options = $request->validated('options', []);
        if ($options !== []) {
            $graphOptions = $design['graph']['options'] ?? [];
            if (array_diff(array_keys($options), array_column($graphOptions, 'id')) !== []) {
                return Api::ok(['valid' => false, 'errors' => ['options' => ['Choose options defined in the route graph.']]] + $emptyProjection);
            }
            $design['graph']['options'] = array_map(fn ($option) => array_key_exists($option['id'], $options)
                ? [...$option, 'selected' => $options[$option['id']]] : $option, $graphOptions);
        }
        $inspection = $this->inspectDesign($revision, $design, $request->user());
        if (! $inspection['valid']) {
            return Api::ok($inspection + $emptyProjection);
        }
        $projected = RouteGraph::applicable($inspection['frozen']);
        $steps = $projected['steps'];

        return Api::ok($inspection + [
            'applicable_steps' => $steps, 'execution_order' => array_column($steps, 'id'),
            'parallel_branches' => isset($projected['graph']) ? $this->parallelBranches($steps) : [],
            'graph' => $projected['graph'] ?? null,
        ]);
    }

    private function inspectDesign(ProductRevision $revision, array $design, User $actor): array
    {
        $this->template($revision, $actor);

        return $this->inspect($revision, (object) [
            'id' => null, 'definition' => Execution::json($design), 'edited_by' => $actor->id,
            'quality_by' => null, 'quality_fingerprint' => null,
        ], $actor);
    }

    private function parallelBranches(array $steps): array
    {
        $depths = [];
        $levels = [];
        foreach ($steps as $step) {
            $parents = $step['depends_on'];
            $parentDepths = array_map(fn ($parent) => $depths[$parent], $parents);
            $depth = $parents === [] ? 0 : 1 + (($step['join_mode'] ?? 'all') === 'any' ? min($parentDepths) : max($parentDepths));
            $depths[$step['id']] = $depth;
            $levels[$depth][] = $step['id'];
        }
        ksort($levels);

        return array_values(array_filter($levels, fn ($steps) => count($steps) > 1));
    }

    private function referenceData(User $actor, ProductRevision $revision): array
    {
        [$reference, $erpRows] = RouteCompiler::erpRows($revision);
        $lines = Line::where('tenant_id', $actor->tenant_id)->active()->orderBy('code')->orderBy('id')
            ->get(['id', 'code', 'name', 'description', 'is_active', 'planning_efficiency_pct']);
        $materialModels = Material::where('tenant_id', $actor->tenant_id)
            ->active()
            ->with(['materialType' => fn ($q) => $q->availableTo($actor->tenant_id)->select('id', 'code', 'name')])
            ->orderBy('code')
            ->orderBy('id')
            ->get(['id', 'code', 'name', 'tracking_type', 'material_type_id', 'is_manufactured', 'producing_process_template_id']);
        $producerIds = $materialModels->where('is_manufactured', true)->pluck('producing_process_template_id')->filter()->unique();
        $revisions = $producerIds->isEmpty() ? collect() : ManufacturedMaterialService::templates($actor->tenant_id)
            ->whereKey($producerIds)->pluck('latest_released_revision', 'id');
        $materials = $materialModels->map(fn (Material $material) => [
            'id' => $material->id,
            'code' => $material->code,
            'name' => $material->name,
            'tracking_type' => $material->tracking_type,
            'material_type_id' => $material->material_type_id,
            'material_type_code' => $material->materialType?->code,
            'material_type_name' => $material->materialType?->name,
            'is_manufactured' => (bool) $material->is_manufactured,
            'producing_process_template_id' => $material->producing_process_template_id,
            'producing_revision' => $material->is_manufactured ? $revisions->get($material->producing_process_template_id) : null,
        ])->values();
        $capabilities = WorkstationType::availableTo($actor->tenant_id)->active()->orderBy('code')->orderBy('id')->get();
        $stations = Workstation::active()->whereIn('line_id', $lines->modelKeys())->with('executionCapabilities')
            ->orderBy('code')->orderBy('id')->get()->map(fn (Workstation $station) => $station->only('id', 'line_id', 'code', 'name', 'is_active', 'execution_capacity') + [
                'workstation_type_id' => $capabilities->find($station->workstation_type_id)?->id,
                'capability_ids' => $capabilities->whereIn('id', [$station->workstation_type_id, ...$station->executionCapabilities->modelKeys()])->modelKeys(),
            ]);
        $actions = $this->actions->versions($actor, selectable: true);
        $templateBom = $revision->processTemplate?->bomItems()->whereNotNull('material_id')
            ->whereHas('material', fn ($q) => $q->where('tenant_id', $actor->tenant_id))
            ->with([
                'material:id,code,name,tracking_type',
                'templateStep' => fn ($q) => $q->where('process_template_id', $revision->process_template_id)->select('id', 'step_number'),
            ])->orderBy('id')->get() ?? collect();
        $templateBomByMaterial = $templateBom->keyBy('material_id');
        $erpRows = array_map($this->frozenBom(...), $erpRows);
        $erpMaterials = $erpRows === [] ? collect() : Material::withTrashed()
            ->where('tenant_id', $actor->tenant_id)
            ->whereIn('id', array_column($erpRows, 'id'))
            ->get(['id', 'name', 'tracking_type'])
            ->keyBy('id');
        $erpRows = array_map(function (array $row) use ($erpMaterials, $templateBomByMaterial): array {
            $material = $erpMaterials->get($row['id'] ?? null);

            return [
                ...$row,
                'name' => $row['name'] ?? $material?->name,
                'tracking_type' => $material?->tracking_type,
                'template_supply_mode' => $templateBomByMaterial->get($row['id'])?->supply_mode,
            ];
        }, $erpRows);

        return [
            'materials' => $materials, 'lines' => $lines, 'capabilities' => $capabilities->map(LineWorkstationController::capability(...)),
            'workstations' => $stations, 'stations' => $stations, 'crafts' => StationCrafts::options($actor),
            'standard_actions' => $actions, 'actions' => $actions, 'executors' => StandardActions::EXECUTORS,
            'operation_templates' => StandardActionController::operations($actor)->get()->map(StandardActionController::operation(...)),
            'inspection_presets' => StandardActionController::presets(),
            'erp_bom' => $reference === null ? null : ['source' => 'erp', 'source_ref' => $reference, 'rows' => $erpRows],
            'erp_ref' => $reference, 'erp_rows' => $erpRows,
            'template_bom' => $templateBom->map(fn (BomItem $item) => [
                'material_id' => $item->material_id, 'code' => $item->material?->code, 'name' => $item->material?->name,
                'tracking_type' => $item->material?->tracking_type, 'quantity_per_unit' => $item->quantity_per_unit,
                'step_number' => $item->templateStep?->step_number, 'supply_mode' => $item->supply_mode,
                'effective_supply_mode' => $item->effectiveSupplyMode(),
            ])->all(),
        ];
    }

    private function withDraft(RouteRequest $request, ProductRevision $revision, Closure $mutation, bool $lockTemplate = false): JsonResponse
    {
        $actor = $request->user();

        return DB::transaction(function () use ($actor, $request, $revision, $mutation, $lockTemplate) {
            $lockedTemplate = $lockTemplate && $revision->process_template_id
                ? ProcessTemplate::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($revision->process_template_id)
                : null;
            $revision = $this->lockRevision($revision, $actor);
            $template = $this->template($revision, $actor);
            if ($lockTemplate && $template?->id !== $lockedTemplate?->id) {
                return Api::error(409, 'STATE_CONFLICT', '产品版本关联的工艺模板已变更，请刷新后重试。');
            }
            $draft = RouteDesignService::versions($revision->id)->where('version', 0)->lockForUpdate()->first();
            if (! $draft || ! hash_equals($draft->edit_token, $request->validated('token'))) {
                return $this->conflict($draft);
            }
            if (! $revision->isReleased()) {
                return Api::error(409, 'STATE_CONFLICT', 'Only released product revisions can change a route draft.');
            }

            return $mutation($revision, $draft, $actor, $lockedTemplate);
        });
    }

    private function lockRevision(ProductRevision $revision, User $actor): ProductRevision
    {
        return ProductRevision::whereHas('productType', fn ($products) => $products->where('tenant_id', $actor->tenant_id))
            ->lockForUpdate()->findOrFail($revision->id);
    }

    private function template(ProductRevision $revision, User $actor): ?ProcessTemplate
    {
        $template = $revision->processTemplate;
        abort_if($revision->process_template_id !== null && (! $template || $template->tenant_id !== $actor->tenant_id
            || $template->product_type_id !== $revision->product_type_id), 404);

        return $template;
    }

    private function currentDraft(ProductRevision $revision): ?object
    {
        return RouteDesignService::versions($revision->id)->where('version', 0)->first();
    }

    private function conflict(?object $draft): JsonResponse
    {
        $details = $draft ? ['details' => ['current_token' => $draft->edit_token]] : [];

        return Api::error(409, 'STALE_DRAFT', 'The route draft has changed. Refresh the draft before retrying.', $details);
    }

    private function workspaceRoute(Request $request): bool
    {
        return $request->is('api/mes/v1/engineering/routes/*');
    }

    private function draft(object $draft): array
    {
        return ['token' => $draft->edit_token, 'design' => RouteDesignService::definition($draft)];
    }

    private function receiptIdentity(ProductRevision $revision, User $actor, string $requestId): array
    {
        return ['tenant_key' => $actor->tenant_id ?? 0, 'product_revision_id' => $revision->id, 'user_id' => $actor->id, 'request_id' => $requestId];
    }

    private function version(object $row): array
    {
        return [
            'version' => (int) $row->version, 'source' => $row->source,
            'published_at' => CarbonImmutable::parse($row->published_at)->toAtomString(),
        ];
    }

    private function inspect(ProductRevision $revision, object $draft, User $actor): array
    {
        $inspection = $this->designs->inspection($revision, $draft, $actor, structuredErrors: true);
        if (isset($inspection['errors'])) {
            return ['valid' => false, 'errors' => $inspection['errors']];
        }
        if (! $revision->isReleased() || ! $revision->productType->is_active || ! $this->template($revision, $actor)?->is_active) {
            $inspection['may_publish'] = false;
            $inspection['may_approve'] = false;
        }

        return ['valid' => true, ...$inspection, 'frozen' => $this->frozen($inspection['frozen'])];
    }

    private function requireActiveSetup(ProductRevision $revision, User $actor): void
    {
        if (! $revision->productType->is_active || ! $this->template($revision, $actor)?->is_active) {
            throw ValidationException::withMessages(['process_template_id' => 'An active product and process template are required.']);
        }
    }

    private function publishedInspection(object $row, array $frozen): array
    {
        return [
            'valid' => true, 'requires_quality' => $row->quality_by !== null,
            'fingerprint' => $row->quality_fingerprint, 'reviewed' => $row->quality_by !== null,
            'from_previous' => false, 'may_publish' => false, 'may_approve' => false, 'frozen' => $this->frozen($frozen),
        ];
    }

    private function frozen(array $route): array
    {
        return [
            ...$route,
            'steps' => array_map(fn (array $step) => [
                ...$step,
                'station_id' => $step['station'] ?? null,
                'craft_id' => $step['craft_id'] ?? null,
                'responsible' => $step['traveler']['responsible'] ?? '',
                'class' => $step['traveler']['class'] ?? 'general',
                'test_report' => $step['test_report'] ?? null,
                'quality_disposition' => $step['quality_disposition'] ?? null,
            ], $route['steps']),
            'bom' => array_map($this->frozenBom(...), $route['bom']),
            'direct_bom' => array_map($this->frozenBom(...), $route['direct_bom'] ?? $route['bom']),
            'graph' => $route['graph'] ?? null,
        ];
    }

    private function frozenBom(array $row): array
    {
        return [
            ...$row, 'revision' => $row['revision'] ?? null,
            'qty' => rtrim(rtrim(number_format((float) $row['qty'], 3, '.', ''), '0'), '.'),
            ...(isset($row['supplier_qty']) ? ['supplier_qty' => rtrim(rtrim(number_format((float) $row['supplier_qty'], 3, '.', ''), '0'), '.')] : []),
        ];
    }
}
