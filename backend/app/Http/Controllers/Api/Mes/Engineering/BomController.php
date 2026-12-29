<?php

namespace App\Http\Controllers\Api\Mes\Engineering;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Engineering\BomImportRequest;
use App\Http\Requests\Api\Mes\Engineering\BomItemRequest;
use App\Http\Requests\Api\Mes\Engineering\BomSnapshotSyncRequest;
use App\Http\Requests\Api\Mes\Engineering\EmptyRequest;
use App\Http\Requests\Api\Mes\Engineering\EngineeringEndpoint as Api;
use App\Http\Requests\Api\Mes\Engineering\ListRequest;
use App\Http\Requests\Api\Mes\Engineering\MaterialRequest;
use App\Models\BomItem;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Services\Erp\BomImportService;
use App\Services\Execution\Execution;
use App\Services\Import\SpreadsheetReader;
use App\Services\Material\BomExplosionService;
use App\Services\Material\BomService;
use App\Services\Material\ManufacturedMaterialService;
use App\Services\Material\TemplateBomSyncService;
use App\Support\TabRegistry;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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
        $trackingType = $request->query('tracking_type');
        if (in_array($trackingType, ['none', 'batch', 'serial'], true)) {
            $query->where('tracking_type', $trackingType);
        }
        $intakeMode = $request->validated('default_intake_mode');
        if ($intakeMode === 'default') {
            $query->whereNull('default_intake_mode');
        } elseif (in_array($intakeMode, Material::INTAKE_MODES, true)) {
            $query->where('default_intake_mode', $intakeMode);
        }
        $typeId = $request->query('material_type_id');
        if ($typeId === '0' || $typeId === 0) {
            $query->whereNull('material_type_id');
        } elseif (is_numeric($typeId) && (int) $typeId > 0) {
            $query->where('material_type_id', (int) $typeId);
        }

        return Api::page($request->paginate($request->filter($query)), $this->material(...));
    }

    public function materialStore(MaterialRequest $request, ManufacturedMaterialService $manufactured): JsonResponse
    {
        return DB::transaction(function () use ($request, $manufactured) {
            $data = $request->validated();
            $material = new Material([
                ...$data, 'tenant_id' => $request->user()->tenant_id, 'unit_of_measure' => $data['unit_of_measure'] ?? 'pcs',
            ]);
            $manufactured->save($material);

            return Api::ok($this->material($material->refresh()), 201);
        }, 3);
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

        return Api::page($request->paginate($query), $this->item(...));
    }

    public function snapshots(ProcessTemplate $template): JsonResponse
    {
        $revisions = $template->productRevisions()->where('product_type_id', $template->product_type_id)
            ->orderBy('id')->pluck('revision_code', 'id');
        $erp = DB::table('execution_boms')->whereIn('product_revision_id', $revisions->keys())->orderBy('product_revision_id')->get()
            ->map(fn ($row) => [
                'revision_id' => $row->product_revision_id, 'revision_code' => $revisions[$row->product_revision_id],
                'source' => 'erp', 'label' => 'Formal ERP BOM snapshot', 'read_only' => true,
                'source_ref' => $row->source_ref, 'snapshot_at' => $row->snapshot_at,
                'rows' => json_decode($row->materials, true, 512, JSON_THROW_ON_ERROR),
            ]);
        $trial = DB::table('execution_route_versions')->whereIn('product_revision_id', $revisions->keys())->where('source', 'trial')
            ->orderBy('product_revision_id')->orderByDesc('version')->get()
            ->map(fn ($row) => [
                'revision_id' => $row->product_revision_id, 'revision_code' => $revisions[$row->product_revision_id],
                'source' => 'trial', 'label' => 'Trial route BOM', 'version' => $row->version,
                'rows' => TemplateBomSyncService::trialRows($row),
            ]);

        $ids = $erp->concat($trial)->pluck('rows')->collapse()->map(TemplateBomSyncService::materialId(...))->filter()->unique();
        $materials = Material::where('tenant_id', $template->tenant_id)->whereIn('id', $ids)
            ->get(['id', 'code', 'name', 'tracking_type'])->keyBy('id');
        $enrich = function (array $snapshot) use ($materials) {
            $snapshot['rows'] = array_map(function (array $row) use ($materials) {
                $material = $materials->get(TemplateBomSyncService::materialId($row));

                return [
                    ...$row, 'code' => $row['code'] ?? $material?->code, 'name' => $row['name'] ?? $material?->name,
                    'tracking_type' => $material?->tracking_type ?? $row['tracking_type'] ?? null,
                ];
            }, $snapshot['rows']);

            return $snapshot;
        };

        return Api::ok(['execution_boms' => $erp->map($enrich), 'trial_route_boms' => $trial->map($enrich)]);
    }

    public function syncFromSnapshot(BomSnapshotSyncRequest $request, TemplateBomSyncService $sync, ProcessTemplate $template): JsonResponse
    {
        $actor = $request->user();
        abort_unless(Execution::can($actor, Execution::ENGINEER)
            || ($actor->can(TabRegistry::permission('product_engineering')) && Execution::can($actor, Execution::QUALITY)), 403);
        $data = $request->validated();

        return DB::transaction(function () use ($request, $sync, $template, $data) {
            $locked = $this->lockTemplate($request, $template);
            try {
                $revision = $locked->productRevisions()->where('product_type_id', $locked->product_type_id)->findOrFail($data['revision_id']);
            } catch (ModelNotFoundException $exception) {
                // Distinguish a mismatched local version without disclosing another tenant's revisions.
                if (ProductRevision::whereKey($data['revision_id'])->whereHas('productType', fn ($products) => $products->where('tenant_id', $locked->tenant_id))->exists()) {
                    throw ValidationException::withMessages(['revision_id' => '所选产品版本未关联当前工艺模板。']);
                }
                throw $exception;
            }
            $result = $sync->syncFromSnapshot($locked, $revision, $data['source'], $data['version'] ?? null, $data['mode'] ?? 'merge');

            return Api::ok($result + ['items' => $this->items($locked)->get()->map($this->item(...))->all()]);
        });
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
            if (array_key_exists('template_step_id', $data)) {
                $extra = $item->extra_data ?? [];
                unset($extra['snapshot_steps']);
                $data['extra_data'] = $extra ?: null;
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
            'template_id' => $template->id, 'can_import' => $canImport,
            'rows' => array_map(fn ($row) => [...$row, 'errors' => (object) $row['errors']], $preview),
        ]);
    }

    public function commitImport(BomImportRequest $request, BomImportService $import, ?ProcessTemplate $template = null): JsonResponse
    {
        $token = $request->validated('token');
        $previews = Cache::store('file');
        $previewKey = $this->previewKey($request, $token);
        $templateId = $template?->id ?? $request->validated('template_id');
        $key = $request->validated('idempotency_key') ?? $token;
        $digest = hash('sha256', Execution::json([$token, $templateId]));
        $receiptKey = hash('sha256', Execution::json([
            $request->user()->tenant_id, $request->user()->id, $request->path(), $key,
        ]));

        try {
            return Cache::store('database')->lock('mes-bom-import:'.$receiptKey, 60)->block(5, function () use ($request, $import, $previews, $previewKey, $receiptKey, $digest, $templateId, $token) {
                $receipt = DB::table('mes_bom_import_commits')->where('receipt_key', $receiptKey)->first();
                if ($receipt !== null) {
                    if (! hash_equals($receipt->digest, $digest)) {
                        return Api::error(409, 'IDEMPOTENCY_MISMATCH', 'This key has already committed a different import.');
                    }
                    $this->templates($request)->findOrFail($receipt->process_template_id);

                    return Api::ok(json_decode($receipt->result, true, 512, JSON_THROW_ON_ERROR));
                }
                $preview = $previews->get($previewKey);
                if (! $preview || ($templateId !== null && $preview['template_id'] !== (int) $templateId)) {
                    return $this->stalePreview();
                }

                $response = DB::transaction(function () use ($request, $import, $preview, $receiptKey, $digest, $token) {
                    $template = $this->templates($request)->lockForUpdate()->findOrFail($preview['template_id']);
                    if (DB::table('mes_bom_import_commits')->where('preview_token', $token)->exists()
                        || $preview['before'] !== $this->snapshot($template)) {
                        return $this->stalePreview();
                    }
                    $mapped = $this->mapImport($template, $preview['rows'], true);
                    if ($preview['mapped'] !== $mapped) {
                        return $this->stalePreview();
                    }
                    $result = $this->applyImport($template, $mapped, $import);
                    DB::table('mes_bom_import_commits')->insert([
                        'receipt_key' => $receiptKey, 'digest' => $digest, 'process_template_id' => $template->id,
                        'preview_token' => $token, 'result' => Execution::json($result), 'committed_at' => now(),
                    ]);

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
        $values = array_column($rows, 'values');
        $materials = Material::where('tenant_id', $template->tenant_id)->active()->whereIn('code', array_column($values, 'material_code'))
            ->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('code');
        $products = ProductType::where('tenant_id', $template->tenant_id)->active()->whereIn('code', array_column($values, 'component_product_code'))
            ->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('code');
        $existing = $template->bomItems()->get()->keyBy(fn (BomItem $item) => $this->componentKey($item->material_id, $item->product_type_id));
        $steps = $template->steps()->pluck('id', 'step_number');
        $productCode = $template->productType->code;
        $seen = [];

        return array_map(function (array $row) use ($template, $materials, $products, $existing, $steps, $productCode, $lock, &$seen) {
            $data = $row['values'];
            $errors = $row['errors'];
            $item = null;
            $action = 'error';
            if ($errors === []) {
                $material = isset($data['material_code']) ? $materials->get($data['material_code']) : null;
                $product = isset($data['component_product_code']) ? $products->get($data['component_product_code']) : null;
                $componentField = isset($data['material_code']) ? 'material_code' : 'component_product_code';
                $key = $this->componentKey($material?->id, $product?->id);
                if (! $material && ! $product) {
                    $errors[$componentField][] = '请选择当前组织内有效的物料或子产品编码。';
                } elseif (isset($seen[$key])) {
                    $errors[$componentField][] = '此组件在导入文件中重复出现。';
                } elseif ($material && $this->bom->wouldCreateMaterialCycle($template, $material, $lock)) {
                    $errors['material_code'][] = '此物料会导致 BOM 循环引用。';
                } elseif ($product && $product->id === $template->product_type_id) {
                    $errors['component_product_code'][] = '产品不能作为自身的组件。';
                } elseif ($product && $this->bom->wouldCreateProductCycle($template, $product->id, $lock)) {
                    $errors['component_product_code'][] = '此子产品会导致 BOM 循环引用。';
                }
                if ($material || $product) {
                    $seen[$key] = true;
                }
                if (($data['product_type_code'] ?? $productCode) !== $productCode
                    || (int) ($data['process_template_version'] ?? $template->version) !== $template->version) {
                    $errors['product_type_code'][] = '此行须对应所选产品及模板版本。';
                }
                $stepId = isset($data['template_step_id']) ? (int) $data['template_step_id'] : null;
                if ($stepId !== null && ! $steps->containsStrict($stepId)) {
                    $errors['template_step_id'][] = '请选择当前工艺模板中的工序。';
                }
                if (isset($data['step_number'])) {
                    $numberedStep = $steps->get((int) $data['step_number']);
                    if ($numberedStep === null || ($stepId !== null && $stepId !== $numberedStep)) {
                        $errors['step_number'][] = '请选择与当前工艺模板工序匹配的编号。';
                    }
                    $stepId = $numberedStep;
                }
                if ($errors === []) {
                    $previous = $existing->get($key);
                    $action = $previous ? 'update' : 'create';
                    $item = [
                        'material_id' => $material?->id, 'product_type_id' => $product?->id,
                        'quantity_per_unit' => $data['quantity_per_unit'],
                        'scrap_percentage' => (float) ($data['scrap_percentage'] ?? $previous?->scrap_percentage ?? $material->default_scrap_percentage ?? 0),
                        'sort_order' => (int) ($data['sort_order'] ?? $previous?->sort_order ?? $row['row'] - 2),
                        'notes' => $data['notes'] ?? $previous?->notes,
                        'per' => $data['per'] ?? BomItem::PER_UNIT,
                        'consumed_at' => $data['consumed_at'] ?? $previous?->consumed_at ?? 'start',
                        'supply_mode' => array_key_exists('supply_mode', $data) ? $data['supply_mode'] : $previous?->supply_mode,
                        'template_step_id' => $stepId ?? $previous?->template_step_id,
                    ];
                }
            }

            return ['row' => $row['row'], 'action' => $action, 'item' => $item, 'errors' => $errors];
        }, $rows);
    }

    private function applyImport(ProcessTemplate $template, array $mapped, BomImportService $import): array
    {
        $ids = $import->mergeResolved($template, array_column($mapped, 'item'));
        $counts = collect($mapped)->pluck('action')->countBy();

        return [
            'created' => $counts->get('create', 0), 'updated' => $counts->get('update', 0),
            'items' => $this->items($template)->whereKey($ids)->get()->map($this->item(...))->all(),
        ];
    }

    private function componentKey(?int $materialId, ?int $productId): string
    {
        return $materialId === null ? 'product:'.$productId : 'material:'.$materialId;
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
            'templateStep' => fn ($steps) => $steps->where('process_template_id', $template->id)->select('id', 'step_number', 'name'),
        ])->orderBy('sort_order')->orderBy('id');
    }

    private function snapshot(ProcessTemplate $template): string
    {
        $rows = $template->bomItems()->orderBy('id')->get()->map(fn (BomItem $item) => $item->only([
            'id', 'material_id', 'product_type_id', 'template_step_id', 'quantity_per_unit', 'per', 'scrap_percentage',
            'consumed_at', 'supply_mode', 'sort_order', 'notes',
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
        return $item->only('id', 'process_template_id', 'template_step_id', 'quantity_per_unit', 'per', 'consumed_at', 'supply_mode', 'sort_order', 'notes') + [
            'template_step' => $item->templateStep?->only('id', 'step_number', 'name'),
            'snapshot_steps' => $item->extra_data['snapshot_steps'] ?? [],
            'effective_supply_mode' => $item->effectiveSupplyMode(),
            'material_id' => $item->material?->id, 'material' => $item->material?->only('id', 'code', 'name', 'tracking_type', 'unit_of_measure'),
            'product_type_id' => $item->productType?->id, 'product_type' => $item->productType?->only('id', 'code', 'name', 'unit_of_measure'),
            'scrap_percentage' => (float) $item->scrap_percentage,
        ];
    }

    private function material(Material $material): array
    {
        return $material->only(
            'id', 'code', 'name', 'description', 'material_type_id', 'unit_of_measure', 'tracking_type',
            'default_intake_mode', 'is_active', 'is_manufactured', 'producing_process_template_id',
        ) + ['default_scrap_percentage' => (float) $material->default_scrap_percentage];
    }
}
