<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Models\Line;
use App\Models\Material;
use App\Models\ProductRevision;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\Execution;
use App\Services\Execution\NativeProcessRouting;
use App\Services\Execution\RouteCompiler;
use App\Services\Execution\RouteDesignInput;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\StandardActions;
use App\Services\Execution\StationCrafts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class RouteDesignController extends Controller
{
    public function __construct(
        private RouteDesignService $designs,
        private StandardActions $standardActions,
    ) {}

    public function actions(Request $request): Response
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::ENGINEER);

        return Inertia::render('operator/routing/Actions', [
            'actions' => $this->standardActions->versions($actor),
            'executors' => StandardActions::EXECUTORS,
        ]);
    }

    public function storeAction(Request $request, ?int $segment = null): RedirectResponse
    {
        $this->standardActions->add($request->user(), $request->all(), $segment);

        return back()->with('success', '标准动作版本已保存。');
    }

    public function index(Request $request): Response
    {
        [$actor, $engineer] = $this->reader($request);
        $revisions = ProductRevision::selectable()->whereHas('productType', fn ($q) => $q->where('tenant_id', $actor->tenant_id))
            ->whereHas('processTemplate')->with('productType:id,code,name')->orderBy('product_type_id')->orderBy('revision_code')->get();
        $routes = DB::table('execution_route_versions')->whereIn('product_revision_id', $revisions->modelKeys())
            ->latest('version')->get(['id', 'product_revision_id', 'version', 'source'])->groupBy('product_revision_id');

        return Inertia::render('operator/routing/Routes', [
            'engineer' => $engineer,
            'revisions' => $revisions->map(function ($revision) use ($routes) {
                $versions = $routes->get($revision->id, collect());

                return [
                    'id' => $revision->id, 'code' => $revision->productType->code,
                    'name' => $revision->productType->name, 'revision' => $revision->revision_code,
                    'published' => $versions->first(fn ($row) => $row->version > 0),
                    'has_draft' => $versions->contains('version', 0),
                ];
            }),
        ]);
    }

    public function show(Request $request, int $revision): Response|RedirectResponse
    {
        [$actor] = $this->reader($request);
        $product = RouteDesignService::revision($revision, $actor);
        $template = $product->processTemplate;
        abort_if($template && ($template->product_type_id !== $product->product_type_id || $template->tenant_id !== $actor->tenant_id), 404);
        if ($template) {
            $version = $request->query('version');
            abort_if($version !== null && filter_var($version, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false, 404);

            return redirect(NativeProcessRouting::url($template, $product->id, $version === null ? null : (int) $version));
        }

        return Inertia::render('operator/routing/Design', $this->designProps(
            $request, $product, $request->integer('version'),
            RouteDesignService::versions($product->id)->latest('version')->get(),
        ));
    }

    public function designProps(Request $request, ProductRevision $product, int $selected, Collection $versions): array
    {
        $actor = $request->user();
        $engineer = Execution::can($actor, Execution::ENGINEER);
        $draftReader = $engineer || Execution::can($actor, Execution::QUALITY);
        $draft = $versions->firstWhere('version', 0);
        $published = $selected > 0 ? $versions->firstWhere('version', $selected) : null;
        abort_if($selected > 0 && ! $published, 404);
        $receipt = $request->session()->get('route_draft_save');
        $saveReceipt = $engineer && $selected === 0 && $receipt && $receipt['revision_id'] === $product->id && $receipt['actor_id'] === $actor->id
            ? $receipt['save'] : null;
        [$erpRef, $erpRows] = RouteCompiler::erpRows($product);
        $operationTemplates = $engineer ? DB::table('execution_operation_templates')
            ->where('tenant_id', $actor->tenant_id)->orderBy('name')->get()->map(fn ($row) => [
                'id' => $row->id, 'name' => $row->name, 'step' => json_decode($row->definition, true, 512, JSON_THROW_ON_ERROR),
            ]) : [];
        $capabilities = WorkstationType::availableTo($actor->tenant_id)->active()->orderBy('name')->get(['id', 'name']);
        $stations = Workstation::active()->whereHas('line', fn ($q) => $q->where('tenant_id', $actor->tenant_id))
            ->with(['executionCapabilities' => fn ($q) => $q->whereIn('workstation_types.id', $capabilities->modelKeys())])
            ->orderBy('code')->get(['id', 'line_id', 'code', 'name', 'workstation_type_id'])
            ->map(fn (Workstation $station) => $station->only('id', 'line_id', 'code', 'name') + [
                'capability_ids' => $capabilities->whereIn('id', [$station->workstation_type_id, ...$station->executionCapabilities->modelKeys()])
                    ->values()->modelKeys(),
            ]);

        return [
            'engineer' => $engineer && $product->isReleased(),
            'product' => ['id' => $product->id, 'name' => $product->productType->name, 'code' => $product->productType->code, 'revision' => $product->revision_code],
            'draft' => $draftReader && $draft ? ['token' => $draft->edit_token, 'design' => RouteDesignService::definition($draft)] : null,
            'saveReceipt' => $saveReceipt,
            'inspection' => $draftReader && $draft && ! $published ? $this->designs->inspection($product, $draft, $actor) : null,
            'published' => $published ? RouteDesignService::frozen($published) : null,
            'selectedVersion' => $selected,
            'versions' => $versions->filter(fn ($row) => $row->version > 0)->map(fn ($row) => [
                'version' => $row->version, 'source' => $row->source, 'published_at' => $row->published_at,
            ])->values(),
            'actions' => $this->standardActions->versions($actor),
            'executors' => StandardActions::EXECUTORS,
            'lines' => Line::where('tenant_id', $actor->tenant_id)->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'stations' => $stations,
            'capabilities' => $capabilities,
            'crafts' => StationCrafts::options($actor),
            'materials' => $erpRef === null ? Material::where('tenant_id', $actor->tenant_id)->active()->orderBy('code')->get(['id', 'code', 'name']) : [],
            'erpRef' => $erpRef, 'erpRows' => $erpRows,
            'operationTemplates' => $operationTemplates,
        ];
    }

    public function start(Request $request): RedirectResponse
    {
        $data = $request->validate(['version' => 'nullable|integer|min:1', 'section' => 'nullable|in:steps,workstations,bom']);
        $actor = $request->user();
        $revision = $this->revisionForMutation($request);
        $this->designs->start($revision, $actor, $data['version'] ?? null);

        return $this->returnToDesign($request, $revision, 0, $data['section'] ?? null)->with('success', '路线草稿已建立。');
    }

    public function save(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'token' => 'required|string|size:26',
            'design' => 'required|array',
            'request_id' => 'nullable|string|max:64',
        ]);
        $actor = $request->user();
        $revision = $this->revisionForMutation($request);
        $savedToken = $this->designs->save($revision, $data['design'], $data['token'], $actor);
        $response = $this->backToDraft($request, $revision)->with('success', '路线草稿已保存。');
        if (isset($data['request_id'])) {
            $response->with('route_draft_save', [
                'actor_id' => $actor->id,
                'revision_id' => $revision->id,
                'save' => ['request_id' => $data['request_id'], 'previous_token' => $data['token'], 'token' => $savedToken],
            ]);
        }

        return $response;
    }

    public function discard(Request $request): RedirectResponse
    {
        $data = $request->validate(['token' => 'required|string|size:26']);
        $actor = $request->user();
        $revision = $this->revisionForMutation($request);
        $this->designs->discard($revision, $data['token'], $actor);

        return $this->returnToDesign($request, $revision)->with('success', '路线草稿已删除。');
    }

    public function approve(Request $request): RedirectResponse
    {
        $data = $request->validate(['token' => 'required|string|size:26', 'fingerprint' => 'required|string|size:64']);
        $actor = $request->user();
        $revision = $this->revisionForMutation($request);
        $this->designs->approve($revision, $data['token'], $data['fingerprint'], $actor);

        return $this->backToDraft($request, $revision)->with('success', '工艺路线及工序 BOM 已完成质量确认。');
    }

    public function publish(Request $request): RedirectResponse
    {
        $data = $request->validate(['token' => 'required|string|size:26']);
        $actor = $request->user();
        $revision = $this->revisionForMutation($request);
        $version = $this->designs->publish($revision, $data['token'], $actor);

        return $this->returnToDesign($request, $revision, $version)->with('success', '工艺路线已发布。');
    }

    public function storeOperation(Request $request): RedirectResponse
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::ENGINEER);
        $revision = $this->revisionForMutation($request);
        $data = RouteDesignInput::operation($request->all(), $actor->tenant_id);
        $step = $data['step'];
        if (isset($step['craft_id'])) {
            StationCrafts::definition($actor, (int) $step['craft_id']);
        }
        $used = array_column($step['actions'] ?? [], 'action_version_id');
        $available = $this->standardActions->versions($actor)->pluck('id')->all();
        Execution::require($used !== [] && ! array_diff($used, $available), '请先为工序模板选择本组织的有效动作版本。');
        $step['depends_on'] = [];
        $step['station_id'] = null;
        $local = array_column($step['actions'], 'id');
        foreach ($step['actions'] as &$action) {
            $action['depends_on'] = array_values(array_intersect($action['depends_on'] ?? [], $local));
        }
        unset($action);
        DB::table('execution_operation_templates')->insert([
            'tenant_id' => $actor->tenant_id, 'name' => $data['name'], 'definition' => Execution::json($step),
            'created_by' => $actor->id, 'created_at' => now(),
        ]);

        return $this->backToDraft($request, $revision)->with('success', '工序模板已保存，可在其他产品路线中复用。');
    }

    private function revisionForMutation(Request $request): ProductRevision
    {
        $actor = $request->user();
        $revision = RouteDesignService::revision((int) $request->route('revision'), $actor);
        if ($request->route('process_template') !== null) {
            $template = $revision->processTemplate;
            abort_unless($template && $revision->product_type_id === (int) $request->route('product_type')
                && $template->id === (int) $request->route('process_template'), 404);
            NativeProcessRouting::authorizeOwner($actor, $revision->productType, $template);
        }

        return $revision;
    }

    private function returnToDesign(Request $request, ProductRevision $revision, ?int $version = null, ?string $section = null): RedirectResponse
    {
        if ($request->route('process_template') !== null) {
            return redirect(NativeProcessRouting::url($revision->processTemplate, $revision->id, $version, $section));
        }

        return to_route('operator.routing.show', [
            'revision' => $revision->id,
            ...($version ? ['version' => $version] : []),
        ]);
    }

    private function backToDraft(Request $request, ProductRevision $revision): RedirectResponse
    {
        if ($request->route('process_template') === null) {
            return back();
        }

        $refererQuery = parse_url($request->headers->get('referer', ''), PHP_URL_QUERY);
        parse_str($refererQuery ?: '', $query);
        $section = $query['section'] ?? null;

        return $this->returnToDesign($request, $revision, 0, in_array($section, ['steps', 'workstations', 'bom'], true) ? $section : null);
    }

    private function reader(Request $request): array
    {
        $actor = $request->user();
        $engineer = Execution::can($actor, Execution::ENGINEER);
        abort_unless($engineer || Execution::can($actor, Execution::QUALITY), 403);

        return [$actor, $engineer];
    }
}
