<?php

namespace App\Services\Material;

use App\Enums\RevisionLifecycle;
use App\Models\BomItem;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Services\Execution\RouteDesignService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Resolves the multi-level semi-finished subassembly structure tree for a product,
 * plus reverse parent references ("used_in_parents") for subassemblies.
 *
 * Association sources (tenant-scoped, deduplicated per parent product):
 *  1. Template BOM lines (`bom_items`) referencing a manufactured `Material`
 *     (linked via `producing_process_template_id` or same-code `semi_finished` product)
 *     or directly referencing a `ProductType` (`bom_items.product_type_id`).
 *  2. Latest Route BOM (`execution_route_versions`, published or draft) referencing
 *     manufactured materials not already present in Template BOM.
 *  3. Preassembly stock feeders (`traveler.stock_feeders`) configured on the latest route.
 *  4. Formal ERP BOM snapshot (`execution_boms`) referencing manufactured materials not
 *     already present above.
 */
class ProductSubassemblyTreeService
{
    public const MAX_DEPTH = 10;

    /** @var array<int, array<string, mixed>> */
    private array $routeSummaryCache = [];

    /** @var array<int, ?ProcessTemplate> */
    private array $primaryTemplateCache = [];

    /**
     * Build the full subassembly tree payload for a product.
     *
     * @return array<string, mixed>
     */
    public function build(ProductType $product): array
    {
        $this->routeSummaryCache = [];
        $this->primaryTemplateCache = [];

        $tenantId = $product->tenant_id;
        $rootTemplate = $this->resolvePrimaryTemplate($product, null);
        $rootRoute = $this->productRouteSummary($product);

        $hasCycle = false;
        $maxDepth = 0;
        $totalCount = 0;
        $uniqueKeys = [];

        $children = $this->expandProduct(
            product: $product,
            preferredTemplate: $rootTemplate,
            parentQty: 1.0,
            depth: 1,
            visitedProducts: [(int) $product->id],
            visitedTemplates: $rootTemplate ? [(int) $rootTemplate->id] : [],
            hasCycle: $hasCycle,
            maxDepth: $maxDepth,
            totalCount: $totalCount,
            uniqueKeys: $uniqueKeys,
        );

        $usedInParents = $this->findUsedInParents($product, $tenantId);

        return [
            'root' => [
                'id' => (int) $product->id,
                'code' => $product->code,
                'name' => $product->name,
                'product_kind' => $product->product_kind ?? ProductType::KIND_FINISHED,
                'is_active' => (bool) $product->is_active,
                'unit_of_measure' => $product->unit_of_measure ?? 'pcs',
                'latest_revision_id' => $rootRoute['latest_revision_id'],
                'latest_revision_code' => $rootRoute['latest_revision_code'],
                'latest_revision_status' => $rootRoute['latest_revision_status'],
                'route_status' => $rootRoute['route_status'],
                'published_route_version' => $rootRoute['published_route_version'],
                'template_name' => $rootTemplate?->name,
                'template_version' => $rootTemplate?->version,
            ],
            'summary' => [
                'direct_count' => count($children),
                'total_count' => $totalCount,
                'unique_count' => count($uniqueKeys),
                'max_depth' => $maxDepth,
                'has_cycle' => $hasCycle,
            ],
            'children' => $children,
            'used_in_parents' => $usedInParents,
        ];
    }

