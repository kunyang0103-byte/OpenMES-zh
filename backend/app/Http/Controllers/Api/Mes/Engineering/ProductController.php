<?php

namespace App\Http\Controllers\Api\Mes\Engineering;

use App\Enums\RevisionLifecycle;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Engineering\EmptyRequest;
use App\Http\Requests\Api\Mes\Engineering\EngineeringEndpoint as Api;
use App\Http\Requests\Api\Mes\Engineering\ListRequest;
use App\Http\Requests\Api\Mes\Engineering\ProductRequest;
use App\Http\Requests\Api\Mes\Engineering\ProductSubassemblyTreeRequest;
use App\Http\Requests\Api\Mes\Engineering\QuickStartRequest;
use App\Http\Requests\Api\Mes\Engineering\RevisionRequest;
use App\Http\Requests\Api\Mes\Engineering\TemplateRequest;
use App\Models\BomItem;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\WorkOrder;
use App\Services\Execution\RouteDesignService;
use App\Services\Material\ManufacturedMaterialService;
use App\Services\Material\ProductSubassemblyTreeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    public function __construct(private readonly ManufacturedMaterialService $manufactured) {}

    public function index(ListRequest $request): JsonResponse
    {
        $query = $this->products($request)->orderBy('code')->orderBy('id')
            ->when($request->validated('product_kind'), fn ($rows, $kind) => $rows->where('product_kind', $kind));
        $page = $request->paginate($request->filter($query));
        $counts = ProductRevision::whereIn('product_type_id', $page->getCollection()->modelKeys())
            ->pluck('product_type_id')->countBy();

        $codes = $page->getCollection()->filter->isSemiFinished()->pluck('code');
        $materials = $codes->isEmpty() ? collect() : Material::where('tenant_id', $request->user()->tenant_id)
            ->manufactured()->whereIn('code', $codes)->get()->keyBy('code');

        return Api::page($page, fn (ProductType $product) => $this->product($product, $counts->get($product->id, 0), $materials));
    }

    public function store(ProductRequest $request): JsonResponse
    {
        return $this->writeUnique(function () use ($request) {
            $product = ProductType::create([
                ...$request->validated(), 'unit_of_measure' => $request->validated('unit_of_measure') ?? 'pcs',
                'tenant_id' => $request->user()->tenant_id,
            ]);
            $this->manufactured->sync($product, $request->user());

            return Api::ok($this->product($this->products($request)->findOrFail($product->id)), 201);
        });
    }

    public function quickStart(QuickStartRequest $request, RouteDesignService $routes): JsonResponse
    {
        $actor = $request->user();
        // EngineeringEndpoint already checked the product-engineering grant.
        $data = $request->validated();

        return DB::transaction(function () use ($routes, $actor, $data) {
            $product = ProductType::where('tenant_id', $actor->tenant_id)->where('code', $data['code'])->lockForUpdate()->first();
            if (! $product && ($data['reuse_existing_product'] ?? false) && blank($data['name'] ?? null)) {
                throw ValidationException::withMessages(['code' => '请选择本组织内已有且已启用的产品。']);
            }
            if ($product && (! ($data['reuse_existing_product'] ?? false) || ! $product->is_active)) {
                return Api::error(409, 'STATE_CONFLICT', '请使用新的产品编码，或勾选复用已启用的现有产品。');
            }
            $product ??= ProductType::create([
                'tenant_id' => $actor->tenant_id, 'code' => $data['code'], 'name' => $data['name'],
                'product_kind' => $data['product_kind'] ?? ProductType::KIND_FINISHED,
                'unit_of_measure' => $data['unit_of_measure'] ?? 'pcs', 'description' => $data['description'] ?? null, 'is_active' => true,
            ]);
            if ($this->revisions($product)->where('revision_code', $data['revision_code'])->exists()) {
                return Api::error(409, 'STATE_CONFLICT', '该产品下已存在相同版本号。');
            }
            $template = $product->processTemplates()->create([
                'tenant_id' => $actor->tenant_id, 'name' => $data['template_name'] ?? $product->name,
                'version' => (int) $product->processTemplates()->withTrashed()->max('version') + 1, 'is_active' => true,
            ]);
            $this->manufactured->sync($product, $actor, $template);
            $revision = ProductRevision::create([
                'product_type_id' => $product->id, 'process_template_id' => $template->id, 'revision_code' => $data['revision_code'],
                'lifecycle_status' => RevisionLifecycle::Released, 'released_at' => now(), 'released_by_id' => $actor->id,
            ]);
            $lineId = isset($data['line_id']) ? (int) $data['line_id'] : null;
            if (isset($data['blueprint'])) {
                $routes->applyBlueprint($revision, $actor, $data['blueprint'], $lineId);
            } else {
                $routes->start($revision, $actor, null, $lineId);
            }

            return Api::ok([
                'product' => $this->product($product), 'template' => $this->template($template),
                'revision' => $this->revision($revision), 'route_revision_id' => $revision->id,
            ], 201);
        }, 3);
    }

    public function show(Request $request, ProductType $product): JsonResponse
    {
        $row = $this->products($request)->findOrFail($product->id);

        return Api::ok($this->product($row) + [
            'revisions' => $this->revisions($product)->with('processTemplate')->get()->map($this->revision(...)),
        ]);
    }

    public function subassemblyTree(
        ProductSubassemblyTreeRequest $request,
        ProductType $product,
        ProductSubassemblyTreeService $tree,
    ): JsonResponse {
        $row = ProductType::where('tenant_id', $request->user()->tenant_id)->findOrFail($product->id);
        $revisionId = $request->validated('revision_id');
        $selectedRevision = $revisionId !== null
            ? ProductRevision::where('product_type_id', $row->id)->findOrFail((int) $revisionId)
            : null;

        return Api::ok($tree->build($row, $selectedRevision));
    }

    public function update(ProductRequest $request, ProductType $product): JsonResponse
    {
        $data = $request->validated();
        if (array_key_exists('unit_of_measure', $data) && $data['unit_of_measure'] === null) {
            $data['unit_of_measure'] = 'pcs';
        }

        return $this->writeUnique(function () use ($request, $product, $data) {
            $product = ProductType::where('tenant_id', $request->user()->tenant_id)->lockForUpdate()->findOrFail($product->id);
            $previousCode = $product->isSemiFinished() ? $product->code : null;
            $product->update($data);
            $this->manufactured->sync($product, $request->user(), previousCode: $previousCode);

            return Api::ok($this->product($this->products($request)->findOrFail($product->id)));
        });
    }

    private function writeUnique(callable $write): JsonResponse
    {
        try {
            return DB::transaction($write, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => ['该产品编码已存在。']]);
        }
    }

    public function destroy(EmptyRequest $request, ProductType $product): JsonResponse
    {
        return DB::transaction(function () use ($product, $request) {
            $product = ProductType::where('tenant_id', $request->user()->tenant_id)->lockForUpdate()->findOrFail($product->id);
            $revisions = ProductRevision::withTrashed()
                ->where('product_type_id', $product->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $templates = ProcessTemplate::withTrashed()
                ->where('product_type_id', $product->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $revisionIds = $revisions->modelKeys();
            $templateIds = $templates->modelKeys();

            if ($this->hasProtectedProductReferences($product, $revisions, $revisionIds, $templateIds)) {
                return Api::error(409, 'STATE_CONFLICT', '该产品已关联工单、已发布工艺路线、正式执行BOM、库存/销售记录或被其他产品引用，无法直接删除，请改为停用产品以保留历史追溯。');
            }

            if ($revisionIds !== []) {
                $this->deleteDraftRouteMedia($revisionIds);
                DB::table('execution_route_versions')->whereIn('product_revision_id', $revisionIds)->where('version', 0)->delete();
                DB::table('mes_route_save_receipts')->whereIn('product_revision_id', $revisionIds)->delete();
            }
            if ($templateIds !== []) {
                DB::table('mes_bom_import_commits')->whereIn('process_template_id', $templateIds)->delete();
            }
            $product->lines()->detach();
            $revisions->whereNull('deleted_at')->each->delete();
            $templates->whereNull('deleted_at')->each->delete();
            $product->delete();

            return Api::ok(['id' => $product->id, 'deleted' => true]);
        });
    }

    private function hasProtectedProductReferences(ProductType $product, Collection $revisions, array $revisionIds, array $templateIds): bool
    {
        return WorkOrder::withTrashed()->where('product_type_id', $product->id)->exists()
            || ($revisionIds !== [] && WorkOrder::withTrashed()->whereIn('product_revision_id', $revisionIds)->exists())
            || ($templateIds !== [] && DB::table('work_order_boms')->whereIn('process_template_id', $templateIds)->exists())
            || ($revisionIds !== [] && DB::table('execution_releases')->whereIn('product_revision_id', $revisionIds)->exists())
            || ($revisionIds !== [] && DB::table('execution_preassembly_batches')->whereIn('product_revision_id', $revisionIds)->exists())
            || ($revisionIds !== [] && DB::table('execution_substitute_approvals')->whereIn('product_revision_id', $revisionIds)->exists())
            || $revisions->contains(fn (ProductRevision $revision) => $revision->lifecycle_status === RevisionLifecycle::Obsolete)
            || ($revisionIds !== [] && DB::table('execution_route_versions')->whereIn('product_revision_id', $revisionIds)->where('version', '>', 0)->exists())
            || ($revisionIds !== [] && DB::table('execution_boms')->whereIn('product_revision_id', $revisionIds)->exists())
            || ($revisionIds !== [] && DB::table('execution_recipes')->whereIn('product_revision_id', $revisionIds)->exists())
            || BomItem::where('product_type_id', $product->id)->exists()
            || ($templateIds !== [] && Material::withTrashed()->whereIn('producing_process_template_id', $templateIds)->exists())
            || DB::table('warehouse_stocks')->where('product_type_id', $product->id)->exists()
            || DB::table('stock_document_lines')->where('product_type_id', $product->id)->exists()
            || DB::table('execution_sales_lines')->where('product_type_id', $product->id)->exists()
            || DB::table('subassemblies')->where('product_type_id', $product->id)->whereNull('deleted_at')->exists();
    }

    private function deleteDraftRouteMedia(array $revisionIds): void
    {
        $media = DB::table('execution_route_sop_media')->whereIn('product_revision_id', $revisionIds)->get(['id', 'disk', 'path']);
        if ($media->isEmpty()) {
            return;
        }

        DB::table('execution_route_sop_media')->whereIn('id', $media->pluck('id'))->delete();
        $files = $media->map(fn ($row) => ['disk' => $row->disk, 'path' => $row->path])->uniqueStrict();
        DB::afterCommit(function () use ($files) {
            foreach ($files as $file) {
                if (! DB::table('execution_route_sop_media')->where($file)->exists()) {
                    Storage::disk($file['disk'])->delete($file['path']);
                }
            }
        });
    }

    public function toggle(EmptyRequest $request, ProductType $product): JsonResponse
    {
        return DB::transaction(function () use ($request, $product) {
            $product = $this->products($request)->lockForUpdate()->findOrFail($product->id);
            $product->update(['is_active' => ! $product->is_active]);

            return Api::ok($this->product($product));
        });
    }

    public function revisionIndex(ListRequest $request, ProductType $product): JsonResponse
    {
        $query = $this->revisions($product)->with('processTemplate')
            ->when($request->filled('q'), fn ($rows) => $rows->whereLike('revision_code', '%'.$request->validated('q').'%'))
            ->when($request->filled('lifecycle_status'), fn ($rows) => $rows->where('lifecycle_status', $request->validated('lifecycle_status')));

        return Api::page($request->paginate($query), $this->revision(...));
    }

    public function revisionShow(ProductRevision $revision): JsonResponse
    {
        return Api::ok($this->revision($revision));
    }

    public function revisionStore(RevisionRequest $request, ProductType $product): JsonResponse
    {
        return DB::transaction(function () use ($request, $product) {
            $product = ProductType::where('tenant_id', $request->user()->tenant_id)->lockForUpdate()->findOrFail($product->id);
            if (! $product->is_active) {
                return Api::error(409, 'STATE_CONFLICT', 'Activate the product before creating a revision.');
            }
            $data = $request->validated();
            $this->lockTemplateReference($product, $data['process_template_id'] ?? null);
            $revision = ProductRevision::create([
                ...$data, 'product_type_id' => $product->id, 'lifecycle_status' => RevisionLifecycle::Draft,
            ]);

            return Api::ok($this->revision($revision), 201);
        });
    }

    public function revisionUpdate(RevisionRequest $request, ProductRevision $revision): JsonResponse
    {
        return $this->editRevision($request, $revision, false);
    }

    public function associate(RevisionRequest $request, ProductRevision $revision): JsonResponse
    {
        return $this->editRevision($request, $revision, true);
    }

    private function editRevision(RevisionRequest $request, ProductRevision $revision, bool $associate): JsonResponse
    {
        return DB::transaction(function () use ($request, $revision, $associate) {
            $data = $request->validated();
            $this->lockTemplateReference($revision->productType, $data['process_template_id'] ?? null);
            $revision = $this->lockRevision($request, $revision);
            if (! $revision->isDraft() || ($associate && $revision->process_template_id !== null
                && $revision->process_template_id !== (int) $data['process_template_id'])) {
                return Api::error(409, 'STATE_CONFLICT', 'Only draft revisions can be edited, and association requires an unassigned draft.');
            }
            $revision->fill($data);
            if ($revision->effective_from && $revision->effective_to && $revision->effective_from->gt($revision->effective_to)) {
                throw ValidationException::withMessages(['effective_to' => 'The effective end date must be on or after the start date.']);
            }
            $revision->save();

            return Api::ok($this->revision($revision));
        });
    }

    public function release(EmptyRequest $request, ProductRevision $revision): JsonResponse
    {
        return DB::transaction(function () use ($request, $revision) {
            $revision = $this->lockRevision($request, $revision);
            if (! $revision->isDraft()) {
                return Api::error(409, 'STATE_CONFLICT', '仅草稿状态的产品版本可以发布。');
            }
            if (! $revision->productType->is_active || ! $this->revisionTemplate($revision)?->is_active) {
                throw ValidationException::withMessages(['process_template_id' => '需要关联已启用的产品和对应的启用工艺模板。']);
            }
            $revision->update([
                'lifecycle_status' => RevisionLifecycle::Released, 'released_at' => now(), 'released_by_id' => $request->user()->id,
            ]);

            return Api::ok($this->revision($revision));
        });
    }

    public function obsolete(EmptyRequest $request, ProductRevision $revision): JsonResponse
    {
        return DB::transaction(function () use ($request, $revision) {
            $revision = $this->lockRevision($request, $revision);
            if (! $revision->isReleased()) {
                return Api::error(409, 'STATE_CONFLICT', 'Only released revisions can be made obsolete.');
            }
            if (RouteDesignService::versions($revision->id)->where('version', 0)->exists()) {
                return Api::error(409, 'STATE_CONFLICT', 'Discard or publish the current route draft before obsoleting the revision.');
            }
            $revision->update(['lifecycle_status' => RevisionLifecycle::Obsolete, 'obsolete_at' => now()]);

            return Api::ok($this->revision($revision));
        });
    }

    public function templateIndex(ListRequest $request, ProductType $product): JsonResponse
    {
        $query = $product->processTemplates()->getQuery()->where('tenant_id', $product->tenant_id)
            ->with('steps')->orderByDesc('version')->orderBy('id')
            ->when($request->filled('q'), fn ($rows) => $rows->whereLike('name', '%'.$request->validated('q').'%'));

        return Api::page($request->paginate($request->filter($query, search: false)), $this->template(...));
    }

    public function templateStore(TemplateRequest $request, ProductType $product): JsonResponse
    {
        return DB::transaction(function () use ($request, $product) {
            $product = ProductType::where('tenant_id', $request->user()->tenant_id)->lockForUpdate()->findOrFail($product->id);
            if (! $product->is_active) {
                return Api::error(409, 'STATE_CONFLICT', 'Activate the product before creating a template.');
            }
            $latest = $product->processTemplates()->withTrashed()->max('version') ?? 0;
            $data = $request->validated();
            $version = $data['version'] ?? ($latest + 1);
            if ($version <= $latest) {
                return Api::error(409, 'STATE_CONFLICT', 'Use a template version greater than the existing versions.');
            }

            $template = $product->processTemplates()->create([
                ...$data, 'version' => $version, 'tenant_id' => $product->tenant_id, 'is_active' => $data['is_active'] ?? true,
            ]);
            $this->manufactured->sync($product, $request->user(), $template);

            return Api::ok($this->template($template), 201);
        }, 3);
    }

    public function templateShow(ProcessTemplate $template): JsonResponse
    {
        return Api::ok($this->template($template));
    }

    public function templateUpdate(TemplateRequest $request, ProcessTemplate $template): JsonResponse
    {
        return $this->editTemplate($template, $request->validated());
    }

    public function templateToggle(EmptyRequest $request, ProcessTemplate $template): JsonResponse
    {
        return $this->editTemplate($template, null);
    }

    private function editTemplate(ProcessTemplate $template, ?array $data): JsonResponse
    {
        return DB::transaction(function () use ($template, $data) {
            $template = ProcessTemplate::where('tenant_id', $template->tenant_id)->lockForUpdate()->findOrFail($template->id);
            $data ??= ['is_active' => ! $template->is_active];
            if (isset($data['version']) && (int) $data['version'] !== $template->version) {
                return Api::error(409, 'STATE_CONFLICT', 'A template version number cannot be changed.');
            }
            // Producer assignment holds a shared lock on this template until the material is saved.
            if ($template->is_active && ! ($data['is_active'] ?? true)
                && Material::where('tenant_id', $template->tenant_id)->active()->manufactured()
                    ->where('producing_process_template_id', $template->id)->exists()) {
                throw ValidationException::withMessages(['is_active' => '该模板仍关联启用的自制半成品，请先解除关联或停用对应物料。']);
            }
            $template->update($data);

            return Api::ok($this->template($template));
        }, 3);
    }

    private function products(Request $request): Builder
    {
        $tenant = $request->user()->tenant_id;

        return ProductType::where('tenant_id', $tenant)
            ->with(['processTemplates' => fn ($rows) => $rows->where('tenant_id', $tenant)->active()
                ->orderByDesc('version')->orderBy('id')->select(['id', 'product_type_id', 'name', 'version', 'is_active'])])
            ->addSelect([
                'published_route_version' => DB::table('execution_route_versions as versions')->select('versions.version')
                    ->join('product_revisions as revisions', 'revisions.id', '=', 'versions.product_revision_id')
                    ->whereColumn('revisions.product_type_id', 'product_types.id')->whereNull('revisions.deleted_at')
                    ->where('versions.version', '>', 0)->orderByDesc('versions.version')->limit(1),
            ]);
    }

    private function revisions(ProductType $product): Builder
    {
        return ProductRevision::where('product_type_id', $product->id)->with('productType')->orderBy('revision_code')->orderBy('id');
    }

    private function lockRevision(Request $request, ProductRevision $revision): ProductRevision
    {
        return ProductRevision::whereHas('productType', fn ($p) => $p->where('tenant_id', $request->user()->tenant_id))
            ->lockForUpdate()->findOrFail($revision->id);
    }

    private function lockTemplateReference(ProductType $product, ?int $templateId): void
    {
        if ($templateId !== null && ! $product->processTemplates()->where('tenant_id', $product->tenant_id)
            ->active()->lockForUpdate()->find($templateId)) {
            throw ValidationException::withMessages(['process_template_id' => 'Select an active process template for this product.']);
        }
    }

    private function revisionTemplate(ProductRevision $revision): ?ProcessTemplate
    {
        $template = $revision->processTemplate;

        return $template && $template->tenant_id === $revision->productType->tenant_id
            && $template->product_type_id === $revision->product_type_id ? $template : null;
    }

    private function product(ProductType $product, ?int $revisionCount = null, ?Collection $materials = null): array
    {
        $material = null;
        if ($product->isSemiFinished()) {
            $material = $materials !== null ? $materials->get($product->code)
                : Material::where('tenant_id', $product->tenant_id)->manufactured()->where('code', $product->code)->first();
        }

        return $product->only('id', 'code', 'name', 'description', 'unit_of_measure', 'is_active', 'product_kind') + [
            'manufactured_material' => $material?->only('id', 'code', 'name', 'tracking_type', 'producing_process_template_id'),
            'revisions_count' => $revisionCount ?? $this->revisions($product)->count(),
            'active_templates_count' => $product->processTemplates->count(),
            'active_templates' => $product->processTemplates->map(fn ($template) => $template->only('id', 'name', 'version', 'is_active')),
            'published_route_version' => $product->published_route_version === null ? null : (int) $product->published_route_version,
            'has_published_route' => $product->published_route_version !== null,
        ];
    }

    private function revision(ProductRevision $revision): array
    {
        return $revision->only('id', 'product_type_id', 'revision_code', 'description', 'change_reason', 'external_ref') + [
            'process_template_id' => $this->revisionTemplate($revision)?->id,
            'lifecycle_status' => $revision->lifecycle_status->value,
            'effective_from' => $revision->effective_from?->toDateString(),
            'effective_to' => $revision->effective_to?->toDateString(),
            'released_at' => $revision->released_at?->toAtomString(),
            'obsolete_at' => $revision->obsolete_at?->toAtomString(),
        ];
    }

    private function template(ProcessTemplate $template): array
    {
        $template->loadMissing('steps.workstation.line');

        return $template->only('id', 'product_type_id', 'name', 'version', 'is_active') + [
            'steps' => $template->steps->map(fn ($step) => [
                ...$step->only('id', 'name'),
                'number' => $step->step_number,
                'workstation_id' => $step->workstation?->line && $step->workstation->line->tenant_id === $template->tenant_id
                    ? $step->workstation->id : null,
            ]),
        ];
    }
}
