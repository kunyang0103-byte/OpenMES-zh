<?php

namespace App\Services\Erp;

use App\Models\BomItem;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Services\Erp\Concerns\ReportsImportRows;
use App\Services\Import\RowMapper;
use App\Support\Units\UnitNormalizer;

/**
 * ERP → OpenMES recipe (bill of materials) import (#212).
 *
 * ERPs express a recipe as component quantities per ONE unit of the finished
 * product — total consumption is that times the produced quantity — which is
 * exactly what bom_items.quantity_per_unit means, so quantities pass through
 * unscaled.
 *
 * A recipe attaches to the product's process template (BOM items hang off the
 * template, not the product), resolved by version or the active one. In the
 * default `replace` mode the imported component list becomes the template's
 * complete BOM: components the ERP no longer lists are removed, so a recipe
 * change in the ERP does not leave orphaned ingredients behind.
 */
class BomImportService
{
    use ReportsImportRows;

    /**
     * @param  array<int, array<string, mixed>>  $rows  one row per product recipe
     * @param  'replace'|'merge'  $mode
     * @return array{imported: int, updated: int, skipped: int, errors: array<int, array<string, mixed>>, warnings: array<int, array<string, mixed>>}
     */
    public function import(array $rows, string $mode = 'replace'): array
    {
        return $this->processRows($rows, function (array $row) use ($mode) {
            $productCode = trim((string) ($row['product_type_code'] ?? ''));

            if ($productCode === '') {
                return $this->error('product_type_code', __('Product code is required'));
            }

            $product = ProductType::where('code', $productCode)->first();

            if (! $product) {
                return $this->error('product_type_code', __("Product ':code' not found", ['code' => $productCode]));
            }

            $template = $this->resolveTemplate($product, $row['process_template_version'] ?? null);

            if (! $template) {
                return $this->error('process_template_version', __("Product ':code' has no process template to attach a recipe to", [
                    'code' => $productCode,
                ]));
            }

            $components = $row['components'] ?? [];

            if (! is_array($components) || $components === []) {
                return $this->error('components', __('A recipe needs at least one component'));
            }

            // Resolve every component before writing anything: a recipe with one
            // unknown material is reported as a single failed row, never applied
            // half-way.
            $resolved = [];
            $units = UnitNormalizer::forCurrentTenant();

            foreach ($components as $position => $component) {
                $materialCode = trim((string) ($component['material_code'] ?? ''));
                $material = Material::where('code', $materialCode)->first();

                if (! $material) {
                    return $this->error('components', __("Material ':code' not found", ['code' => $materialCode]));
                }

                $unit = isset($component['unit_of_measure']) ? trim((string) $component['unit_of_measure']) : '';
                if ($unit !== '' && ! $units->same($unit, $material->unit_of_measure)) {
                    return $this->error('components', sprintf(
                        '物料 %s 的配方单位「%s」与基础单位「%s」不一致。',
                        $materialCode,
                        $unit,
                        $material->unit_of_measure
                    ));
                }

                $rawQuantity = $component['quantity_per_unit'] ?? null;
                $quantity = is_string($rawQuantity) ? RowMapper::normaliseNumber(trim(mb_convert_kana($rawQuantity, 'as', 'UTF-8'))) : $rawQuantity;
                if ($quantity === null || is_bool($quantity) || ! is_numeric($quantity) || ! is_finite((float) $quantity)
                    || round((float) $quantity, 4) <= 0 || round((float) $quantity, 4) >= 100_000_000) {
                    return $this->error('components', "物料 {$materialCode} 的单台用量保留四位小数后必须大于 0 且小于 1 亿。");
                }
                $rawScrap = $component['scrap_percentage'] ?? 0;
                $scrap = is_string($rawScrap) ? RowMapper::normaliseNumber(trim(mb_convert_kana($rawScrap, 'as', 'UTF-8'))) : $rawScrap;
                if ($scrap === null || is_bool($scrap) || ! is_numeric($scrap) || ! is_finite((float) $scrap) || (float) $scrap < 0 || (float) $scrap > 100) {
                    return $this->error('components', "物料 {$materialCode} 的报废率必须在 0 到 100 之间。");
                }
                $notes = $component['notes'] ?? '';
                if (! is_string($notes) || mb_strlen($notes) > 1000 || str_contains($notes, "\0")) {
                    return $this->error('components', "物料 {$materialCode} 的备注须为不超过 1000 个字符的文本，且不能包含空字符。");
                }
                if (isset($component['sort_order']) && filter_var($component['sort_order'], FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 0, 'max_range' => 2147483647],
                ]) === false) {
                    return $this->error('components', "物料 {$materialCode} 的排序必须为有效的非负整数。");
                }

                if (isset($resolved[$material->id])) {
                    return $this->error('components', __("Material ':code' is listed twice in one recipe", [
                        'code' => $materialCode,
                    ]));
                }

                $resolved[$material->id] = [
                    'material_id' => $material->id,
                    'quantity_per_unit' => round((float) $quantity, 4),
                    'scrap_percentage' => round((float) $scrap, 2),
                    'notes' => $component['notes'] ?? null,
                    'sort_order' => (int) ($component['sort_order'] ?? $position),
                ];
                if (in_array($component['supply_mode'] ?? null, BomItem::SUPPLY_MODES, true)) {
                    $resolved[$material->id]['supply_mode'] = $component['supply_mode'];
                }
            }

            $template = ProcessTemplate::whereKey($template->id)->lockForUpdate()->firstOrFail();
            $hadItems = $template->bomItems()->exists();
            $this->writeResolved($template, $resolved);
            if ($mode === 'replace') {
                $template->bomItems()->whereNotIn('material_id', array_keys($resolved))->get()->each->delete();
            }

            return $hadItems ? $this->updated() : $this->created();
        });
    }

    /**
     * Apply a validated, tenant-scoped preview. The caller holds the template
     * lock while checking the preview and persisting the command receipt.
     *
     * @return list<int> Saved BOM item IDs
     */
    public function mergeResolved(ProcessTemplate $template, array $components): array
    {
        return $this->writeResolved($template, $components);
    }

    private function writeResolved(ProcessTemplate $template, array $components): array
    {
        $ids = [];
        foreach ($components as $component) {
            $identity = isset($component['material_id'])
                ? ['material_id' => $component['material_id']]
                : ['product_type_id' => $component['product_type_id']];
            $ids[] = $template->bomItems()->updateOrCreate($identity, $component)->id;
        }

        return $ids;
    }

    /**
     * The template a recipe belongs to: an explicitly requested version, else the
     * newest active one, else the newest of any state (a draft template is still
     * a legitimate place for a recipe).
     */
    private function resolveTemplate(ProductType $product, mixed $version): ?ProcessTemplate
    {
        $query = ProcessTemplate::where('product_type_id', $product->id);

        if ($version !== null && $version !== '') {
            return $query->where('version', (int) $version)->first();
        }

        return (clone $query)->where('is_active', true)->orderByDesc('version')->first()
            ?? $query->orderByDesc('version')->first();
    }
}