    /**
     * @param  list<int>  $visitedProducts
     * @param  list<int>  $visitedTemplates
     * @param  array<string, true>  $uniqueKeys
     * @return list<array<string, mixed>>
     */
    private function expandProduct(
        ProductType $product,
        ?ProcessTemplate $preferredTemplate,
        float $parentQty,
        int $depth,
        array $visitedProducts,
        array $visitedTemplates,
        bool &$hasCycle,
        int &$maxDepth,
        int &$totalCount,
        array &$uniqueKeys,
    ): array {
        if ($depth > self::MAX_DEPTH) {
            return [];
        }

        $tenantId = $product->tenant_id;
        $rawLinks = $this->collectDirectSubassemblyLinks($product, $preferredTemplate, $tenantId);
        if ($rawLinks === []) {
            return [];
        }

        $nodes = [];
        foreach ($rawLinks as $link) {
            /** @var ?ProductType $childProduct */
            $childProduct = $link['product'];
            /** @var ?Material $material */
            $material = $link['material'];
            /** @var ?ProcessTemplate $childTemplate */
            $childTemplate = $link['producing_template'];

            $qtyPerUnit = round((float) $link['quantity_per_unit'], 4);
            $cumulativeQty = round($parentQty * $qtyPerUnit, 4);

            $childProductId = $childProduct ? (int) $childProduct->id : null;
            $childTemplateId = $childTemplate ? (int) $childTemplate->id : null;

            $cycleDetected = ($childProductId !== null && in_array($childProductId, $visitedProducts, true))
                || ($childTemplateId !== null && in_array($childTemplateId, $visitedTemplates, true));

            if ($cycleDetected) {
                $hasCycle = true;
            }

            $routeInfo = $childProduct ? $this->productRouteSummary($childProduct) : [
                'latest_revision_id' => null,
                'latest_revision_code' => null,
                'latest_revision_status' => null,
                'route_status' => 'none',
                'published_route_version' => null,
            ];

            if (! $childTemplate && $childProduct) {
                $childTemplate = $this->resolvePrimaryTemplate($childProduct, null);
                $childTemplateId = $childTemplate ? (int) $childTemplate->id : null;
            }

            $totalCount++;
            $maxDepth = max($maxDepth, $depth);
            $uniqueKey = $childProductId !== null
                ? 'p:'.$childProductId
                : ($material ? 'm:'.$material->id : 'code:'.($link['code'] ?? ''));
            $uniqueKeys[$uniqueKey] = true;

            $grandChildren = [];
            if (! $cycleDetected && $childProduct !== null && $depth < self::MAX_DEPTH) {
                $nextVisitedProducts = [...$visitedProducts, $childProductId];
                $nextVisitedTemplates = $childTemplateId !== null
                    ? [...$visitedTemplates, $childTemplateId]
                    : $visitedTemplates;

                $grandChildren = $this->expandProduct(
                    product: $childProduct,
                    preferredTemplate: $childTemplate,
                    parentQty: $cumulativeQty,
                    depth: $depth + 1,
                    visitedProducts: $nextVisitedProducts,
                    visitedTemplates: $nextVisitedTemplates,
                    hasCycle: $hasCycle,
                    maxDepth: $maxDepth,
                    totalCount: $totalCount,
                    uniqueKeys: $uniqueKeys,
                );
            }

            $nodes[] = [
                'key' => $uniqueKey.':'.$depth.':'.($link['source_type'] ?? 'bom').':'.count($nodes),
                'product_id' => $childProductId,
                'code' => $childProduct?->code ?? $material?->code ?? (string) $link['code'],
                'name' => $childProduct?->name ?? $material?->name ?? (string) $link['name'],
                'product_kind' => $childProduct?->product_kind ?? ProductType::KIND_SEMI_FINISHED,
                'is_active' => $childProduct ? (bool) $childProduct->is_active : (bool) ($material?->is_active ?? true),
                'unit_of_measure' => $link['unit_of_measure'] ?? $material?->unit_of_measure ?? $childProduct?->unit_of_measure ?? 'pcs',
                'material_id' => $material ? (int) $material->id : null,
                'tracking_type' => $material?->tracking_type,
                'supply_mode' => $link['supply_mode'],
                'quantity_per_unit' => $qtyPerUnit,
                'cumulative_quantity' => $cumulativeQty,
                'scrap_percentage' => round((float) ($link['scrap_percentage'] ?? 0), 2),
                'per' => $link['per'] ?? BomItem::PER_UNIT,
                'source_type' => $link['source_type'],
                'source_label' => $link['source_label'],
                'step_number' => $link['step_number'],
                'step_name' => $link['step_name'],
                'notes' => $link['notes'],
                'latest_revision_id' => $routeInfo['latest_revision_id'],
                'latest_revision_code' => $routeInfo['latest_revision_code'],
                'latest_revision_status' => $routeInfo['latest_revision_status'],
                'route_status' => $routeInfo['route_status'],
                'published_route_version' => $routeInfo['published_route_version'],
                'producing_template_name' => $childTemplate?->name,
                'producing_template_version' => $childTemplate?->version,
                'depth' => $depth,
                'cycle_detected' => $cycleDetected,
                'children' => $grandChildren,
            ];
        }

        return $nodes;
    }

