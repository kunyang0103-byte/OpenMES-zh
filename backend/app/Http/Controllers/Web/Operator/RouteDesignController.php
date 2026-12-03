<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Models\Line;
use App\Models\Material;
use App\Models\ProductRevision;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\Execution;
use App\Services\Execution\RouteCompiler;
use App\Services\Execution\RouteDesignInput;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\StandardActions;
use App\Services\Execution\StationCrafts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

    public function show(Request $request, int $revision): Response
    {
        [$actor, $engineer] = $this->reader($request);
        $product = RouteDesignService::revision($revision, $actor);
        $versions = RouteDesignService::versions($product->id)->latest('version')->get();
        $draft = $versions->firstWhere('version', 0);
        $selected = $request->integer('version');
        $published = $selected > 0 ? $versions->firstWhere('version', $selected) : null;
        abort_if($selected > 0 && ! $published, 404);
        [$erpRef, $erpRows] = RouteCompiler::erpRows($product);
        $operationTemplates = $engineer ? DB::table('execution_operation_templates')
            ->where('tenant_id', $actor->tenant_id)->orderBy('name')->get()->map(fn ($row) => [
                'id' => $row->id, 'name' => $row->name, 'step' => json_decode($row->definition, true, 512, JSON_THROW_ON_ERROR),
            ]) : [];

        return Inertia::render('operator/routing/Design', [
            'engineer' => $engineer && $product->isReleased(),
            'product' => ['id' => $product->id, 'name' => $product->productType->name, 'code' => $product->productType->code, 'revision' => $product->revision_code],
            'draft' => $draft ? ['token' => $draft->edit_token, 'design' => RouteDesignService::definition($draft)] : null,
            'inspection' => $draft && ! $published ? $this->designs->inspection($product, $draft, $actor) : null,
            'published' => $published ? RouteDesignService::frozen($published) : null,
            'selectedVersion' => $selected,
            'versions' => $versions->filter(fn ($row) => $row->version > 0)->map(fn ($row) => [
                'version' => $row->version, 'source' => $row->source, 'published_at' => $row->published_at,
            ])->values(),
            'actions' => $this->standardActions->versions($actor),
            'executors' => StandardActions::EXECUTORS,
            'lines' => Line::where('tenant_id', $actor->tenant_id)->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'stations' => Workstation::active()->whereHas('line', fn ($q) => $q->where('tenant_id', $actor->tenant_id))
                ->orderBy('code')->get(['id', 'line_id', 'code', 'name']),
            'capabilities' => WorkstationType::active()->orderBy('name')->get(['id', 'name']),
            'crafts' => StationCrafts::options($actor),
            'materials' => $erpRef === null ? Material::where('tenant_id', $actor->tenant_id)->active()->orderBy('code')->get(['id', 'code', 'name']) : [],
            'erpRef' => $erpRef, 'erpRows' => $erpRows,
            'operationTemplates' => $operationTemplates,
        ]);
    }

    public function start(Request $request, int $revision): RedirectResponse
    {
        $data = $request->validate(['version' => 'nullable|integer|min:1']);
        $actor = $request->user();
        $this->designs->start(RouteDesignService::revision($revision, $actor), $actor, $data['version'] ?? null);

        return to_route('operator.routing.show', $revision)->with('success', '路线草稿已建立。');
    }

    public function save(Request $request, int $revision): RedirectResponse
    {
        $data = $request->validate(['token' => 'required|string|size:26', 'design' => 'required|array']);
        $actor = $request->user();
        $this->designs->save(RouteDesignService::revision($revision, $actor), $data['design'], $data['token'], $actor);

        return back()->with('success', '路线草稿已保存。');
    }

    public function discard(Request $request, int $revision): RedirectResponse
    {
        $data = $request->validate(['token' => 'required|string|size:26']);
        $actor = $request->user();
        $this->designs->discard(RouteDesignService::revision($revision, $actor), $data['token'], $actor);

        return to_route('operator.routing.show', $revision)->with('success', '路线草稿已删除。');
    }

    public function approve(Request $request, int $revision): RedirectResponse
    {
        $data = $request->validate(['token' => 'required|string|size:26', 'fingerprint' => 'required|string|size:64']);
        $actor = $request->user();
        $this->designs->approve(RouteDesignService::revision($revision, $actor), $data['token'], $data['fingerprint'], $actor);

        return back()->with('success', '工艺路线及工序 BOM 已完成质量确认。');
    }

    public function publish(Request $request, int $revision): RedirectResponse
    {
        $data = $request->validate(['token' => 'required|string|size:26']);
        $actor = $request->user();
        $version = $this->designs->publish(RouteDesignService::revision($revision, $actor), $data['token'], $actor);

        return to_route('operator.routing.show', ['revision' => $revision, 'version' => $version])->with('success', '工艺路线已发布。');
    }

    public function storeOperation(Request $request, int $revision): RedirectResponse
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::ENGINEER);
        RouteDesignService::revision($revision, $actor);
        $data = RouteDesignInput::operation($request->all());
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

        return back()->with('success', '工序模板已保存，可在其他产品路线中复用。');
    }

    private function reader(Request $request): array
    {
        $actor = $request->user();
        $engineer = Execution::can($actor, Execution::ENGINEER);
        abort_unless($engineer || Execution::can($actor, Execution::QUALITY), 403);

        return [$actor, $engineer];
    }
}
