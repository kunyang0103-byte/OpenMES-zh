<?php

namespace App\Services\Material;

use App\Models\BomItem;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Support\Units\UnitNormalizer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BomService
{
    public function __construct(private readonly BomExplosionService $explosion) {}

    /** Match BomItem::effectiveSupplyMode() when resolving rows without a template item. */
    public static function defaultSupplyMode(?string $trackingType): string
    {
        return match ($trackingType) {
            'batch', 'none' => BomItem::SUPPLY_FACTORY_CONSUMABLE,
            default => BomItem::SUPPLY_FACTORY_BIND,
        };
    }

    /**
     * Get all BOM items for a process template.
     */
    public function listForTemplate(ProcessTemplate $template): Collection
    {
        return $template->bomItems()
            ->with(['material.materialType', 'productType', 'templateStep'])
            ->orderBy('sort_order')
            ->get();
    }

    public function addItem(ProcessTemplate $template, array $data): BomItem
    {
        return DB::transaction(function () use ($template, $data) {
            $locked = ProcessTemplate::whereKey($template->id)->lockForUpdate()->firstOrFail();

            return $this->createItem($locked, $data);
        });
    }

    private function createItem(ProcessTemplate $template, array $data): BomItem
    {
        $data['process_template_id'] = $template->id;

        $this->guardProductCycle($template, $data['product_type_id'] ?? null);
        $this->guardAgainstCycle($template, $data['material_id'] ?? null);
        $this->guardUnitMatch($data['material_id'] ?? null, $data['unit_of_measure'] ?? null);

        if (! isset($data['scrap_percentage']) && isset($data['material_id'])) {
            $material = Material::find($data['material_id']);
            if ($material && $material->default_scrap_percentage > 0) {
                $data['scrap_percentage'] = $material->default_scrap_percentage;
            }
        }

        // Both columns are NOT NULL with DB defaults; a blank form field arrives
        // as null (ConvertEmptyStringsToNull) and create() would insert it
        // explicitly, tripping the constraint. Fall back to the column defaults.
        $data['scrap_percentage'] ??= 0;
        $data['consumed_at'] ??= 'start';
        // A null preset follows the material's current tracking type, including later changes.
        if (blank($data['supply_mode'] ?? null)) {
            $data['supply_mode'] = null;
        }

        return BomItem::create($data);
    }

    public function updateItem(BomItem $item, array $data): BomItem
    {
        return DB::transaction(function () use ($item, $data) {
            $template = ProcessTemplate::whereKey($item->process_template_id)->lockForUpdate()->firstOrFail();
            $locked = $template->bomItems()->lockForUpdate()->findOrFail($item->id);

            return $this->applyItemChanges($locked, $data);
        });
    }

    private function applyItemChanges(BomItem $item, array $data): BomItem
    {
        if (isset($data['product_type_id']) && (int) $data['product_type_id'] !== (int) $item->product_type_id) {
            $this->guardProductCycle($item->processTemplate, $data['product_type_id']);
        }
        // Swapping the material can introduce a loop just as adding one can.
        if (array_key_exists('material_id', $data) && (int) $data['material_id'] !== (int) $item->material_id) {
            $this->guardAgainstCycle($item->processTemplate, $data['material_id']);
        }

        $materialId = $data['material_id'] ?? $item->material_id;
        $this->guardUnitMatch($materialId, $data['unit_of_measure'] ?? null);

        // Preserve the existing value when a NOT NULL column's field is cleared,
        // rather than passing an explicit null (which trips the constraint).
        $data['scrap_percentage'] ??= $item->scrap_percentage;
        $data['consumed_at'] ??= $item->consumed_at;
        if (array_key_exists('supply_mode', $data) && blank($data['supply_mode'])) {
            $data['supply_mode'] = null;
        }

        $item->update($data);

        return $item->fresh(['material.materialType', 'templateStep']);
    }

    private function guardProductCycle(ProcessTemplate $template, int|string|null $child): void
    {
        if ($child === null) {
            return;
        }

        if ($this->wouldCreateProductCycle($template, (int) $child, true)) {
            throw ValidationException::withMessages(['product_type_id' => '此子产品会导致 BOM 循环引用。']);
        }
    }

    /** Follow live product links one level at a time, including manufactured materials. */
    public function wouldCreateProductCycle(ProcessTemplate $template, int $child, bool $lock = false): bool
    {
        // Serialize inverse edges on different templates, including import commits.
        if ($lock && DB::getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(?, ?)', [190714, $template->tenant_id ?? 0]);
        }
        $seen = [];
        $frontier = [$child];
        while ($frontier !== []) {
            if (in_array((int) $template->product_type_id, $frontier, true)) {
                return true;
            }
            $seen += array_fill_keys($frontier, true);
            $rows = BomItem::whereIn('process_template_id', ProcessTemplate::where('tenant_id', $template->tenant_id)
                ->whereIntegerInRaw('product_type_id', $frontier)->select('id'))
                ->with('material.producingTemplate')->get(['material_id', 'product_type_id']);
            $frontier = $rows->flatMap(fn ($row) => array_filter([
                $row->product_type_id ? (int) $row->product_type_id : null,
                $row->material?->producingTemplate?->product_type_id
                    ? (int) $row->material->producingTemplate->product_type_id
                    : null,
            ]))
                ->filter(fn ($id) => $id > 0 && ! isset($seen[$id]))->unique()->values()->all();
        }

        return false;
    }

    public function wouldCreateMaterialCycle(ProcessTemplate $template, Material $material, bool $lock = false): bool
    {
        if (! $material->isExplodable()) {
            return false;
        }
        if ($lock && DB::getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(?, ?)', [190714, $template->tenant_id ?? 0]);
        }
        if ($this->explosion->wouldCreateCycle($template, $material)) {
            return true;
        }
        $material->loadMissing('producingTemplate');
        $childProductId = $material->producingTemplate?->product_type_id;

        return $childProductId !== null && $this->wouldCreateProductCycle($template, (int) $childProductId, false);
    }

    public function removeItem(BomItem $item): void
    {
        DB::transaction(function () use ($item) {
            $template = ProcessTemplate::whereKey($item->process_template_id)->lockForUpdate()->firstOrFail();
            $template->bomItems()->lockForUpdate()->findOrFail($item->id)->delete();
        });
    }

    /**
     * Reject a line that would make a template a component of itself, directly
     * or through any number of intermediate subassemblies. Both the web and API
     * paths funnel through addItem/updateItem, so this is the single gate.
     *
     * Thrown as a ValidationException so either surface answers 422 with the
     * message against the offending field, rather than a 500.
     *
     * @throws ValidationException
     */
    private function guardAgainstCycle(ProcessTemplate $template, int|string|null $materialId): void
    {
        if ($materialId === null) {
            return;
        }

        $material = Material::with('producingTemplate')->find($materialId);

        if (! $material || ! $this->wouldCreateMaterialCycle($template, $material, true)) {
            return;
        }

        throw ValidationException::withMessages([
            'material_id' => __(
                'Adding :material here would create a circular BOM reference.',
                ['material' => $material->code],
            ),
        ]);
    }

    /**
     * Validate that an explicitly supplied unit matches the material's base UoM (including aliases).
     *
     * @throws ValidationException
     */
    private function guardUnitMatch(int|string|null $materialId, mixed $unit): void
    {
        if ($materialId === null || ! filled($unit)) {
            return;
        }

        $material = Material::find($materialId);
        if (! $material || ! filled($material->unit_of_measure)) {
            return;
        }

        if (! UnitNormalizer::forCurrentTenant()->same((string) $unit, $material->unit_of_measure)) {
            throw ValidationException::withMessages([
                'unit_of_measure' => sprintf(
                    '物料 %s 的配方单位「%s」与基础单位「%s」不一致。',
                    $material->code,
                    trim((string) $unit),
                    $material->unit_of_measure
                ),
            ]);
        }
    }

    /**
     * Calculate material requirements for a given production quantity.
     *
     * @return array<int, array{material: Material, required_qty: float, base_qty: float, scrap_qty: float}>
     */
    public function calculateRequirements(ProcessTemplate $template, float $productionQty): array
    {
        // Product-type lines are sub-assembly references, not stockable materials —
        // they don't contribute a material requirement.
        $items = $this->listForTemplate($template)
            ->filter(fn (BomItem $item) => $item->material_id !== null)
            ->values();

        return $items->map(function (BomItem $item) use ($productionQty) {
            // Per finished unit: a per-carton or per-pallet line divides by the packing step's size.
            $baseQty = round($item->perUnitQuantity() * $productionQty, 4);
            $scrapQty = round($baseQty * ($item->scrap_percentage / 100), 4);

            return [
                'material_id' => $item->material_id,
                'material_code' => $item->material->code,
                'material_name' => $item->material->name,
                'material_type' => $item->material->materialType?->code,
                'unit_of_measure' => $item->material->unit_of_measure,
                'quantity_per_unit' => (float) $item->quantity_per_unit,
                'base_qty' => $baseQty,
                'scrap_qty' => $scrapQty,
                'required_qty' => $baseQty + $scrapQty,
                'step_number' => $item->templateStep?->step_number,
                'consumed_at' => $item->consumed_at,
            ];
        })->toArray();
    }

    /**
     * Calculate requirements from a work order snapshot.
     */
    public function calculateFromSnapshot(array $snapshot, float $productionQty): array
    {
        // Skip product-type (sub-assembly) snapshot entries — no material to stock.
        // Entries without an explicit kind are legacy material lines, so keep them.
        $bom = array_values(array_filter(
            $snapshot['bom'] ?? [],
            fn ($item) => ($item['component_kind'] ?? 'material') !== 'product_type',
        ));

        return array_map(function ($item) use ($productionQty) {
            $baseQty = round($item['quantity_per_unit'] * $productionQty, 4);
            $scrapQty = round($baseQty * ($item['scrap_percentage'] / 100), 4);

            return array_merge($item, [
                'base_qty' => $baseQty,
                'scrap_qty' => $scrapQty,
                'required_qty' => $baseQty + $scrapQty,
            ]);
        }, $bom);
    }
}