    /**
     * Collect all direct subassembly references for $product from:
     *  - Primary Template BOM (`bom_items`)
     *  - Latest Revision Route BOM (`execution_route_versions`)
     *  - Latest Revision Preassembly Stock Feeders (`traveler.stock_feeders`)
     *  - Latest Revision Formal ERP BOM (`execution_boms`)
     *
     * Deduplicated by target product/material so the same subassembly is not shown twice.
     *
     * @return list<array<string, mixed>>
     */
    private function collectDirectSubassemblyLinks(
        ProductType $product,
        ?ProcessTemplate $preferredTemplate,
        ?int $tenantId,
    ): array {
        $links = [];
        $seen = [];

        $template = $this->resolvePrimaryTemplate($product, $preferredTemplate);
        if ($template) {
            $this->collectFromTemplateBom($template, $tenantId, $links, $seen);
        }

        $revision = $this->resolvePrimaryRevision($product);
        if ($revision) {
            $this->collectFromRouteAndErp($revision, $tenantId, $links, $seen);
        }

        return $links;
    }

    /**
     * @param  list<array<string, mixed>>  $links
     * @param  array<string, int>  $seen
     */
    private function collectFromTemplateBom(
        ProcessTemplate $template,
        ?int $tenantId,
        array &$links,
        array &$seen,
    ): void {
        $items = $template->bomItems()
            ->with([
                'material' => fn ($query) => $query->where('tenant_id', $tenantId)->with([
                    'producingTemplate' => fn ($templates) => $templates->where('tenant_id', $tenantId)->with([
                        'productType' => fn ($products) => $products->where('tenant_id', $tenantId),
                    ]),
                ]),
                'productType' => fn ($query) => $query->where('tenant_id', $tenantId),
                'templateStep' => fn ($query) => $query->where('process_template_id', $template->id)->select('id', 'step_number', 'name'),
            ])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            return;
        }

        $materialCodes = $items->pluck('material.code')->filter()->unique()->values()->all();
        $productsByCode = $materialCodes === []
            ? collect()
            : ProductType::where('tenant_id', $tenantId)
                ->whereIn('code', $materialCodes)
                ->get()
                ->keyBy('code');

        $productCodes = $items->pluck('productType.code')->filter()->unique()->values()->all();
        $manufacturedByCode = $productCodes === []
            ? collect()
            : Material::where('tenant_id', $tenantId)
                ->manufactured()
                ->whereIn('code', $productCodes)
                ->get()
                ->keyBy('code');

        $sourceLabel = "模板 BOM · {$template->name} V{$template->version}";

