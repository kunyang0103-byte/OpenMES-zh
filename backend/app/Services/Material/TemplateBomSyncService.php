<?php

namespace App\Services\Material;

use App\Models\BomItem;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Services\Execution\RouteDesignService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TemplateBomSyncService
{
    private const PRIORITY = [
        BomItem::SUPPLY_SUPPLIER_PROVIDED => 1,
        BomItem::SUPPLY_FACTORY_CONSUMABLE => 2,
        BomItem::SUPPLY_FACTORY_BIND => 3,
    ];

    public function __construct(private readonly BomExplosionService $explosion) {}

    /** The caller holds the template row lock for the entire transaction. */
    public function syncFromSnapshot(
        ProcessTemplate $template,
        ProductRevision $revision,
        string $source,
        ?int $version = null,
        string $mode = 'merge',
        bool $allowEmpty = false,
    ): array {
        if ($revision->product_type_id !== $template->product_type_id || (int) $revision->process_template_id !== (int) $template->id) {
            throw ValidationException::withMessages(['revision_id' => '所选产品版本未关联当前工艺模板。']);
        }
        if (! in_array($source, ['erp', 'trial'], true)) {
            throw ValidationException::withMessages(['source' => '请选择 ERP 或试制路线快照。']);
        }
        if (! in_array($mode, ['merge', 'replace'], true)) {
            throw ValidationException::withMessages(['mode' => '请选择合并更新或全量覆盖物料行。']);
        }

        // Descending version order prefers a published route and falls back to draft zero.
        $routes = RouteDesignService::versions($revision->id)->where('source', $source)->where('version', '>=', 0)->latest('version');
        $sourceLabel = "产品版本 {$revision->revision_code} · ";
        if ($source === 'erp') {
            $record = DB::table('execution_boms')->where('product_revision_id', $revision->id)->first();
            if (! $record) {
                throw ValidationException::withMessages(['revision_id' => '所选产品版本没有 ERP BOM 快照。']);
            }
            $route = $routes->first();
            // Only the definition retains the ERP key when a route reassigns an installation step.
            $assignments = $route ? (RouteDesignService::definition($route)['bom'] ?? []) : [];
            $overrides = collect($assignments)->pluck('supply_mode', 'key');
            $rows = array_map(function (array $row) use ($overrides) {
                $key = 'm'.self::materialId($row).'_s'.($row['step'] ?? '');

                return [...$row, 'supply_mode' => $overrides->get($key) ?: null];
            }, json_decode($record->materials, true, 512, JSON_THROW_ON_ERROR));
            $resolvedVersion = null;
            $sourceLabel .= "ERP BOM（{$record->source_ref}）";
        } else {
            $route = $routes->when($version !== null, fn ($query) => $query->where('version', $version))->first();
            if (! $route) {
                throw ValidationException::withMessages(['version' => '所选产品版本没有试制路线 BOM。']);
            }
            $rows = self::trialRows($route);
            $resolvedVersion = (int) $route->version;
            $sourceLabel .= $resolvedVersion === 0 ? '试制路线草稿' : "试制路线 V{$resolvedVersion}";
        }

        return $this->syncRows($template, $rows, $mode, $allowEmpty) + [
            'source' => $source, 'revision_id' => $revision->id, 'version' => $resolvedVersion, 'source_label' => $sourceLabel,
        ];
    }

    /** Called inside the ERP snapshot import transaction. */
    public function syncFromErpRowsIfEmpty(ProcessTemplate $template, array $items): ?array
    {
        $template = ProcessTemplate::whereKey($template->id)->where('tenant_id', $template->tenant_id)->lockForUpdate()->first();
        if (! $template || $template->bomItems()->exists()) {
            return null;
        }
        $rows = array_map(fn (array $row) => [...$row, 'supply_mode' => null], $items);

        return $this->syncRows($template, $rows, 'merge', allowEmpty: true);
    }

    /** Reuse the same step resolution for the snapshot preview and the write. */
    public static function trialRows(object $route): array
    {
        $draft = (int) $route->version === 0;
        $snapshot = $draft ? RouteDesignService::definition($route) : RouteDesignService::frozen($route);
        $steps = collect($snapshot['steps'] ?? [])->keyBy($draft ? 'id' : 'number');

        return array_map(function (array $row) use ($draft, $steps) {
            $key = $row[$draft ? 'step_id' : 'step'] ?? null;
            $step = $key === null ? null : $steps->get($key);

            return [
                ...$row,
                'step' => $draft ? ($step['number'] ?? $row['step'] ?? null) : $key,
                'step_name' => $step['name'] ?? $row['step_name'] ?? null,
                'supply_mode' => ($row['supply_mode'] ?? null) ?: BomItem::SUPPLY_FACTORY_BIND,
            ];
        }, $snapshot['bom'] ?? []);
    }

    public static function materialId(array $row): ?int
    {
        $id = $row['id'] ?? $row['material_id'] ?? null;
        if (! is_int($id) && ! is_string($id)) {
            return null;
        }

        return filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    }

    private function aggregate(ProcessTemplate $template, array $rows, Collection $materials): array
    {
        $steps = $template->steps()->get(['id', 'step_number', 'name']);
        $byNumber = $steps->pluck('id', 'step_number');
        $byName = $steps->groupBy(fn ($step) => self::normalizeName($step->name))
            ->filter(fn ($group, $name) => $name !== '' && $group->count() === 1)
            ->map(fn ($group) => $group->first()->id);

        $skipped = ['missing_material' => 0, 'cycle' => 0, 'zero_qty' => 0];
        $cycles = [];
        $items = [];
        foreach ($rows as $row) {
            $id = self::materialId($row);
            $material = $materials->get($id);
            if (! $material) {
                $skipped['missing_material']++;

                continue;
            }
            $cycles[$id] ??= $this->explosion->wouldCreateCycle($template, $material);
            if ($cycles[$id]) {
                $skipped['cycle']++;

                continue;
            }
            $rowMode = $row['supply_mode'];
            $qty = (float) ($row['qty'] ?? 0);
            $supplierQty = (float) ($row['supplier_qty'] ?? 0);
            if ($rowMode === BomItem::SUPPLY_SUPPLIER_PROVIDED && $qty <= 0 && $supplierQty > 0) {
                $qty = $supplierQty;
            }
            if ($qty <= 0) {
                $skipped['zero_qty']++;

                continue;
            }

            $stepId = $byNumber->get($row['step'] ?? null) ?? $byName->get(self::normalizeName($row['step_name'] ?? ''));
            $items[$id] ??= [
                'quantity_per_unit' => 0, 'template_step_id' => $stepId, 'supply_mode' => null, 'sort_order' => count($items),
            ];
            $items[$id]['quantity_per_unit'] += $qty;
            if ($items[$id]['template_step_id'] !== $stepId) {
                $items[$id]['template_step_id'] = null;
            }
            if ((self::PRIORITY[$rowMode] ?? 0) > (self::PRIORITY[$items[$id]['supply_mode']] ?? 0)) {
                $items[$id]['supply_mode'] = $rowMode;
            }
        }
        foreach ($items as $id => $fields) {
            $quantity = round($fields['quantity_per_unit'], 4);
            if ($quantity > 99999999.9999) {
                throw ValidationException::withMessages(['bom' => '同一物料的合计用量不能超过 99999999.9999。']);
            }
            $items[$id]['quantity_per_unit'] = max(0.0001, $quantity);
        }

        return [$items, $skipped];
    }

    private function syncRows(ProcessTemplate $template, array $rows, string $mode, bool $allowEmpty): array
    {
        $materialIds = array_unique(array_filter(array_map(self::materialId(...), $rows)));
        $materials = Material::where('tenant_id', $template->tenant_id)->whereIn('id', $materialIds)->get()->keyBy('id');
        [$items, $skipped] = $this->aggregate($template, $rows, $materials);
        if (! $items) {
            if (! $allowEmpty) {
                throw ValidationException::withMessages(['bom' => '所选快照中没有可同步的有效物料行。']);
            }

            return ['created' => 0, 'updated' => 0, 'removed' => 0, 'skipped' => $skipped, 'synced_ids' => []];
        }

        $created = $updated = $removed = 0;
        $syncedIds = [];
        $existing = $template->bomItems()->whereNotNull('material_id')->get()->keyBy('material_id');
        foreach ($items as $id => $fields) {
            $item = $existing->get($id);
            if ($item) {
                $item->update($fields);
                $updated++;
            } else {
                $item = $template->bomItems()->create([
                    ...$fields, 'material_id' => $id, 'per' => BomItem::PER_UNIT,
                    'scrap_percentage' => $materials->get($id)->default_scrap_percentage ?? 0, 'consumed_at' => 'start',
                ]);
                $created++;
            }
            $syncedIds[] = $item->id;
        }
        if ($mode === 'replace') {
            $stale = $existing->whereNull('product_type_id')->whereNotIn('material_id', array_keys($items));
            $stale->each->delete();
            $removed = $stale->count();
        }

        return compact('created', 'updated', 'removed', 'skipped') + ['synced_ids' => $syncedIds];
    }

    private static function normalizeName(string $name): string
    {
        return mb_strtolower(preg_replace('/[\s（）()·_-]+/u', '', $name));
    }
}
