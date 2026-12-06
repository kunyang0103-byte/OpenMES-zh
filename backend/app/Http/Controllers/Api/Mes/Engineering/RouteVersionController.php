<?php

namespace App\Http\Controllers\Api\Mes\Engineering;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Engineering\EngineeringEndpoint as Api;
use App\Http\Requests\Api\Mes\Engineering\ListRequest;
use App\Http\Requests\Api\Mes\Engineering\RouteRequest;
use App\Models\Line;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\User;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\Execution;
use App\Services\Execution\RouteCompiler;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\RouteGraph;
use App\Services\Execution\StandardActions;
use App\Services\Execution\StationCrafts;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RouteVersionController extends Controller
{
    public function __construct(private RouteDesignService $designs, private RouteCompiler $compiler, private StandardActions $actions) {}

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
        $page = $request->paginate($rows);
        $versions = DB::table('execution_route_versions')->whereIn('product_revision_id', $page->getCollection()->modelKeys())
            ->latest('version')->get()->groupBy('product_revision_id');

        return Api::page($page, function (ProductRevision $revision) use ($actor, $versions) {
            $rows = $versions->get($revision->id, collect());
            $latest = $rows->first(fn ($row) => $row->version > 0);
            $draft = $rows->firstWhere('version', 0);
            $inspection = $draft ? $this->inspect($revision, $draft, $actor) : null;

            return $revision->only('id', 'product_type_id', 'process_template_id', 'revision_code', 'lifecycle_status') + [
                'product' => $revision->productType->only('id', 'code', 'name'),
                'template' => $revision->processTemplate->only('id', 'name', 'version', 'is_active'),
                'published' => $latest ? $this->version($latest) : null,
                'has_draft' => $draft !== null,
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

        return Api::ok([
            'revision' => $revision->only('id', 'revision_code', 'product_type_id', 'process_template_id', 'lifecycle_status'),
            'product' => $revision->productType->only('id', 'code', 'name'),
            'template' => $template?->only('id', 'name', 'version', 'is_active'),
            'design' => $row ? RouteDesignService::definition($row) : null,
            'draft_token' => $row && $row->version === 0 ? $row->edit_token : null,
            'draft' => $draft ? $this->draft($draft) : null,
            'published' => $frozen,
            'selected_version' => (int) ($row->version ?? 0),
            'versions' => $versions->filter(fn ($version) => $version->version > 0)->map($this->version(...))->values(),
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

        return Api::ok($this->referenceData($request->user(), $revision));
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
                return $this->conflict($draft);
            }
            $this->designs->start($revision, $actor, $request->validated('version'));
            $draft = $this->currentDraft($revision);

            return Api::ok($this->draft($draft) + ['inspection' => $this->inspect($revision, $draft, $actor)], 201);
        });
    }

    public function save(RouteRequest $request, ProductRevision $revision): JsonResponse
    {
        return $this->withDraft($request, $revision, function (ProductRevision $revision, object $draft, User $actor) use ($request) {
            $token = $this->designs->save($revision, $request->validated('design'), $draft->edit_token, $actor);
            $saved = $this->currentDraft($revision);
            $receipt = ['request_id' => $request->validated('request_id'), 'previous_token' => $draft->edit_token, 'token' => $token];
            if ($receipt['request_id'] !== null) {
                Api::receipts()->put($this->receiptKey($revision, $actor, $receipt['request_id']), $receipt, now()->addDay());
            }

            return Api::ok([
                'draft' => $this->draft($saved),
                'save_receipt' => $receipt,
                'inspection' => $this->inspect($revision, $saved, $actor),
            ]);
        });
    }

    public function receipt(Request $request, ProductRevision $revision, string $requestId): JsonResponse
    {
        $actor = $request->user();
        $this->template($revision, $actor);
        $receipt = Api::receipts()->get($this->receiptKey($revision, $actor, $requestId));
        abort_if($receipt === null, 404);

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
            abort_if((int) $draft->edited_by === $actor->id, 403, 'An independent quality reviewer must approve the route.');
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
                'frozen' => RouteDesignService::frozen($published),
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

        return Api::ok($this->inspect($revision, $draft, $actor));
    }

    public function simulate(RouteRequest $request, ProductRevision $revision): JsonResponse
    {
        $actor = $request->user();
        $this->template($revision, $actor);
        $design = $request->validated('design');
        $options = $request->validated('options', []);
        try {
            if ($options !== []) {
                $graphOptions = $design['graph']['options'] ?? [];
                $unknown = array_diff(array_keys($options), array_column($graphOptions, 'id'));
                if ($unknown !== []) {
                    throw ValidationException::withMessages(['options' => 'Choose values for options defined in the route graph.']);
                }
                $design['graph']['options'] = array_map(fn ($option) => array_key_exists($option['id'], $options)
                    ? [...$option, 'selected' => $options[$option['id']]] : $option, $graphOptions);
            }
            $frozen = $this->compiler->compile($revision, $design, $actor);
            $projected = RouteGraph::applicable($frozen);
        } catch (ValidationException $exception) {
            return Api::ok([
                'valid' => false, 'errors' => collect($exception->errors())->flatten()->values(),
                'applicable_steps' => [], 'execution_order' => [], 'parallel_branches' => [],
            ]);
        }
        $steps = $projected['steps'];

        return Api::ok([
            'valid' => true, 'errors' => [],
            'applicable_steps' => $steps, 'execution_order' => array_column($steps, 'id'),
            'parallel_branches' => isset($projected['graph']) ? $this->parallelBranches($steps) : [],
            'graph' => $projected['graph'] ?? null,
            'requires_quality' => RouteCompiler::hasQualityControls($frozen),
            'fingerprint' => RouteCompiler::qualityFingerprint($frozen),
            'frozen' => $frozen,
        ]);
    }

    private function parallelBranches(array $steps): array
    {
        $depths = [];
        $levels = [];
        foreach ($steps as $step) {
            $parents = $step['depends_on'];
            $depth = $parents === [] ? 0 : 1 + max(array_map(fn ($parent) => $depths[$parent], $parents));
            $depths[$step['id']] = $depth;
            $levels[$depth][] = $step['id'];
        }
        ksort($levels);

        return array_values(array_filter($levels, fn ($steps) => count($steps) > 1));
    }

    private function referenceData(User $actor, ProductRevision $revision): array
    {
        [$reference, $erpRows] = RouteCompiler::erpRows($revision);
        $lines = Line::where('tenant_id', $actor->tenant_id)->active()->orderBy('code')->orderBy('id')->get(['id', 'code', 'name']);
        $materials = Material::where('tenant_id', $actor->tenant_id)->active()->orderBy('code')->orderBy('id')->get(['id', 'code', 'name']);
        $capabilities = WorkstationType::availableTo($actor->tenant_id)->active()->orderBy('code')->orderBy('id')->get();
        $stations = Workstation::active()->whereIn('line_id', $lines->modelKeys())->with('executionCapabilities')
            ->orderBy('code')->orderBy('id')->get()->map(fn (Workstation $station) => $station->only('id', 'line_id', 'code', 'name', 'execution_capacity') + [
                'workstation_type_id' => $capabilities->find($station->workstation_type_id)?->id,
                'capability_ids' => $capabilities->whereIn('id', [$station->workstation_type_id, ...$station->executionCapabilities->modelKeys()])->modelKeys(),
            ]);
        $actions = $this->actions->versions($actor);

        return [
            'materials' => $materials, 'lines' => $lines, 'capabilities' => $capabilities->map(LineWorkstationController::capability(...)),
            'workstations' => $stations, 'stations' => $stations, 'crafts' => StationCrafts::options($actor),
            'standard_actions' => $actions, 'actions' => $actions, 'executors' => StandardActions::EXECUTORS,
            'operation_templates' => StandardActionController::operations($actor)->get()->map(StandardActionController::operation(...)),
            'inspection_presets' => StandardActionController::presets(),
            'erp_bom' => $reference === null ? null : ['source' => 'erp', 'source_ref' => $reference, 'rows' => $erpRows],
            'erp_ref' => $reference, 'erp_rows' => $erpRows,
        ];
    }

    private function withDraft(RouteRequest $request, ProductRevision $revision, Closure $mutation): JsonResponse
    {
        $actor = $request->user();

        return DB::transaction(function () use ($actor, $request, $revision, $mutation) {
            $revision = $this->lockRevision($revision, $actor);
            $this->template($revision, $actor);
            $draft = RouteDesignService::versions($revision->id)->where('version', 0)->lockForUpdate()->first();
            if (! $draft || ! hash_equals($draft->edit_token, $request->validated('token'))) {
                return $this->conflict($draft);
            }
            if (! $revision->isReleased()) {
                return Api::error(409, 'STATE_CONFLICT', 'Only released product revisions can change a route draft.');
            }

            return $mutation($revision, $draft, $actor);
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
        return Api::error(409, 'DRAFT_CONFLICT', 'The route draft has changed. Refresh the draft before retrying.', [
            'data' => ['current_token' => $draft?->edit_token],
        ]);
    }

    private function draft(object $draft): array
    {
        return ['token' => $draft->edit_token, 'design' => RouteDesignService::definition($draft)];
    }

    private function receiptKey(ProductRevision $revision, User $actor, string $requestId): string
    {
        return 'mes-engineering-route-save:'.hash('sha256', Execution::json([$actor->tenant_id, $actor->id, $revision->id, $requestId]));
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
        $inspection = $this->designs->inspection($revision, $draft, $actor);
        if (! $revision->isReleased() || ! $revision->productType->is_active || ! $this->template($revision, $actor)?->is_active) {
            $inspection['may_publish'] = false;
            $inspection['may_approve'] = false;
        }

        return ['valid' => ! isset($inspection['errors']), ...$inspection] + [
            'errors' => [], 'requires_quality' => null, 'fingerprint' => null, 'reviewed' => false,
            'from_previous' => false, 'may_publish' => false, 'may_approve' => false, 'frozen' => null,
        ];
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
            'valid' => true, 'errors' => [], 'requires_quality' => RouteCompiler::hasQualityControls($frozen),
            'fingerprint' => $row->quality_fingerprint, 'reviewed' => $row->quality_by !== null,
            'from_previous' => false, 'may_publish' => false, 'may_approve' => false, 'frozen' => $frozen,
        ];
    }
}