        foreach ($items as $item) {
            if ($item->product_type_id !== null && $item->productType !== null) {
                $childProduct = $item->productType;
                $material = $manufacturedByCode->get($childProduct->code);
                $dedupKey = $this->dedupKey($childProduct->id, $material?->id);
                if (isset($seen[$dedupKey])) {
                    continue;
                }
                $seen[$dedupKey] = count($links);

                $producingTemplate = null;
                if ($material?->producing_process_template_id) {
                    $producingTemplate = ProcessTemplate::where('tenant_id', $tenantId)
                        ->where('product_type_id', $childProduct->id)
                        ->find($material->producing_process_template_id);
                }

                $links[] = [
                    'product' => $childProduct,
                    'material' => $material,
                    'producing_template' => $producingTemplate,
                    'code' => $childProduct->code,
                    'name' => $childProduct->name,
                    'unit_of_measure' => $childProduct->unit_of_measure ?? $material?->unit_of_measure ?? 'pcs',
                    'quantity_per_unit' => $item->perUnitQuantity(),
                    'scrap_percentage' => (float) $item->scrap_percentage,
                    'per' => $item->per ?? BomItem::PER_UNIT,
                    'supply_mode' => $item->effectiveSupplyMode(),
                    'source_type' => 'template_bom_product',
                    'source_label' => $sourceLabel,
                    'step_number' => $item->templateStep?->step_number,
                    'step_name' => $item->templateStep?->name,
                    'notes' => $item->notes,
                ];

                continue;
            }

            if ($item->material_id !== null && $item->material !== null) {
                $material = $item->material;
                $producingTemplate = $material->producingTemplate;
                $childProduct = $producingTemplate?->productType;
                if (! $childProduct) {
                    $candidate = $productsByCode->get($material->code);
                    if ($candidate && ($candidate->isSemiFinished() || $material->is_manufactured)) {
                        $childProduct = $candidate;
                    }
                }

                if (! $material->is_manufactured && ! ($childProduct?->isSemiFinished())) {
                    continue;
                }

                $dedupKey = $this->dedupKey($childProduct?->id, $material->id);
                if (isset($seen[$dedupKey])) {
                    continue;
                }
                $seen[$dedupKey] = count($links);

                $links[] = [
                    'product' => $childProduct,
                    'material' => $material,
                    'producing_template' => $producingTemplate,
                    'code' => $material->code,
                    'name' => $material->name,
                    'unit_of_measure' => $material->unit_of_measure ?? $childProduct?->unit_of_measure ?? 'pcs',
                    'quantity_per_unit' => $item->perUnitQuantity(),
                    'scrap_percentage' => (float) $item->scrap_percentage,
                    'per' => $item->per ?? BomItem::PER_UNIT,
                    'supply_mode' => $item->effectiveSupplyMode(),
                    'source_type' => 'template_bom',
                    'source_label' => $sourceLabel,
                    'step_number' => $item->templateStep?->step_number,
                    'step_name' => $item->templateStep?->name,
                    'notes' => $item->notes,
                ];
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $links
     * @param  array<string, int>  $seen
     */
    private function collectFromRouteAndErp(
        ProductRevision $revision,
        ?int $tenantId,
        array &$links,
        array &$seen,
    ): void {
        $route = $this->latestRouteRow($revision->id);

        if ($route !== null) {
            $isDraft = (int) $route->version === 0;
            $snapshot = (! $isDraft && $route->frozen !== null)
                ? RouteDesignService::frozen($route)
                : ($route->definition !== null ? RouteDesignService::definition($route) : []);

            $steps = $snapshot['steps'] ?? [];
            $stepByKey = collect($steps)->keyBy($isDraft ? 'id' : 'number');

            $bomRows = $snapshot['bom'] ?? [];
            if ($bomRows !== []) {
                $sourceType = $isDraft ? 'route_draft_bom' : 'route_bom';
                $sourceLabel = "工艺路线 · {$revision->revision_code} ".($isDraft ? '草稿' : "V{$route->version}");
                $this->collectFromBomArray($bomRows, $stepByKey, $isDraft, $tenantId, $sourceType, $sourceLabel, $links, $seen);
            }

            // Preassembly stock_feeders configured on route steps.
            $feederEntries = [];
            foreach ($steps as $step) {
                foreach ($step['traveler']['stock_feeders'] ?? [] as $feeder) {
                    $code = trim((string) ($feeder['item_code'] ?? ''));
                    if ($code === '') {
                        continue;
                    }
                    $feederEntries[] = [
                        'code' => $code,
                        'revision' => $feeder['revision'] ?? null,
                        'quantity' => is_numeric($feeder['quantity'] ?? null) ? (float) $feeder['quantity'] : 1.0,
                        'step_number' => isset($step['number']) ? (int) $step['number'] : null,
                        'step_name' => $step['name'] ?? null,
                    ];
                }
            }

            if ($feederEntries !== []) {
                $codes = collect($feederEntries)->pluck('code')->unique()->values()->all();
                $products = ProductType::where('tenant_id', $tenantId)->whereIn('code', $codes)->get()->keyBy('code');
                $materials = Material::where('tenant_id', $tenantId)->manufactured()->whereIn('code', $codes)
                    ->with(['producingTemplate' => fn ($q) => $q->where('tenant_id', $tenantId)])
                    ->get()->keyBy('code');

                foreach ($feederEntries as $entry) {
                    $childProduct = $products->get($entry['code']);
                    if (! $childProduct) {
                        continue;
                    }
                    $material = $materials->get($entry['code']);
                    $dedupKey = $this->dedupKey($childProduct->id, $material?->id);
                    if (isset($seen[$dedupKey])) {
                        continue;
                    }
                    $seen[$dedupKey] = count($links);

                    $sourceLabel = "预装支线 · {$revision->revision_code}";
                    if ($entry['revision']) {
                        $sourceLabel .= " ({$entry['revision']})";
                    }

                    $links[] = [
                        'product' => $childProduct,
                        'material' => $material,
                        'producing_template' => $material?->producingTemplate,
                        'code' => $childProduct->code,
                        'name' => $childProduct->name,
                        'unit_of_measure' => $childProduct->unit_of_measure ?? 'pcs',
                        'quantity_per_unit' => $entry['quantity'],
                        'scrap_percentage' => 0.0,
                        'per' => BomItem::PER_UNIT,
                        'supply_mode' => BomItem::SUPPLY_FACTORY_BIND,
                        'source_type' => 'preassembly_feeder',
                        'source_label' => $sourceLabel,
                        'step_number' => $entry['step_number'],
                        'step_name' => $entry['step_name'],
                        'notes' => null,
                    ];
                }
            }
        }

        // Formal ERP BOM snapshot fallback.
        $erp = DB::table('execution_boms')->where('product_revision_id', $revision->id)->first();
        if ($erp !== null) {
            $erpRows = json_decode($erp->materials, true);
            if (is_array($erpRows) && $erpRows !== []) {
                $sourceLabel = "ERP BOM · {$revision->revision_code}";
                if (! empty($erp->source_ref)) {
                    $sourceLabel .= " ({$erp->source_ref})";
                }
                $this->collectFromBomArray($erpRows, collect(), false, $tenantId, 'erp_bom', $sourceLabel, $links, $seen);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $links
     * @param  array<string, int>  $seen
     */
    private function collectFromBomArray(
        array $rows,
        Collection $stepByKey,
        bool $isDraft,
        ?int $tenantId,
        string $sourceType,
        string $sourceLabel,
        array &$links,
        array &$seen,
    ): void {
        $materialIds = [];
        $codes = [];
        foreach ($rows as $row) {
            $id = TemplateBomSyncService::materialId($row);
            if ($id !== null) {
                $materialIds[] = $id;
            }
            if (! empty($row['code'])) {
                $codes[] = (string) $row['code'];
            }
        }

        $materialsById = $materialIds === []
            ? collect()
            : Material::where('tenant_id', $tenantId)
                ->whereIn('id', array_unique($materialIds))
                ->with([
                    'producingTemplate' => fn ($templates) => $templates->where('tenant_id', $tenantId)->with([
                        'productType' => fn ($products) => $products->where('tenant_id', $tenantId),
                    ]),
                ])
                ->get()
                ->keyBy('id');

        $allCodes = array_unique(array_merge($codes, $materialsById->pluck('code')->all()));
        $materialsByCode = $allCodes === []
            ? collect()
            : Material::where('tenant_id', $tenantId)
                ->whereIn('code', $allCodes)
                ->with([
                    'producingTemplate' => fn ($templates) => $templates->where('tenant_id', $tenantId)->with([
                        'productType' => fn ($products) => $products->where('tenant_id', $tenantId),
                    ]),
                ])
                ->get()
                ->keyBy('code');

        $productsByCode = $allCodes === []
            ? collect()
            : ProductType::where('tenant_id', $tenantId)
                ->whereIn('code', $allCodes)
                ->get()
                ->keyBy('code');

        foreach ($rows as $row) {
            $matId = TemplateBomSyncService::materialId($row);
            $material = $matId !== null ? $materialsById->get($matId) : null;
            if (! $material && ! empty($row['code'])) {
                $material = $materialsByCode->get((string) $row['code']);
            }
            if (! $material) {
                continue;
            }

            $producingTemplate = $material->producingTemplate;
            $childProduct = $producingTemplate?->productType;
            if (! $childProduct) {
                $candidate = $productsByCode->get($material->code);
                if ($candidate && ($candidate->isSemiFinished() || $material->is_manufactured)) {
                    $childProduct = $candidate;
                }
            }

            if (! $material->is_manufactured && ! ($childProduct?->isSemiFinished())) {
                continue;
            }

            $stepKey = $row[$isDraft ? 'step_id' : 'step'] ?? null;
            $step = $stepKey !== null ? $stepByKey->get($stepKey) : null;
            $stepNumber = $isDraft
                ? (isset($step['number']) ? (int) $step['number'] : (isset($row['step']) ? (int) $row['step'] : null))
                : (is_numeric($row['step'] ?? null) ? (int) $row['step'] : null);
            $stepName = $step['name'] ?? ($row['step_name'] ?? null);

            $qty = is_numeric($row['qty'] ?? null) ? (float) $row['qty'] : 1.0;
            if ($qty <= 0) {
                continue;
            }

            $dedupKey = $this->dedupKey($childProduct?->id, $material->id);
            if (isset($seen[$dedupKey])) {
                // Enrich missing step info from the route if Template BOM had no step assigned.
                $existingIndex = $seen[$dedupKey];
                if ($links[$existingIndex]['step_number'] === null && $stepNumber !== null) {
                    $links[$existingIndex]['step_number'] = $stepNumber;
                    $links[$existingIndex]['step_name'] = $stepName;
                }

                continue;
            }
            $seen[$dedupKey] = count($links);

            $supplyMode = filled($row['supply_mode'] ?? null)
                ? (string) $row['supply_mode']
                : BomService::defaultSupplyMode($row['capture_mode'] ?? $material->tracking_type);

            $links[] = [
                'product' => $childProduct,
                'material' => $material,
                'producing_template' => $producingTemplate,
                'code' => $material->code,
                'name' => $material->name,
                'unit_of_measure' => $material->unit_of_measure ?? $childProduct?->unit_of_measure ?? 'pcs',
                'quantity_per_unit' => $qty,
                'scrap_percentage' => 0.0,
                'per' => BomItem::PER_UNIT,
                'supply_mode' => $supplyMode,
                'source_type' => $sourceType,
                'source_label' => $sourceLabel,
                'step_number' => $stepNumber,
                'step_name' => $stepName,
                'notes' => null,
            ];
        }
    }

    /**
     * Find parent products (within the same tenant) that reference $product as a subassembly.
     *
     * @return list<array<string, mixed>>
     */
    private function findUsedInParents(ProductType $product, ?int $tenantId): array
    {
        $templateIds = $product->processTemplates()
            ->where('tenant_id', $tenantId)
            ->pluck('id')
            ->all();

        $materialIds = Material::where('tenant_id', $tenantId)
            ->where(function ($query) use ($product, $templateIds) {
                $query->where(function ($byCode) use ($product) {
                    $byCode->where('code', $product->code)->where('is_manufactured', true);
                });
                if ($templateIds !== []) {
                    $query->orWhereIn('producing_process_template_id', $templateIds);
                }
            })
            ->pluck('id')
            ->all();

        $bomRows = BomItem::query()
            ->where(function ($query) use ($product, $materialIds) {
                $query->where('product_type_id', $product->id);
                if ($materialIds !== []) {
                    $query->orWhereIn('material_id', $materialIds);
                }
            })
            ->whereHas('processTemplate', fn ($query) => $query
                ->where('tenant_id', $tenantId)
                ->where('product_type_id', '!=', $product->id)
                ->whereHas('productType', fn ($products) => $products->where('tenant_id', $tenantId)))
            ->with([
                'processTemplate' => fn ($query) => $query->where('tenant_id', $tenantId)->with([
                    'productType' => fn ($products) => $products->where('tenant_id', $tenantId),
                ]),
                'templateStep:id,step_number,name',
            ])
            ->get()
            ->sortByDesc(fn (BomItem $item) => [
                (int) ($item->processTemplate?->is_active ?? false),
                (int) ($item->processTemplate?->version ?? 0),
                $item->id,
            ]);

        $parents = [];
        $seenParentIds = [];

        foreach ($bomRows as $item) {
            $parentTemplate = $item->processTemplate;
            $parentProduct = $parentTemplate?->productType;
            if (! $parentProduct || isset($seenParentIds[$parentProduct->id])) {
                continue;
            }
            $seenParentIds[$parentProduct->id] = true;

            $parents[] = [
                'product_id' => (int) $parentProduct->id,
                'code' => $parentProduct->code,
                'name' => $parentProduct->name,
                'product_kind' => $parentProduct->product_kind ?? ProductType::KIND_FINISHED,
                'is_active' => (bool) $parentProduct->is_active,
                'quantity_per_unit' => round($item->perUnitQuantity(), 4),
                'unit_of_measure' => $product->unit_of_measure ?? 'pcs',
                'source_label' => "模板 BOM · {$parentTemplate->name} V{$parentTemplate->version}",
                'step_number' => $item->templateStep?->step_number,
                'step_name' => $item->templateStep?->name,
            ];
        }

        // Also scan latest published/draft routes of other products in this tenant for route BOM / stock_feeders references.
        if ($materialIds !== [] || $product->code !== '') {
            $otherRevisions = ProductRevision::query()
                ->where('product_type_id', '!=', $product->id)
                ->whereHas('productType', fn ($q) => $q->where('tenant_id', $tenantId))
                ->with('productType')
                ->orderByRaw('case when lifecycle_status = ? then 0 when lifecycle_status = ? then 1 else 2 end', [
                    RevisionLifecycle::Released->value,
                    RevisionLifecycle::Draft->value,
                ])
                ->orderByRaw('released_at is null')
                ->orderByDesc('released_at')
                ->orderByDesc('id')
                ->get()
                ->unique('product_type_id');

            $revisionIds = $otherRevisions->pluck('id')->all();
            if ($revisionIds !== []) {
                $routeRows = DB::table('execution_route_versions')
                    ->whereIn('product_revision_id', $revisionIds)
                    ->orderByRaw('case when version > 0 then 0 else 1 end')
                    ->orderByDesc('version')
                    ->get()
                    ->unique('product_revision_id')
                    ->keyBy('product_revision_id');

                foreach ($otherRevisions as $rev) {
                    $parentProduct = $rev->productType;
                    if (! $parentProduct || isset($seenParentIds[$parentProduct->id])) {
                        continue;
                    }
                    $route = $routeRows->get($rev->id);
                    if (! $route) {
                        continue;
                    }
                    $isDraft = (int) $route->version === 0;
                    $snapshot = (! $isDraft && $route->frozen !== null)
                        ? RouteDesignService::frozen($route)
                        : ($route->definition !== null ? RouteDesignService::definition($route) : []);
                    $steps = $snapshot['steps'] ?? [];
                    $stepByKey = collect($steps)->keyBy($isDraft ? 'id' : 'number');

                    $matchedQty = null;
                    $matchedStepNo = null;
                    $matchedStepName = null;
                    $matchedSource = null;

                    foreach ($snapshot['bom'] ?? [] as $row) {
                        $rowMatId = TemplateBomSyncService::materialId($row);
                        $rowCode = isset($row['code']) ? (string) $row['code'] : null;
                        if (($rowMatId !== null && in_array($rowMatId, $materialIds, true))
                            || ($rowCode !== null && $rowCode === $product->code)) {
                            $matchedQty = is_numeric($row['qty'] ?? null) ? (float) $row['qty'] : 1.0;
                            $stepKey = $row[$isDraft ? 'step_id' : 'step'] ?? null;
                            $step = $stepKey !== null ? $stepByKey->get($stepKey) : null;
                            $matchedStepNo = $isDraft
                                ? (isset($step['number']) ? (int) $step['number'] : null)
                                : (is_numeric($row['step'] ?? null) ? (int) $row['step'] : null);
                            $matchedStepName = $step['name'] ?? ($row['step_name'] ?? null);
                            $matchedSource = "工艺路线 · {$rev->revision_code} ".($isDraft ? '草稿' : "V{$route->version}");
                            break;
                        }
                    }

                    if ($matchedSource === null) {
                        foreach ($steps as $step) {
                            foreach ($step['traveler']['stock_feeders'] ?? [] as $feeder) {
                                if (($feeder['item_code'] ?? null) === $product->code) {
                                    $matchedQty = is_numeric($feeder['quantity'] ?? null) ? (float) $feeder['quantity'] : 1.0;
                                    $matchedStepNo = isset($step['number']) ? (int) $step['number'] : null;
                                    $matchedStepName = $step['name'] ?? null;
                                    $matchedSource = "预装支线 · {$rev->revision_code}";
                                    break 2;
                                }
                            }
                        }
                    }

                    if ($matchedSource !== null) {
                        $seenParentIds[$parentProduct->id] = true;
                        $parents[] = [
                            'product_id' => (int) $parentProduct->id,
                            'code' => $parentProduct->code,
                            'name' => $parentProduct->name,
                            'product_kind' => $parentProduct->product_kind ?? ProductType::KIND_FINISHED,
                            'is_active' => (bool) $parentProduct->is_active,
                            'quantity_per_unit' => round((float) $matchedQty, 4),
                            'unit_of_measure' => $product->unit_of_measure ?? 'pcs',
                            'source_label' => $matchedSource,
                            'step_number' => $matchedStepNo,
                            'step_name' => $matchedStepName,
                        ];
                    }
                }
            }
        }

        usort($parents, fn (array $a, array $b) => strcmp($a['code'], $b['code']));

        return $parents;
    }

    private function resolvePrimaryTemplate(ProductType $product, ?ProcessTemplate $preferred): ?ProcessTemplate
    {
        if ($preferred !== null && $preferred->tenant_id === $product->tenant_id && (int) $preferred->product_type_id === (int) $product->id) {
            return $preferred;
        }

        $productId = (int) $product->id;
        if (array_key_exists($productId, $this->primaryTemplateCache)) {
            return $this->primaryTemplateCache[$productId];
        }

        $templates = $product->processTemplates()
            ->where('tenant_id', $product->tenant_id)
            ->withCount('bomItems')
            ->orderByDesc('is_active')
            ->orderByDesc('version')
            ->orderByDesc('id')
            ->get();

        if ($templates->isEmpty()) {
            return $this->primaryTemplateCache[$productId] = null;
        }

        $primaryRevision = $this->resolvePrimaryRevision($product);
        if ($primaryRevision?->process_template_id) {
            $revTemplate = $templates->firstWhere('id', $primaryRevision->process_template_id);
            if ($revTemplate && ($revTemplate->bom_items_count > 0 || $templates->every(fn ($t) => $t->bom_items_count === 0))) {
                return $this->primaryTemplateCache[$productId] = $revTemplate;
            }
        }

        $activeWithBom = $templates->first(fn ($t) => $t->is_active && $t->bom_items_count > 0);
        if ($activeWithBom) {
            return $this->primaryTemplateCache[$productId] = $activeWithBom;
        }

        return $this->primaryTemplateCache[$productId] = $templates->first(fn ($t) => $t->is_active) ?? $templates->first();
    }

    private function resolvePrimaryRevision(ProductType $product): ?ProductRevision
    {
        return ProductRevision::where('product_type_id', $product->id)
            ->orderByRaw('case when lifecycle_status = ? then 0 when lifecycle_status = ? then 1 else 2 end', [
                RevisionLifecycle::Released->value,
                RevisionLifecycle::Draft->value,
            ])
            ->orderByRaw('released_at is null')
            ->orderByDesc('released_at')
            ->orderByDesc('id')
            ->first();
    }

    private function latestRouteRow(int $revisionId): ?object
    {
        return DB::table('execution_route_versions')
            ->where('product_revision_id', $revisionId)
            ->orderByRaw('case when version > 0 then 0 else 1 end')
            ->orderByDesc('version')
            ->first();
    }

    /**
     * @return array{latest_revision_id: ?int, latest_revision_code: ?string, latest_revision_status: ?string, route_status: string, published_route_version: ?int}
     */
    private function productRouteSummary(ProductType $product): array
    {
        $id = (int) $product->id;
        if (isset($this->routeSummaryCache[$id])) {
            return $this->routeSummaryCache[$id];
        }

        $revisions = ProductRevision::where('product_type_id', $id)
            ->orderByRaw('case when lifecycle_status = ? then 0 when lifecycle_status = ? then 1 else 2 end', [
                RevisionLifecycle::Released->value,
                RevisionLifecycle::Draft->value,
            ])
            ->orderByRaw('released_at is null')
            ->orderByDesc('released_at')
            ->orderByDesc('id')
            ->get(['id', 'revision_code', 'lifecycle_status']);

        $primary = $revisions->first();
        $revisionIds = $revisions->pluck('id')->all();

        $publishedVersion = null;
        $hasDraft = false;

        if ($revisionIds !== []) {
            $publishedVersion = DB::table('execution_route_versions')
                ->whereIn('product_revision_id', $revisionIds)
                ->where('version', '>', 0)
                ->max('version');

            if ($publishedVersion === null) {
                $hasDraft = DB::table('execution_route_versions')
                    ->whereIn('product_revision_id', $revisionIds)
                    ->where('version', 0)
                    ->exists();
            }
        }

        return $this->routeSummaryCache[$id] = [
            'latest_revision_id' => $primary ? (int) $primary->id : null,
            'latest_revision_code' => $primary?->revision_code,
            'latest_revision_status' => $primary?->lifecycle_status?->value,
            'route_status' => $publishedVersion !== null ? 'published' : ($hasDraft ? 'draft' : 'none'),
            'published_route_version' => $publishedVersion !== null ? (int) $publishedVersion : null,
        ];
    }

    private function dedupKey(?int $productId, ?int $materialId): string
    {
        return $productId !== null ? 'p:'.$productId : 'm:'.$materialId;
    }
}
