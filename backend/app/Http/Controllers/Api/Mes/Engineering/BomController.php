<?php

namespace App\Http\Controllers\Api\Mes\Engineering;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Engineering\BomImportRequest;
use App\Http\Requests\Api\Mes\Engineering\BomItemRequest;
use App\Http\Requests\Api\Mes\Engineering\EmptyRequest;
use App\Http\Requests\Api\Mes\Engineering\EngineeringEndpoint as Api;
use App\Http\Requests\Api\Mes\Engineering\ListRequest;
use App\Http\Requests\Api\Mes\Engineering\MaterialRequest;
use App\Models\BomItem;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Services\Erp\BomImportService;
use App\Services\Execution\Execution;
use App\Services\Execution\RouteDesignService;
use App\Services\Import\SpreadsheetReader;
use App\Services\Material\BomExplosionService;
use App\Services\Material\BomService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BomController extends Controller
{
    public function __construct(private BomService $bom, private BomExplosionService $explosion) {}

    public function materials(ListRequest $request): JsonResponse
    {
        $query = Material::where('tenant_id', $request->user()->tenant_id)->orderBy('code')->orderBy('id');

        return Api::page($request->paginate($request->filter($query)), $this->material(...));
    }

    public function materialStore(MaterialRequest $request): JsonResponse
    {
        $data = $request->validated();
        $material = Material::create([
            ...$data, 'tenant_id' => $request->user()->tenant_id, 'unit_of_measure' => $data['unit_of_measure'] ?? 'pcs',
        ]);

        return Api::ok($this->material($material->refresh()), 201);
    }

    public function index(ListRequest $request, ProcessTemplate $template): JsonResponse
    {
        $query = $this->items($template)
            ->when($request->filled('template_step_id'), fn ($rows) => $rows->where('template_step_id', $request->validated('template_step_id')))
            ->when($request->filled('q'), function ($rows) use ($request, $template) {
                $term = '%'.$request->validated('q').'%';
                $search = fn ($components) => $components->where('tenant_id', $template->tenant_id)
                    ->where(fn ($names) => $names->whereLike('code', $term)->orWhereLike('name', $term));
                $rows->where(fn ($items) => $items->whereHas('material', $search)->orWhereHas('productType', $search));
            });
        $page = $request->paginate($query);
        $revisions = $template->productRevisions()->where('product_type_id', $template->product_type_id)
            ->orderBy('id')->pluck('revision_code', 'id');
        $erp = DB::table('execution_boms')->whereIn('product_revision_id', $revisions->keys())->orderBy('product_revision_id')->get();
        $trial = DB::table('execution_route_versions')->whereIn('product_revision_id', $revisions->keys())->where('source', 'trial')
            ->when(! Execution::can($request->user(), Execution::ENGINEER) && ! Execution::can($request->user(), Execution::QUALITY),
                fn ($routes) => $routes->where('version', '>', 0))
            ->orderBy('product_revision_id')->orderByDesc('version')->get();

        return Api::ok([
            'source' => 'template', 'label' => 'Editable template BOM',
            'bom_items' => $page->getCollection()->map($this->item(...)),
            'execution_boms' => $erp->map(fn ($row) => [
                'revision_id' => $row->product_revision_id, 'revision_code' => $revisions[$row->product_revision_id],
                'source' => 'erp', 'label' => 'Formal ERP BOM snapshot', 'read_only' => true,
                'source_ref' => $row->source_ref, 'snapshot_at' => $row->snapshot_at,
                'rows' => json_decode($row->materials, true, 512, JSON_THROW_ON_ERROR),
            ]),
            'trial_route_boms' => $trial->map(fn ($row) => [
                'revision_id' => $row->product_revision_id, 'revision_code' => $revisions[$row->product_revision_id],
                'source' => 'trial', 'label' => 'Trial route BOM', 'version' => $row->version,
                'rows' => $row->version > 0 ? RouteDesignService::frozen($row)['bom'] : (RouteDesignService::definition($row)['bom'] ?? []),
            ]),
        ], extra: ['meta' => Api::pagination($page)]);
    }

    public function store(BomItemRequest $request, ProcessTemplate $template): JsonResponse
    {
        return DB::transaction(function () use ($request, $template) {
            $locked = $this->lockTemplate($request, $template);
            $item = $this->bom->addItem($locked, $request->validated());

            return Api::ok($this->item($this->items($locked)->findOrFail($item->id)), 201);
        });
    }

    public function update(BomItemRequest $request, ProcessTemplate $template, BomItem $item): JsonResponse
    {
        return DB::transaction(function () use ($request, $template, $item) {
            $locked = $this->lockTemplate($request, $template);
            $item = $locked->bomItems()->lockForUpdate()->findOrFail($item->id);
            $data = $request->validated();
            if (isset($data['material_id'])) {
                $data['product_type_id'] = null;
            }
            if (isset($data['product_type_id'])) {
                $data['material_id'] = null;
            }
            $this->bom->updateItem($item, $data);

            return Api::ok($this->item($this->items($locked)->findOrFail($item->id)));
        });
    }

    public function destroy(EmptyRequest $request, ProcessTemplate $template, BomItem $item): JsonResponse
    {
        return DB::transaction(function () use ($request, $template, $item) {
            $locked = $this->lockTemplate($request, $template);
            $this->bom->removeItem($locked->bomItems()->lockForUpdate()->findOrFail($item->id));

            return Api::ok(['id' => $item->id, 'deleted' => true]);
        });
    }

    public function previewImport(BomImportRequest $request, SpreadsheetReader $reader, ?ProcessTemplate $template = null): JsonResponse
    {
        $template ??= $this->templates($request)->findOrFail($request->validated('template_id'));
        $rows = $request->parsedRows($reader);
        $preview = $this->mapImport($template, $rows);
        $canImport = ! collect($preview)->contains('action', 'error');
        $expires = now()->addMinutes(20);
        $token = $canImport ? (string) Str::ulid() : null;
        if ($token !== null) {
            Cache::store('file')->put($this->previewKey($request, $token), [
                'template_id' => $template->id, 'rows' => $rows, 'mapped' => $preview,
                'before' => $this->snapshot($template),
            ], $expires);
        }

        return Api::ok([
            'token' => $token, 'expires_at' => $token ? $expires->toAtomString() : null,
            'template_id' => $template->id, 'rows' => $preview, 'can_import' => $canImport,
        ]);
    }

    public function commitImport(BomImportRequest $request, BomImportService $import, ?ProcessTemplate $template = null): JsonResponse
    {
        $token = $request->validated('token');
        $previews = Cache::store('file');
        $receipts = Api::receipts();
        $previewKey = $this->previewKey($request, $token);
        $templateId = $template?->id ?? $request->validated('template_id');
        $key = $request->validated('idempotency_key') ?? $token;
        $digest = hash('sha256', Execution::json([$token, $templateId]));
        $receiptKey = 'mes-engineering-bom-receipt:'.hash('sha256', Execution::json([
            $request->user()->tenant_id, $request->user()->id, $request->path(), $key,
        ]));

        try {
            return $receipts->lock($receiptKey.':lock', 60)->block(5, function () use ($request, $import, $previews, $receipts, $previewKey, $receiptKey, $digest, $templateId) {
                $receipt = $receipts->get($receiptKey);
                if ($receipt !== null) {
                    if (! hash_equals($receipt['digest'], $digest)) {
                        return Api::error(409, 'IDEMPOTENCY_MISMATCH', 'This key has already committed a different import.');
                    }
                    $this->templates($request)->findOrFail($receipt['template_id']);

                    return Api::ok($receipt['result']);
                }
                $preview = $previews->get($previewKey);
                if (! $preview || ($templateId !== null && $preview['template_id'] !== (int) $templateId)) {
                    return $this->stalePreview();
                }

                $response = DB::transaction(function () use ($request, $import, $preview, $receipts, $receiptKey, $digest) {
                    $template = $this->templates($request)->lockForUpdate()->findOrFail($preview['template_id']);
                    $mapped = $this->mapImport($template, $preview['rows'], true);
                    if ($preview['before'] !== $this->snapshot($template) || $preview['mapped'] !== $mapped) {
                        return $this->stalePreview();
                    }
                    $result = $this->applyImport($template, $mapped, $import);
                    $receipts->put($receiptKey, [
                        'digest' => $digest, 'template_id' => $template->id, 'result' => $result,
                    ], now()->addDay());

                    return Api::ok($result);
                });
                if ($response->isSuccessful()) {
                    $previews->forget($previewKey);
                }

                return $response;
            });
        } catch (LockTimeoutException) {
            return Api::error(409, 'STATE_CONFLICT', 'The import is already being committed. Retry with the same key.');
        }
    }

    private function mapImport(ProcessTemplate $template, array $rows, bool $lock = false): array
    {
        $codes = array_column(array_column($rows, 'values'), 'material_code');
        $materials = Material::where('tenant_id', $template->tenant_id)->active()->whereIn('code', $codes)
            ->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('code');
        $existing = $template->bomItems()->whereIn('material_id', $materials->pluck('id'))->get()->keyBy('material_id');
        $steps = $template->steps()->pluck('id')->all();
        $productCode = $template->productType->code;
        $seen = [];

        return array_map(function (array $row) use ($template, $materials, $existing, $steps, $productCode, &$seen) {
            $data = $row['values'];
            $errors = $row['errors'];
            $item = null;
            $action = 'error';
            if ($errors === []) {
                $code = $data['material_code'];
                $material = $materials->get($code);
                if (! $material) {
                    $errors['material_code'][] = 'Select an active material in this organization.';
                } elseif (isset($seen[$code])) {
                    $errors['material_code'][] = 'This material appears more than once in the import.';
                } elseif ($this->explosion->wouldCreateCycle($template, $material)) {
                    $errors['material_code'][] = 'This material would create a circular BOM.';
                }
                $seen[$code] = true;
                if (($data['product_type_code'] ?? $productCode) !== $productCode
                    || (int) ($data['process_template_version'] ?? $template->version) !== $template->version) {
                    $errors['product_type_code'][] = 'The row must belong to the selected product and template version.';
                }
                if (isset($data['template_step_id']) && ! in_array((int) $data['template_step_id'], $steps, true)) {
                    $errors['template_step_id'][] = 'Select a step in the chosen process template.';
                }
                if ($errors === []) {
                    $previous = $existing->get($material->id);
                    $action = $previous ? 'update' : 'create';
                    $item = [
                        'material_id' => $material->id, 'material_code' => $code, 'product_type_id' => null,
                        'quantity_per_unit' => $data['quantity_per_unit'],
                        'scrap_percentage' => (float) ($data['scrap_percentage'] ?? $previous?->scrap_percentage ?? $material->default_scrap_percentage ?? 0),
                        'sort_order' => (int) ($data['sort_order'] ?? $previous?->sort_order ?? $row['row'] - 2),
                        'notes' => $data['notes'] ?? $previous?->notes,
                        'per' => $data['per'] ?? $previous?->per ?? BomItem::PER_UNIT,
                        'consumed_at' => $data['consumed_at'] ?? $previous?->consumed_at ?? 'start',
                        'template_step_id' => isset($data['template_step_id']) ? (int) $data['template_step_id'] : $previous?->template_step_id,
                    ];
                }
            }

            return ['row' => $row['row'], 'action' => $action, 'item' => $item, 'errors' => $errors];
        }, $rows);
    }

    private function applyImport(ProcessTemplate $template, array $mapped, BomImportService $import): array
    {
        $components = array_column($mapped, 'item');

        // The ERP importer resolves by code. Preflight its lookups against the
        // preview's exact IDs, including standalone accounts without TenantScope.
        $product = $template->productType;
        $productMatch = $product->newQuery()->where('code', $product->code)->first();
        $templateMatch = ProcessTemplate::where('product_type_id', $product->id)->where('version', $template->version)->first();
        if ($productMatch?->id !== $product->id || $templateMatch?->id !== $template->id) {
            throw ValidationException::withMessages(['template_id' => 'The selected template could not be resolved for import.']);
        }
        foreach ($components as $component) {
            $material = Material::where('code', $component['material_code'])->first();
            if ($material?->id !== $component['material_id'] || $material->tenant_id !== $template->tenant_id) {
                throw ValidationException::withMessages(['file' => 'An imported material code does not resolve unambiguously in this organization.']);
            }
        }

        $report = $import->import([[
            'product_type_code' => $product->code,
            'process_template_version' => $template->version,
            'components' => $components,
        ]], 'merge');
        if ($report['errors'] !== [] || $report['imported'] + $report['updated'] !== 1) {
            throw ValidationException::withMessages(['file' => 'The selected BOM could not be imported.']);
        }
        $ids = array_column($components, 'material_id');
        $rows = $template->bomItems()->whereIn('material_id', $ids)->get()->keyBy('material_id');
        foreach ($components as $component) {
            $item = $rows->get($component['material_id']);
            if (! $item) {
                throw ValidationException::withMessages(['file' => 'The imported BOM no longer matches the preview.']);
            }
            $this->bom->updateItem($item, [
                'per' => $component['per'], 'consumed_at' => $component['consumed_at'], 'template_step_id' => $component['template_step_id'],
            ]);
        }
        $counts = collect($mapped)->pluck('action')->countBy();

        return [
            'created' => $counts->get('create', 0), 'updated' => $counts->get('update', 0),
            'items' => $this->items($template)->whereIn('material_id', $ids)->get()->map($this->item(...)),
        ];
    }

    private function templates(Request $request): Builder
    {
        $tenant = $request->user()->tenant_id;

        return ProcessTemplate::where('tenant_id', $tenant)
            ->whereHas('productType', fn ($products) => $products->where('tenant_id', $tenant));
    }

    private function lockTemplate(Request $request, ProcessTemplate $template): ProcessTemplate
    {
        return $this->templates($request)->lockForUpdate()->findOrFail($template->id);
    }

    private function items(ProcessTemplate $template): Builder
    {
        return $template->bomItems()->getQuery()->with([
            'material' => fn ($materials) => $materials->where('tenant_id', $template->tenant_id),
            'productType' => fn ($products) => $products->where('tenant_id', $template->tenant_id),
        ])->orderBy('sort_order')->orderBy('id');
    }

    private function snapshot(ProcessTemplate $template): string
    {
        $rows = $template->bomItems()->orderBy('id')->get()->map(fn (BomItem $item) => $item->only([
            'id', 'material_id', 'product_type_id', 'template_step_id', 'quantity_per_unit', 'per', 'scrap_percentage',
            'consumed_at', 'sort_order', 'notes',
        ]));

        return hash('sha256', Execution::json($rows->all()));
    }

    private function previewKey(Request $request, string $token): string
    {
        return 'mes-engineering-bom-preview:'.hash('sha256', Execution::json([$request->user()->tenant_id, $request->user()->id, $token]));
    }

    private function stalePreview(): JsonResponse
    {
        return Api::error(409, 'STALE_PREVIEW', 'The BOM preview expired or its inputs changed. Preview the file again.');
    }

    private function item(BomItem $item): array
    {
        return $item->only('id', 'process_template_id', 'template_step_id', 'quantity_per_unit', 'per', 'consumed_at', 'sort_order', 'notes') + [
            'material_id' => $item->material?->id, 'material' => $item->material?->only('id', 'code', 'name'),
            'product_type_id' => $item->productType?->id, 'product_type' => $item->productType?->only('id', 'code', 'name'),
            'scrap_percentage' => (float) $item->scrap_percentage,
        ];
    }

    private function material(Material $material): array
    {
        return $material->only('id', 'code', 'name', 'description', 'material_type_id', 'unit_of_measure', 'tracking_type', 'is_active');
    }
}
