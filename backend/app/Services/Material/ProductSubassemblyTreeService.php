<?php

namespace App\Services\Material;

use App\Enums\RevisionLifecycle;
use App\Models\BomItem;
use App\Models\Material;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\RouteGraph;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Resolves the multi-level semi-finished subassembly structure tree for a product,
 * plus reverse parent references ("used_in_parents") for subassemblies.
 *
 * Strictly uses execution routes (`execution_route_versions`) as the single source of truth:
 *  - Published route (`version > 0`, `frozen`): reads `frozen.bom` and `frozen.steps[*].traveler.stock_feeders`.
 *  - Draft route (`version = 0`, `definition`, fallback when a revision has no published route):
 *    reads `definition.bom` (hydrating `source = 'erp'` assignments by `key` from `execution_boms.materials`)
 *    and `definition.steps[*].actions[*].parallel_preassembly`.
 *  - Never queries template management BOM (`bom_items`) and never falls back to standalone `execution_boms`
 *    when a revision has no route.
 */
class ProductSubassemblyTreeService
{
    public const MAX_DEPTH = 10;

    /** @var array<int, array<string, mixed>> */
    private array $revisionContextCache = [];

    /**
     * Build the full subassembly tree payload for a product.
     *
     * @return array<string, mixed>
     */
    public function build(ProductType $product, ?ProductRevision $requestedRevision = null): array
    {
        $this->revisionContextCache = [];

        $tenantId = $product->tenant_id;
        $context = $this->productRevisionContext($product);

        $selectedRevision = $requestedRevision ?? $context['default_revision'];
        $selectedMeta = $selectedRevision
            ? ($context['meta_by_id'][(int) $selectedRevision->id] ?? $this->buildSingleRevisionMeta($selectedRevision, $context['default_revision']?->id))
            : null;

        $rootRoute = $selectedRevision ? $this->effectiveRouteRow((int) $selectedRevision->id) : null;
        $sourceRouteVersion = $rootRoute !== null ? (int) $rootRoute->version : null;
        $sourceRouteIsDraft = $rootRoute !== null && $sourceRouteVersion === 0;

        $hasCycle = false;
        $maxDepth = 0;
        $totalCount = 0;
        $uniqueKeys = [];

        $children = $this->expandProduct(
            product: $product,
            preferredRevision: $selectedRevision,
            preloadedRoute: $rootRoute,
            parentQty: 1.0,
            depth: 1,
            visitedProducts: [(int) $product->id],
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
                'latest_revision_id' => $selectedMeta['id'] ?? null,
                'latest_revision_code' => $selectedMeta['code'] ?? null,
                'latest_revision_status' => $selectedMeta['lifecycle_status'] ?? null,
                'route_status' => $selectedMeta['route_status'] ?? 'none',
                'published_route_version' => $selectedMeta['published_route_version'] ?? null,
                'source_revision_id' => $rootRoute !== null && $selectedRevision !== null ? (int) $selectedRevision->id : null,
                'source_revision_code' => $rootRoute !== null && $selectedRevision !== null ? $selectedRevision->revision_code : null,
                'source_route_version' => $sourceRouteVersion,
                'source_route_is_draft' => $sourceRouteIsDraft,
            ],
            'selected_revision' => $selectedMeta,
            'available_revisions' => $context['available_revisions'],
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
     * @param  array<string, true>  $uniqueKeys
     * @return list<array<string, mixed>>
     */
    private function expandProduct(
        ProductType $product,
        ?ProductRevision $preferredRevision,
        ?object $preloadedRoute,
        float $parentQty,
        int $depth,
        array $visitedProducts,
        bool &$hasCycle,
        int &$maxDepth,
        int &$totalCount,
        array &$uniqueKeys,
    ): array {
        if ($depth > self::MAX_DEPTH) {
            return [];
        }

        $tenantId = $product->tenant_id;
        $revision = $preferredRevision;
        if ($revision === null) {
            $revision = $this->productRevisionContext($product)['default_revision'];
        }
        if ($revision === null) {
            return [];
        }

        $route = $preloadedRoute ?? $this->effectiveRouteRow((int) $revision->id);
        if ($route === null) {
            return [];
        }

        $rawLinks = $this->collectFromRoute($revision, $route, $tenantId);
        if ($rawLinks === []) {
            return [];
        }

        $nodes = [];
        foreach ($rawLinks as $link) {
            /** @var ?ProductType $childProduct */
            $childProduct = $link['product'];
            /** @var ?Material $material */
            $material = $link['material'];
            /** @var ?ProductRevision $childPreferredRevision */
            $childPreferredRevision = $link['preferred_revision'];

            $qtyPerUnit = round((float) $link['quantity_per_unit'], 4);
            $cumulativeQty = round($parentQty * $qtyPerUnit, 4);
            $childProductId = $childProduct ? (int) $childProduct->id : null;

            $cycleDetected = $childProductId !== null && in_array($childProductId, $visitedProducts, true);
            if ($cycleDetected) {
                $hasCycle = true;
            }

            $childRevision = null;
            $routeInfo = [
                'latest_revision_id' => null,
                'latest_revision_code' => null,
                'latest_revision_status' => null,
                'route_status' => 'none',
                'published_route_version' => null,
            ];

            if ($childProduct !== null) {
                $childContext = $this->productRevisionContext($childProduct);
                if ($childPreferredRevision !== null && (int) $childPreferredRevision->product_type_id === (int) $childProduct->id) {
                    $childRevision = $childPreferredRevision;
                } else {
                    $childRevision = $childContext['default_revision'];
                }

                if ($childRevision !== null) {
                    $childMeta = $childContext['meta_by_id'][(int) $childRevision->id]
                        ?? $this->buildSingleRevisionMeta($childRevision, $childContext['default_revision']?->id);
                    $routeInfo = [
                        'latest_revision_id' => $childMeta['id'],
                        'latest_revision_code' => $childMeta['code'],
                        'latest_revision_status' => $childMeta['lifecycle_status'],
                        'route_status' => $childMeta['route_status'],
                        'published_route_version' => $childMeta['published_route_version'],
                    ];
                }
            }

            $totalCount++;
            $maxDepth = max($maxDepth, $depth);
            $uniqueKey = $childProductId !== null
                ? 'p:'.$childProductId
                : ($material ? 'm:'.$material->id : 'code:'.($link['code'] ?? ''));
            $uniqueKeys[$uniqueKey] = true;

            $grandChildren = [];
            if (! $cycleDetected && $childProduct !== null && $depth < self::MAX_DEPTH) {
                $grandChildren = $this->expandProduct(
                    product: $childProduct,
                    preferredRevision: $childRevision,
                    preloadedRoute: null,
                    parentQty: $cumulativeQty,
                    depth: $depth + 1,
                    visitedProducts: [...$visitedProducts, $childProductId],
                    hasCycle: $hasCycle,
                    maxDepth: $maxDepth,
                    totalCount: $totalCount,
                    uniqueKeys: $uniqueKeys,
                );
            }

            $sortedSteps = $this->sortSteps($link['steps']);
            $firstStep = $sortedSteps[0] ?? null;
            $stepLabels = $this->extractStepLabels($sortedSteps);

            $nodes[] = [
                'key' => $uniqueKey.':'.$depth.':'.($link['source_type'] ?? 'route_bom').':'.count($nodes),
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
                'step_number' => $firstStep['number'] ?? $link['step_number'],
                'step_name' => $firstStep['name'] ?? $link['step_name'],
                'step_labels' => $stepLabels,
                'step_summary' => $stepLabels !== [] ? implode('、', $stepLabels) : null,
                'notes' => $link['notes'],
                'latest_revision_id' => $routeInfo['latest_revision_id'],
                'latest_revision_code' => $routeInfo['latest_revision_code'],
                'latest_revision_status' => $routeInfo['latest_revision_status'],
                'route_status' => $routeInfo['route_status'],
                'published_route_version' => $routeInfo['published_route_version'],
                'depth' => $depth,
                'cycle_detected' => $cycleDetected,
                'children' => $grandChildren,
            ];
        }

        return $nodes;
    }

    /**
     * Collect direct subassembly references strictly from a single execution route row.
     *
     * @return list<array<string, mixed>>
     */
    private function collectFromRoute(ProductRevision $revision, object $route, ?int $tenantId): array
    {
        $links = [];
        $seen = [];

        $isDraft = (int) $route->version === 0;
        $snapshot = $this->enabledRoute($this->decodeRouteSnapshot($route, $isDraft), $isDraft);

        $steps = is_array($snapshot['steps'] ?? null) ? $snapshot['steps'] : [];
        $stepByKey = collect($steps)->keyBy($isDraft ? 'id' : 'number');

        $bomRows = is_array($snapshot['bom'] ?? null) ? $snapshot['bom'] : [];
        if ($bomRows !== []) {
            if ($isDraft && $this->isErpRoute($route, $snapshot)) {
                $bomRows = $this->hydrateErpDraftBomRows($bomRows, (int) $revision->id, $tenantId);
            }

            $sourceType = $isDraft ? 'route_draft_bom' : 'route_bom';
            $sourceLabel = "工艺路线 · {$revision->revision_code} ".($isDraft ? '草稿' : "V{$route->version}");
            $this->collectFromBomArray($bomRows, $stepByKey, $isDraft, $tenantId, $sourceType, $sourceLabel, $links, $seen);
        }

        $feederEntries = $this->extractPreassemblyEntries($steps, $isDraft);
        if ($feederEntries !== []) {
            $this->collectFromPreassemblyEntries($feederEntries, $revision, $route, $isDraft, $tenantId, $links, $seen);
        }

        return $links;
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
            if (! is_array($row)) {
                continue;
            }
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

        $allCodes = array_values(array_unique(array_merge($codes, $materialsById->pluck('code')->all())));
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
            if (! is_array($row)) {
                continue;
            }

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

            [$stepNumber, $stepName] = $this->resolveBomRowStep($row, $stepByKey, $isDraft);

            $supplyMode = filled($row['supply_mode'] ?? null)
                ? (string) $row['supply_mode']
                : BomService::defaultSupplyMode($row['capture_mode'] ?? $material->tracking_type);

            $qty = $this->resolveBomRowQuantity($row, $supplyMode);
            if ($qty <= 0) {
                continue;
            }

            $stepKey = $this->stepDedupKey($stepNumber);
            $dedupKey = $this->dedupKey($childProduct?->id, $material->id);
            if (isset($seen[$dedupKey])) {
                $existingIndex = $seen[$dedupKey];
                $links[$existingIndex]['quantity_per_unit'] = round($links[$existingIndex]['quantity_per_unit'] + $qty, 4);
                $links[$existingIndex]['bom_steps'][$stepKey] = true;
                $this->appendStepToLink($links[$existingIndex], $stepNumber, $stepName);

                continue;
            }
            $seen[$dedupKey] = count($links);

            $link = [
                'origin' => 'bom',
                'bom_steps' => [$stepKey => true],
                'product' => $childProduct,
                'material' => $material,
                'preferred_revision' => null,
                'code' => $material->code,
                'name' => $material->name,
                'unit_of_measure' => $material->unit_of_measure ?? $childProduct?->unit_of_measure ?? 'pcs',
                'quantity_per_unit' => $qty,
                'scrap_percentage' => 0.0,
                'per' => BomItem::PER_UNIT,
                'supply_mode' => $supplyMode,
                'source_type' => $sourceType,
                'source_label' => $sourceLabel,
                'step_number' => null,
                'step_name' => null,
                'steps' => [],
                'notes' => null,
            ];
            $this->appendStepToLink($link, $stepNumber, $stepName);
            $links[] = $link;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @param  list<array<string, mixed>>  $links
     * @param  array<string, int>  $seen
     */
    private function collectFromPreassemblyEntries(
        array $entries,
        ProductRevision $revision,
        object $route,
        bool $isDraft,
        ?int $tenantId,
        array &$links,
        array &$seen,
    ): void {
        $pinnedRevIds = collect($entries)->pluck('product_revision_id')->filter()->unique()->values()->all();
        $revisionsById = $pinnedRevIds === []
            ? collect()
            : ProductRevision::whereIn('id', $pinnedRevIds)
                ->whereHas('productType', fn ($q) => $q->where('tenant_id', $tenantId))
                ->with('productType')
                ->get()
                ->keyBy('id');

        $codes = collect($entries)->pluck('code')->filter()->unique()->values()->all();
        $productsByCode = $codes === []
            ? collect()
            : ProductType::where('tenant_id', $tenantId)->whereIn('code', $codes)->get()->keyBy('code');

        $allCodes = array_values(array_unique(array_merge(
            $codes,
            $revisionsById->pluck('productType.code')->filter()->all(),
        )));
        $materialsByCode = $allCodes === []
            ? collect()
            : Material::where('tenant_id', $tenantId)->manufactured()->whereIn('code', $allCodes)->get()->keyBy('code');

        // Preload revisions for draft/code-based revision hints so child expansion can prefer matching revision code.
        $childProductIds = collect($productsByCode->pluck('id'))
            ->merge($revisionsById->pluck('product_type_id'))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $revisionsByProductAndCode = $childProductIds === []
            ? collect()
            : ProductRevision::whereIn('product_type_id', $childProductIds)
                ->get()
                ->keyBy(fn (ProductRevision $rev) => $rev->product_type_id.':'.$rev->revision_code);

        foreach ($entries as $entry) {
            /** @var ?ProductRevision $pinnedRevision */
            $pinnedRevision = $entry['product_revision_id'] !== null
                ? $revisionsById->get((int) $entry['product_revision_id'])
                : null;
            /** @var ?ProductType $childProduct */
            $childProduct = $pinnedRevision?->productType ?? ($entry['code'] !== '' ? $productsByCode->get($entry['code']) : null);
            if (! $childProduct) {
                continue;
            }

            if ($pinnedRevision === null && filled($entry['revision'] ?? null)) {
                $pinnedRevision = $revisionsByProductAndCode->get($childProduct->id.':'.trim((string) $entry['revision']));
            }

            $material = $materialsByCode->get($childProduct->code);
            $dedupKey = $this->dedupKey($childProduct->id, $material?->id);

            if (isset($seen[$dedupKey])) {
                $existingIndex = $seen[$dedupKey];
                if ($links[$existingIndex]['preferred_revision'] === null && $pinnedRevision !== null) {
                    $links[$existingIndex]['preferred_revision'] = $pinnedRevision;
                }
                $entryStepKey = $this->stepDedupKey($entry['step_number']);
                if (! isset($links[$existingIndex]['bom_steps'][$entryStepKey])) {
                    $links[$existingIndex]['quantity_per_unit'] = round($links[$existingIndex]['quantity_per_unit'] + $entry['quantity'], 4);
                }
                $this->appendStepToLink($links[$existingIndex], $entry['step_number'], $entry['step_name']);

                continue;
            }
            $seen[$dedupKey] = count($links);

            $sourceLabel = "预装支线 · {$revision->revision_code} ".($isDraft ? '草稿' : "V{$route->version}");
            $revTag = $pinnedRevision?->revision_code ?? (filled($entry['revision'] ?? null) ? trim((string) $entry['revision']) : null);
            if ($revTag !== null) {
                $sourceLabel .= " ({$revTag})";
            }

            $link = [
                'origin' => 'feeder',
                'bom_steps' => [],
                'product' => $childProduct,
                'material' => $material,
                'preferred_revision' => $pinnedRevision,
                'code' => $childProduct->code,
                'name' => $childProduct->name,
                'unit_of_measure' => $childProduct->unit_of_measure ?? 'pcs',
                'quantity_per_unit' => $entry['quantity'],
                'scrap_percentage' => 0.0,
                'per' => BomItem::PER_UNIT,
                'supply_mode' => BomItem::SUPPLY_FACTORY_BIND,
                'source_type' => $isDraft ? 'preassembly_draft_feeder' : 'preassembly_feeder',
                'source_label' => $sourceLabel,
                'step_number' => null,
                'step_name' => null,
                'steps' => [],
                'notes' => null,
            ];
            $this->appendStepToLink($link, $entry['step_number'], $entry['step_name']);
            $links[] = $link;
        }
    }

    /**
     * Find parent products (within the same tenant) whose effective execution route references $product.
     * Strictly symmetric with the forward tree: never queries `bom_items`.
     *
     * @return list<array<string, mixed>>
     */
    private function findUsedInParents(ProductType $product, ?int $tenantId): array
    {
        $ownRevisionIds = ProductRevision::where('product_type_id', $product->id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $templateIds = $product->processTemplates()
            ->where('tenant_id', $tenantId)
            ->pluck('id')
            ->all();

        $matchingMaterials = Material::where('tenant_id', $tenantId)
            ->where(function ($query) use ($product, $templateIds) {
                $query->where(function ($byCode) use ($product) {
                    $byCode->where('code', $product->code);
                    if (! $product->isSemiFinished()) {
                        $byCode->where('is_manufactured', true);
                    }
                });
                if ($templateIds !== []) {
                    $query->orWhere(function ($byTemplate) use ($product, $templateIds) {
                        $byTemplate->whereIn('producing_process_template_id', $templateIds);
                        if (! $product->isSemiFinished()) {
                            $byTemplate->where('is_manufactured', true);
                        }
                    });
                }
            })
            ->with([
                'producingTemplate' => fn ($templates) => $templates->where('tenant_id', $tenantId)->with([
                    'productType' => fn ($products) => $products->where('tenant_id', $tenantId),
                ]),
            ])
            ->get(['id', 'code', 'is_manufactured', 'producing_process_template_id', 'tracking_type'])
            ->filter(function (Material $material) use ($product): bool {
                $templateProductId = $material->producingTemplate?->productType?->id;
                if ($templateProductId !== null) {
                    return (int) $templateProductId === (int) $product->id;
                }

                return $material->code === $product->code;
            })
            ->values();

        $matchingMaterialsById = $matchingMaterials->keyBy(fn (Material $m) => (int) $m->id);
        $matchingMaterialsByCode = $matchingMaterials->keyBy('code');

        // Narrow by parent product, not by revision. A newer route without this part must
        // still supersede an older matching route in the smart-default selection below.
        $ids = $matchingMaterialsById->keys()->all();
        $codes = $matchingMaterialsByCode->keys()->push($product->code)->filter()->unique()->all();
        $parents = DB::table('product_revisions as pr')
            ->join('execution_route_versions as rv', 'rv.product_revision_id', '=', 'pr.id')
            ->leftJoin('execution_boms as eb', 'eb.product_revision_id', '=', 'pr.id')
            ->where(function ($q) use ($codes, $ids, $ownRevisionIds) {
                foreach (['rv.frozen', 'rv.definition', 'eb.materials'] as $column) {
                    foreach ($codes as $code) {
                        $q->orWhereJsonTextContains($column, $code);
                    }
                    // Bound text prefilter only. Exact keys, quantities, tenant ownership and
                    // ERP assignments are checked against the effective snapshot below.
                    $compact = "replace(cast($column as text), ' ', '')";
                    foreach (['id' => $ids, 'material_id' => $ids, 'product_revision_id' => $ownRevisionIds] as $key => $values) {
                        foreach ($values as $id) {
                            $q->orWhereRaw("$compact LIKE ?", ['%"'.$key.'":'.$id.'%'])
                                ->orWhereRaw("$compact LIKE ?", ['%"'.$key.'":"'.$id.'"%']);
                        }
                    }
                }
            })
            ->select('pr.product_type_id');
        $candidateRevisions = ProductRevision::query()
            ->where('product_type_id', '!=', $product->id)
            ->whereIn('product_type_id', $parents)
            ->whereHas('productType', fn ($q) => $q->where('tenant_id', $tenantId))
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from('execution_route_versions')
                    ->whereColumn('execution_route_versions.product_revision_id', 'product_revisions.id');
            })
            ->with('productType')
            ->get();

        if ($candidateRevisions->isEmpty()) {
            return [];
        }

        $candidateRevisionIds = $candidateRevisions->pluck('id')->map(fn ($id) => (int) $id)->all();
        $routeMetaByRevId = $this->fetchRouteMetaForRevisions($candidateRevisionIds);

        // Select the smart default revision per parent product using the exact same priority rule as forward build().
        /** @var array<int, ProductRevision> $selectedParentRevisions */
        $selectedParentRevisions = [];
        foreach ($candidateRevisions->groupBy('product_type_id') as $revs) {
            $sorted = $this->sortRevisions($revs);
            $chosen = $this->selectSmartDefaultRevision($sorted, $routeMetaByRevId);
            if ($chosen !== null && $chosen->productType !== null) {
                $selectedParentRevisions[(int) $chosen->id] = $chosen;
            }
        }

        if ($selectedParentRevisions === []) {
            return [];
        }

        $publishedRevIds = [];
        $draftRevIds = [];
        foreach ($selectedParentRevisions as $revId => $_rev) {
            $meta = $routeMetaByRevId[$revId] ?? ['published_route_version' => null, 'has_draft_route' => false];
            if ($meta['published_route_version'] !== null) {
                $publishedRevIds[] = $revId;
            } else {
                $draftRevIds[] = $revId;
            }
        }

        // Load only the single effective version and effective JSON column per candidate parent revision.
        $routeRows = collect();
        if ($publishedRevIds !== []) {
            $publishedRows = DB::table('execution_route_versions as erv')
                ->whereIntegerInRaw('erv.product_revision_id', $publishedRevIds)
                ->where('erv.version', '>', 0)
                ->whereRaw('erv.version = (select max(v2.version) from execution_route_versions v2 where v2.product_revision_id = erv.product_revision_id and v2.version > 0)')
                ->selectRaw('erv.id, erv.product_revision_id, erv.version, erv.source, case when erv.frozen is not null then erv.frozen else erv.definition end as snapshot')
                ->get();
            $routeRows = $routeRows->merge($publishedRows);
        }
        if ($draftRevIds !== []) {
            $draftRows = DB::table('execution_route_versions')
                ->whereIntegerInRaw('product_revision_id', $draftRevIds)
                ->where('version', 0)
                ->selectRaw('id, product_revision_id, version, source, definition as snapshot')
                ->get();
            $routeRows = $routeRows->merge($draftRows);
        }
        $routeRows = $routeRows->keyBy('product_revision_id');

        $erpDraftRevisionIds = [];
        foreach ($routeRows as $revId => $route) {
            if ((int) $route->version === 0 && ($route->source ?? null) === 'erp') {
                $erpDraftRevisionIds[] = (int) $revId;
            }
        }
        $erpBomRowsByRevId = $erpDraftRevisionIds === []
            ? []
            : $this->fetchErpBomByRevisionIds($erpDraftRevisionIds);

        $erpTrackingByMatId = [];
        if ($erpBomRowsByRevId !== []) {
            $erpMatIds = [];
            foreach ($erpBomRowsByRevId as $byKey) {
                foreach ($byKey as $entry) {
                    $id = TemplateBomSyncService::materialId($entry['row']);
                    if ($id !== null) {
                        $erpMatIds[] = $id;
                    }
                }
            }
            $erpMatIds = array_values(array_unique($erpMatIds));
            if ($erpMatIds !== []) {
                $erpTrackingByMatId = Material::where('tenant_id', $tenantId)
                    ->whereIn('id', $erpMatIds)
                    ->pluck('tracking_type', 'id')
                    ->all();
            }
        }

        $parents = [];

        foreach ($selectedParentRevisions as $revId => $rev) {
            $parentProduct = $rev->productType;
            $route = $routeRows->get($revId);
            if (! $parentProduct || ! $route) {
                continue;
            }

            $isDraft = (int) $route->version === 0;
            $snapshot = $this->enabledRoute($this->decodeRouteSnapshot($route, $isDraft), $isDraft);
            $steps = is_array($snapshot['steps'] ?? null) ? $snapshot['steps'] : [];
            $stepByKey = collect($steps)->keyBy($isDraft ? 'id' : 'number');

            $bomRows = is_array($snapshot['bom'] ?? null) ? $snapshot['bom'] : [];
            if ($bomRows !== [] && $isDraft && $this->isErpRoute($route, $snapshot)) {
                $bomRows = $this->hydrateErpDraftBomRows($bomRows, $revId, $tenantId, $erpBomRowsByRevId[$revId] ?? null, $erpTrackingByMatId);
            }

            $matchedQty = 0.0;
            $matchedSteps = [];
            $matchedBomSteps = [];
            $matchedSource = null;

            foreach ($bomRows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $rowMatId = TemplateBomSyncService::materialId($row);
                $rowCode = isset($row['code']) ? (string) $row['code'] : null;

                $matchedMaterial = ($rowMatId !== null ? $matchingMaterialsById->get($rowMatId) : null)
                    ?? ($rowCode !== null ? $matchingMaterialsByCode->get($rowCode) : null);
                if (! $matchedMaterial) {
                    continue;
                }

                $supplyMode = filled($row['supply_mode'] ?? null)
                    ? (string) $row['supply_mode']
                    : BomService::defaultSupplyMode($row['capture_mode'] ?? $matchedMaterial->tracking_type);

                $qty = $this->resolveBomRowQuantity($row, $supplyMode);
                if ($qty <= 0) {
                    continue;
                }

                $matchedQty = round($matchedQty + $qty, 4);
                [$stepNo, $stepName] = $this->resolveBomRowStep($row, $stepByKey, $isDraft);
                $matchedBomSteps[$this->stepDedupKey($stepNo)] = true;
                $this->recordStep($matchedSteps, $stepNo, $stepName);
                $matchedSource = "工艺路线 · {$rev->revision_code} ".($isDraft ? '草稿' : "V{$route->version}");
            }

            foreach ($this->extractPreassemblyEntries($steps, $isDraft) as $entry) {
                $matchesPinnedRev = $entry['product_revision_id'] !== null
                    && in_array((int) $entry['product_revision_id'], $ownRevisionIds, true);
                $matchesCode = $entry['code'] !== '' && $entry['code'] === $product->code;

                if (! $matchesPinnedRev && ! $matchesCode) {
                    continue;
                }

                $entryStepKey = $this->stepDedupKey($entry['step_number']);
                if (! isset($matchedBomSteps[$entryStepKey])) {
                    $matchedQty = round($matchedQty + $entry['quantity'], 4);
                }
                $this->recordStep($matchedSteps, $entry['step_number'], $entry['step_name']);
                if ($matchedSource === null) {
                    $matchedSource = "预装支线 · {$rev->revision_code} ".($isDraft ? '草稿' : "V{$route->version}");
                }
            }

            if ($matchedSource !== null) {
                $sortedSteps = $this->sortSteps($matchedSteps);
                $stepLabels = $this->extractStepLabels($sortedSteps);
                $firstStep = $sortedSteps[0] ?? null;
                $parents[] = [
                    'product_id' => (int) $parentProduct->id,
                    'code' => $parentProduct->code,
                    'name' => $parentProduct->name,
                    'product_kind' => $parentProduct->product_kind ?? ProductType::KIND_FINISHED,
                    'is_active' => (bool) $parentProduct->is_active,
                    'quantity_per_unit' => $matchedQty,
                    'unit_of_measure' => $product->unit_of_measure ?? 'pcs',
                    'source_label' => $matchedSource,
                    'source_revision_id' => (int) $rev->id,
                    'source_revision_code' => $rev->revision_code,
                    'source_route_version' => (int) $route->version,
                    'source_route_is_draft' => $isDraft,
                    'step_number' => $firstStep['number'] ?? null,
                    'step_name' => $firstStep['name'] ?? null,
                    'step_labels' => $stepLabels,
                    'step_summary' => $stepLabels !== [] ? implode('、', $stepLabels) : null,
                ];
            }
        }

        usort($parents, fn (array $a, array $b) => strcmp($a['code'], $b['code']));

        return $parents;
    }

    /**
     * Resolve all revisions of $product, their route metadata, and the smart default revision.
     *
     * @return array{
     *     revisions: Collection<int, ProductRevision>,
     *     default_revision: ?ProductRevision,
     *     meta_by_id: array<int, array<string, mixed>>,
     *     available_revisions: list<array<string, mixed>>
     * }
     */
    private function productRevisionContext(ProductType $product): array
    {
        $productId = (int) $product->id;
        if (isset($this->revisionContextCache[$productId])) {
            return $this->revisionContextCache[$productId];
        }

        $revisions = $this->sortRevisions(
            ProductRevision::where('product_type_id', $productId)->get()
        );

        if ($revisions->isEmpty()) {
            return $this->revisionContextCache[$productId] = [
                'revisions' => $revisions,
                'default_revision' => null,
                'meta_by_id' => [],
                'available_revisions' => [],
            ];
        }

        $revisionIds = $revisions->pluck('id')->map(fn ($id) => (int) $id)->all();
        $routeMetaByRevId = $this->fetchRouteMetaForRevisions($revisionIds);
        $defaultRevision = $this->selectSmartDefaultRevision($revisions, $routeMetaByRevId);
        $defaultId = $defaultRevision ? (int) $defaultRevision->id : null;

        $metaById = [];
        $available = [];
        foreach ($revisions as $rev) {
            $revId = (int) $rev->id;
            $rm = $routeMetaByRevId[$revId] ?? ['published_route_version' => null, 'has_draft_route' => false];
            $meta = $this->formatRevisionMeta($rev, $rm['published_route_version'], $rm['has_draft_route'], $defaultId);
            $metaById[$revId] = $meta;
            $available[] = $meta;
        }

        return $this->revisionContextCache[$productId] = [
            'revisions' => $revisions,
            'default_revision' => $defaultRevision,
            'meta_by_id' => $metaById,
            'available_revisions' => $available,
        ];
    }

    /**
     * @param  Collection<int, ProductRevision>  $revisions
     * @return Collection<int, ProductRevision>
     */
    private function sortRevisions(Collection $revisions): Collection
    {
        return $revisions->sort(function (ProductRevision $a, ProductRevision $b): int {
            $lifecycleCmp = $this->lifecycleRank($a) <=> $this->lifecycleRank($b);
            if ($lifecycleCmp !== 0) {
                return $lifecycleCmp;
            }

            $aHasReleased = $a->released_at !== null;
            $bHasReleased = $b->released_at !== null;
            if ($aHasReleased !== $bHasReleased) {
                return $aHasReleased ? -1 : 1;
            }
            if ($aHasReleased && $bHasReleased) {
                $timeCmp = $b->released_at->getTimestamp() <=> $a->released_at->getTimestamp();
                if ($timeCmp !== 0) {
                    return $timeCmp;
                }
            }

            return (int) $b->id <=> (int) $a->id;
        })->values();
    }

    private function lifecycleRank(ProductRevision $revision): int
    {
        return match ($revision->lifecycle_status) {
            RevisionLifecycle::Released => 0,
            RevisionLifecycle::Draft => 1,
            default => 2,
        };
    }

    /**
     * Smart default revision selection:
     *  1. Latest Released revision with a published route (`version > 0`).
     *  2. Latest Released revision with a draft route (`version = 0`).
     *  3. Latest Draft (published > draft), then Obsolete (published > draft) revision with a route.
     *  4. Fallback to conventional latest revision (Released > Draft > Obsolete).
     *
     * @param  Collection<int, ProductRevision>  $sortedRevisions
     * @param  array<int, array{published_route_version: ?int, has_draft_route: bool}>  $routeMetaByRevId
     */
    private function selectSmartDefaultRevision(Collection $sortedRevisions, array $routeMetaByRevId): ?ProductRevision
    {
        if ($sortedRevisions->isEmpty()) {
            return null;
        }

        $tiers = [
            fn (ProductRevision $r, array $m) => $r->lifecycle_status === RevisionLifecycle::Released && $m['published_route_version'] !== null,
            fn (ProductRevision $r, array $m) => $r->lifecycle_status === RevisionLifecycle::Released && $m['has_draft_route'],
            fn (ProductRevision $r, array $m) => $r->lifecycle_status === RevisionLifecycle::Draft && $m['published_route_version'] !== null,
            fn (ProductRevision $r, array $m) => $r->lifecycle_status === RevisionLifecycle::Draft && $m['has_draft_route'],
            fn (ProductRevision $r, array $m) => $r->lifecycle_status === RevisionLifecycle::Obsolete && $m['published_route_version'] !== null,
            fn (ProductRevision $r, array $m) => $r->lifecycle_status === RevisionLifecycle::Obsolete && $m['has_draft_route'],
        ];

        foreach ($tiers as $predicate) {
            foreach ($sortedRevisions as $rev) {
                $meta = $routeMetaByRevId[(int) $rev->id] ?? ['published_route_version' => null, 'has_draft_route' => false];
                if ($predicate($rev, $meta)) {
                    return $rev;
                }
            }
        }

        return $sortedRevisions->first();
    }

    /**
     * @param  list<int>  $revisionIds
     * @return array<int, array{published_route_version: ?int, has_draft_route: bool}>
     */
    private function fetchRouteMetaForRevisions(array $revisionIds): array
    {
        if ($revisionIds === []) {
            return [];
        }

        $rows = DB::table('execution_route_versions')
            ->whereIntegerInRaw('product_revision_id', $revisionIds)
            ->selectRaw('product_revision_id, max(case when version > 0 then version else null end) as published_version, max(case when version = 0 then 1 else 0 end) as has_draft')
            ->groupBy('product_revision_id')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->product_revision_id] = [
                'published_route_version' => $row->published_version !== null ? (int) $row->published_version : null,
                'has_draft_route' => (int) $row->has_draft > 0,
            ];
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSingleRevisionMeta(ProductRevision $revision, ?int $defaultRevisionId): array
    {
        $meta = $this->fetchRouteMetaForRevisions([(int) $revision->id])[(int) $revision->id]
            ?? ['published_route_version' => null, 'has_draft_route' => false];

        return $this->formatRevisionMeta($revision, $meta['published_route_version'], $meta['has_draft_route'], $defaultRevisionId);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatRevisionMeta(
        ProductRevision $revision,
        ?int $publishedVersion,
        bool $hasDraft,
        ?int $defaultRevisionId,
    ): array {
        $hasPublished = $publishedVersion !== null;

        return [
            'id' => (int) $revision->id,
            'code' => $revision->revision_code,
            'lifecycle_status' => $revision->lifecycle_status?->value,
            'has_published_route' => $hasPublished,
            'published_route_version' => $publishedVersion,
            'has_draft_route' => $hasDraft,
            'route_status' => $hasPublished ? 'published' : ($hasDraft ? 'draft' : 'none'),
            'is_default' => $defaultRevisionId !== null && (int) $revision->id === $defaultRevisionId,
        ];
    }

    /**
     * Pick the effective route row for a single revision: latest published (`version > 0`) first,
     * falling back to draft (`version = 0`) only when no published route exists.
     */
    private function effectiveRouteRow(int $revisionId): ?object
    {
        return DB::table('execution_route_versions')
            ->where('product_revision_id', $revisionId)
            ->orderByRaw('case when version > 0 then 0 else 1 end')
            ->orderByDesc('version')
            ->selectRaw('id, product_revision_id, version, source, case when version > 0 and frozen is not null then frozen else definition end as snapshot')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function enabledRoute(array $snapshot, bool $draft): array
    {
        $steps = array_filter((array) ($snapshot['steps'] ?? []), 'is_array');
        $graph = $snapshot['graph'] ?? [];
        $disabled = [];
        if (! empty($graph['conditions']) && ! empty($graph['options'])) {
            // Reuse execution's typed any/all/neq rules. Layout edges may still be
            // incomplete in a draft, so evaluate selections independently of topology.
            $nodes = [];
            foreach ($steps as $i => $step) {
                if (isset($step['id'])) {
                    $nodes[] = ['id' => $step['id'], 'number' => $i, 'depends_on' => []];
                }
            }
            $active = RouteGraph::applicable([
                'steps' => $nodes,
                'graph' => $graph + ['version' => 1, 'positions' => []],
            ]);
            $disabled = array_fill_keys(array_diff(array_column($nodes, 'id'), array_column($active['steps'], 'id')), true);
        }

        $excluded = [];
        $snapshot['steps'] = [];
        foreach ($steps as $step) {
            if (isset($disabled[$step['id'] ?? '']) || ! $this->enabled($step)) {
                $key = $step[$draft ? 'id' : 'number'] ?? null;
                if ($key !== null) {
                    $excluded[$key] = true;
                }

                continue;
            }
            $snapshot['steps'][] = $step;
        }
        $snapshot['bom'] = array_values(array_filter((array) ($snapshot['bom'] ?? []),
            fn ($row) => is_array($row) && $this->enabled($row) && ! isset($excluded[$row[$draft ? 'step_id' : 'step'] ?? ''])));

        return $snapshot;
    }

    private function enabled(array $entry): bool
    {
        return empty($entry['disabled']) && ($entry['enabled'] ?? true) !== false;
    }

    private function decodeRouteSnapshot(object $route, bool $isDraft): array
    {
        if (property_exists($route, 'snapshot')) {
            if (is_array($route->snapshot)) {
                return $route->snapshot;
            }
            if ($route->snapshot === null || $route->snapshot === '') {
                return [];
            }

            $decoded = json_decode((string) $route->snapshot, true);

            return is_array($decoded) ? $decoded : [];
        }

        if (! $isDraft && ($route->frozen ?? null) !== null) {
            return RouteDesignService::frozen($route);
        }

        if (($route->definition ?? null) !== null) {
            return RouteDesignService::definition($route);
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function isErpRoute(object $route, array $snapshot): bool
    {
        $source = $route->source ?? ($snapshot['source'] ?? null);

        return $source === 'erp';
    }

    /**
     * Hydrate `source = 'erp'` draft `definition.bom` rows by matching `key` against `execution_boms.materials`,
     * preserving the draft's assigned `step_id` and `supply_mode`, deduplicating duplicate keys, and preventing
     * `factory_bind` (including inherited `serial` materials) from having ERP quantity overridden by draft `qty`.
     *
     * @param  list<array<string, mixed>>  $assignments
     * @param  ?array<string, array{_erp_index: int, row: array<string, mixed>}>  $preloadedErpByKey
     * @param  ?array<int, string>  $preloadedTrackingById
     * @return list<array<string, mixed>>
     */
    private function hydrateErpDraftBomRows(
        array $assignments,
        int $revisionId,
        ?int $tenantId,
        ?array $preloadedErpByKey = null,
        ?array $preloadedTrackingById = null,
    ): array {
        $erpByKey = $preloadedErpByKey ?? ($this->fetchErpBomByRevisionIds([$revisionId])[$revisionId] ?? []);

        $trackingById = $preloadedTrackingById;
        if ($trackingById === null && $erpByKey !== []) {
            $matIds = [];
            foreach ($erpByKey as $entry) {
                $id = TemplateBomSyncService::materialId($entry['row']);
                if ($id !== null) {
                    $matIds[] = $id;
                }
            }
            $matIds = array_values(array_unique($matIds));
            $trackingById = $matIds === []
                ? []
                : Material::where('tenant_id', $tenantId)
                    ->whereIn('id', $matIds)
                    ->pluck('tracking_type', 'id')
                    ->all();
        }
        $trackingById ??= [];

        $hydrated = [];
        $seenKeys = [];
        $consumedErpIndices = [];

        foreach ($assignments as $assignment) {
            if (! is_array($assignment)) {
                continue;
            }
            $key = isset($assignment['key']) ? trim((string) $assignment['key']) : '';
            if ($key !== '') {
                if (isset($seenKeys[$key])) {
                    continue;
                }
                $seenKeys[$key] = true;
            }

            $baseEntry = $key !== '' ? ($erpByKey[$key] ?? null) : null;
            if ($baseEntry === null) {
                $hydrated[] = $assignment;

                continue;
            }

            $erpIndex = $baseEntry['_erp_index'];
            if (isset($consumedErpIndices[$erpIndex])) {
                continue;
            }
            $consumedErpIndices[$erpIndex] = true;

            $base = $baseEntry['row'];
            $matId = $assignment['id'] ?? TemplateBomSyncService::materialId($base);
            $supplyMode = filled($assignment['supply_mode'] ?? null)
                ? (string) $assignment['supply_mode']
                : ($base['supply_mode'] ?? null);
            $captureMode = filled($assignment['capture_mode'] ?? null)
                ? (string) $assignment['capture_mode']
                : ($base['capture_mode'] ?? null);

            $materialTracking = ($matId !== null && isset($trackingById[(int) $matId]))
                ? (string) $trackingById[(int) $matId]
                : ($base['tracking_type'] ?? null);
            $effectiveCapture = $captureMode ?? $materialTracking;
            $effectiveSupplyMode = filled($supplyMode)
                ? (string) $supplyMode
                : BomService::defaultSupplyMode($effectiveCapture);

            $baseQty = is_numeric($base['qty'] ?? null) ? (float) $base['qty'] : null;
            $assignmentQty = is_numeric($assignment['qty'] ?? null) ? (float) $assignment['qty'] : null;
            $qty = ($effectiveSupplyMode === BomItem::SUPPLY_FACTORY_BIND && $baseQty !== null)
                ? $baseQty
                : ($assignmentQty ?? $baseQty ?? 1.0);

            $supplierQty = is_numeric($assignment['supplier_qty'] ?? null)
                ? (float) $assignment['supplier_qty']
                : (is_numeric($base['supplier_qty'] ?? null) ? (float) $base['supplier_qty'] : null);

            $hydratedRow = [
                'key' => $key,
                'id' => $matId,
                'code' => $assignment['code'] ?? ($base['code'] ?? null),
                'revision' => $assignment['revision'] ?? ($base['revision'] ?? null),
                'qty' => $qty,
                'step_id' => $assignment['step_id'] ?? null,
                'supply_mode' => $supplyMode,
                'capture_mode' => $captureMode,
            ];
            if ($supplierQty !== null) {
                $hydratedRow['supplier_qty'] = $supplierQty;
            }
            $hydrated[] = $hydratedRow;
        }

        return $hydrated;
    }

    /**
     * @param  list<int>  $revisionIds
     * @return array<int, array<string, array{_erp_index: int, row: array<string, mixed>}>>
     */
    private function fetchErpBomByRevisionIds(array $revisionIds): array
    {
        if ($revisionIds === []) {
            return [];
        }

        $records = DB::table('execution_boms')
            ->whereIntegerInRaw('product_revision_id', $revisionIds)
            ->get(['product_revision_id', 'materials']);

        $map = [];
        foreach ($records as $record) {
            $rows = json_decode((string) $record->materials, true);
            if (! is_array($rows)) {
                continue;
            }
            $byKey = [];
            foreach ($rows as $rowIndex => $row) {
                if (! is_array($row)) {
                    continue;
                }
                $entry = ['_erp_index' => (int) $rowIndex, 'row' => $row];
                $matId = TemplateBomSyncService::materialId($row);
                $computedKey = $matId !== null ? 'm'.$matId.'_s'.($row['step'] ?? '') : null;
                $explicitKey = isset($row['key']) && $row['key'] !== '' ? (string) $row['key'] : null;
                if ($computedKey !== null) {
                    $byKey[$computedKey] = $entry;
                }
                if ($explicitKey !== null) {
                    $byKey[$explicitKey] = $entry;
                }
            }
            $map[(int) $record->product_revision_id] = $byKey;
        }

        return $map;
    }

    /**
     * Extract preassembly entries from either published `traveler.stock_feeders`
     * or draft `actions[*].parallel_preassembly`.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return list<array{code: string, revision: ?string, product_revision_id: ?int, quantity: float, step_number: ?int, step_name: ?string}>
     */
    private function extractPreassemblyEntries(array $steps, bool $isDraft): array
    {
        $entries = [];

        foreach ($steps as $step) {
            if (! is_array($step)) {
                continue;
            }
            $stepNumber = isset($step['number']) && is_numeric($step['number']) ? (int) $step['number'] : null;
            $stepName = isset($step['name']) && filled($step['name']) ? (string) $step['name'] : null;

            if (! $isDraft) {
                foreach ($step['traveler']['stock_feeders'] ?? [] as $feeder) {
                    if (! is_array($feeder) || ! $this->enabled($feeder)) {
                        continue;
                    }
                    $code = trim((string) ($feeder['item_code'] ?? ''));
                    $pinnedRevId = isset($feeder['product_revision_id']) && is_numeric($feeder['product_revision_id'])
                        ? (int) $feeder['product_revision_id']
                        : null;
                    if ($code === '' && $pinnedRevId === null) {
                        continue;
                    }
                    $qty = is_numeric($feeder['quantity'] ?? null) && (float) $feeder['quantity'] > 0
                        ? (float) $feeder['quantity']
                        : 1.0;

                    $entries[] = [
                        'code' => $code,
                        'revision' => isset($feeder['revision']) && filled($feeder['revision']) ? (string) $feeder['revision'] : null,
                        'product_revision_id' => $pinnedRevId,
                        'quantity' => $qty,
                        'step_number' => $stepNumber,
                        'step_name' => $stepName,
                    ];
                }

                continue;
            }

            foreach ($step['actions'] ?? [] as $action) {
                if (! is_array($action) || ! $this->enabled($action)) {
                    continue;
                }
                foreach ($action['parallel_preassembly'] ?? [] as $task) {
                    if (! is_array($task) || ! $this->enabled($task)) {
                        continue;
                    }
                    $code = trim((string) ($task['item_code'] ?? ''));
                    if ($code === '') {
                        continue;
                    }
                    $qty = is_numeric($task['quantity'] ?? null) && (float) $task['quantity'] > 0
                        ? (float) $task['quantity']
                        : 1.0;

                    $entries[] = [
                        'code' => $code,
                        'revision' => isset($task['revision']) && filled($task['revision']) ? (string) $task['revision'] : null,
                        'product_revision_id' => null,
                        'quantity' => $qty,
                        'step_number' => $stepNumber,
                        'step_name' => $stepName,
                    ];
                }
            }
        }

        return $entries;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{0: ?int, 1: ?string}
     */
    private function resolveBomRowStep(array $row, Collection $stepByKey, bool $isDraft): array
    {
        $stepKey = $row[$isDraft ? 'step_id' : 'step'] ?? null;
        $step = $stepKey !== null ? $stepByKey->get($stepKey) : null;

        $stepNumber = $isDraft
            ? (isset($step['number']) && is_numeric($step['number'])
                ? (int) $step['number']
                : (is_numeric($row['step'] ?? null) ? (int) $row['step'] : null))
            : (is_numeric($row['step'] ?? null)
                ? (int) $row['step']
                : (isset($step['number']) && is_numeric($step['number']) ? (int) $step['number'] : null));

        $stepName = isset($step['name']) && filled($step['name'])
            ? (string) $step['name']
            : (isset($row['step_name']) && filled($row['step_name']) ? (string) $row['step_name'] : null);

        return [$stepNumber, $stepName];
    }

    /**
     * @param  array<string, mixed>  $link
     */
    private function appendStepToLink(array &$link, ?int $stepNumber, ?string $stepName): void
    {
        if ($link['step_number'] === null && $stepNumber !== null) {
            $link['step_number'] = $stepNumber;
            $link['step_name'] = $stepName;
        } elseif ($link['step_number'] === null && $link['step_name'] === null && $stepName !== null) {
            $link['step_name'] = $stepName;
        }

        $this->recordStep($link['steps'], $stepNumber, $stepName);
    }

    /**
     * @param  list<array{number: ?int, name: ?string, label: string}>  $steps
     */
    private function recordStep(array &$steps, ?int $stepNumber, ?string $stepName): void
    {
        $label = $this->formatStepLabel($stepNumber, $stepName);
        if ($label === null) {
            return;
        }

        foreach ($steps as $existing) {
            if ($existing['label'] === $label) {
                return;
            }
        }

        $steps[] = [
            'number' => $stepNumber,
            'name' => $stepName,
            'label' => $label,
        ];
    }

    private function formatStepLabel(?int $stepNumber, ?string $stepName): ?string
    {
        $parts = array_values(array_filter([
            $stepNumber !== null ? "工序 {$stepNumber}" : null,
            filled($stepName) ? trim((string) $stepName) : null,
        ]));

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * @param  list<array{number: ?int, name: ?string, label: string}>  $steps
     * @return list<array{number: ?int, name: ?string, label: string}>
     */
    private function sortSteps(array $steps): array
    {
        $indexed = [];
        foreach (array_values($steps) as $idx => $step) {
            $indexed[] = ['idx' => $idx, 'step' => $step];
        }

        usort($indexed, static function (array $a, array $b): int {
            $numA = $a['step']['number'];
            $numB = $b['step']['number'];
            if ($numA !== $numB) {
                if ($numA === null) {
                    return 1;
                }
                if ($numB === null) {
                    return -1;
                }

                return $numA <=> $numB;
            }

            return $a['idx'] <=> $b['idx'];
        });

        return array_values(array_map(static fn (array $item) => $item['step'], $indexed));
    }

    /**
     * @param  list<array{number: ?int, name: ?string, label: string}>  $steps
     * @return list<string>
     */
    private function extractStepLabels(array $steps): array
    {
        return array_values(array_map(fn (array $step) => $step['label'], $steps));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function resolveBomRowQuantity(array $row, ?string $supplyMode = null): float
    {
        $hasQty = is_numeric($row['qty'] ?? null);
        $qty = $hasQty ? (float) $row['qty'] : 1.0;
        $effectiveMode = $supplyMode ?? (filled($row['supply_mode'] ?? null) ? (string) $row['supply_mode'] : null);

        if (
            $effectiveMode === BomItem::SUPPLY_SUPPLIER_PROVIDED
            && (! $hasQty || $qty <= 0)
            && is_numeric($row['supplier_qty'] ?? null)
        ) {
            $supplierQty = (float) $row['supplier_qty'];
            if ($supplierQty > 0) {
                return $supplierQty;
            }
        }

        return $qty;
    }

    private function stepDedupKey(?int $stepNumber): string
    {
        return $stepNumber !== null ? (string) $stepNumber : '__none__';
    }

    private function dedupKey(?int $productId, ?int $materialId): string
    {
        return $productId !== null ? 'p:'.$productId : 'm:'.$materialId;
    }
}
