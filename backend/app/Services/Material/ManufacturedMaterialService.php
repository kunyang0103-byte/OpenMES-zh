<?php

namespace App\Services\Material;

use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

class ManufacturedMaterialService
{
    public function __construct(private readonly MaterialTrackingChangeService $tracking) {}

    /** The caller holds the product lock or has just inserted the product. */
    public function sync(ProductType $product, User $actor, ?ProcessTemplate $template = null, ?string $previousCode = null): void
    {
        if (! $product->isSemiFinished()) {
            return;
        }

        $materials = Material::where('tenant_id', $product->tenant_id);
        $material = (clone $materials)->where('code', $product->code)->lockForUpdate()->first();
        if (! $material && (clone $materials)->onlyTrashed()->where('code', $product->code)->exists()) {
            throw ValidationException::withMessages(['code' => '同编码物料已删除，请先恢复物料或更换产品编码。']);
        }
        if ($previousCode !== null && $previousCode !== $product->code) {
            // Keep the same material ID so that historical lots and BOM references remain valid.
            $previous = (clone $materials)->manufactured()->where('code', $previousCode)->lockForUpdate()->first();
            if ($previous && $material) {
                throw ValidationException::withMessages(['code' => '新编码已被其他物料占用，无法同步半成品编码。']);
            }
            $material ??= $previous;
        }

        if (! $material) {
            $material = new Material([
                'tenant_id' => $product->tenant_id, 'name' => $product->name,
                'unit_of_measure' => $product->unit_of_measure ?? 'pcs', 'tracking_type' => 'serial',
            ]);
        } elseif ($material->tracking_type !== 'serial' && ! $this->hasInventoryHistory($material)) {
            $this->tracking->change($material, 'serial', '半成品产品同步为逐件追溯', 'product_sync', $actor);
        }

        $material->code = $product->code;
        $material->is_active = true;
        $material->is_manufactured = true;
        if ($material->producing_process_template_id === null) {
            $material->producing_process_template_id = $template?->is_active
                ? $template->id
                : $product->processTemplates()->where('tenant_id', $product->tenant_id)->active()->latest('version')->value('id');
        }
        $this->save($material, $product);
    }

    private function hasInventoryHistory(Material $material): bool
    {
        return (float) $material->stock_quantity !== 0.0 || (float) $material->reserved_quantity !== 0.0
            || $material->lots()->withTrashed()->exists() || $material->warehouseStocks()->exists()
            || SerialUnit::where('material_id', $material->id)->exists()
            || SerialUnitComponent::where('material_id', $material->id)->exists();
    }

    /** Lock product before material, as in sync(). Recheck an inferred link after taking the locks. */
    public function lockForEdit(?int $tenantId, int $id, array $changes = []): array
    {
        $rows = Material::where('tenant_id', $tenantId)->whereKey($id);
        $key = 'producing_process_template_id';
        $changingLink = array_key_exists($key, $changes);
        $templateId = $changingLink ? $changes[$key] : (clone $rows)->value($key);
        $product = $templateId === null ? null : $this->lockProduct($tenantId, (int) $templateId);
        $material = $rows->lockForUpdate()->firstOrFail();
        if (! $changingLink && $material->producing_process_template_id !== $templateId) {
            throw ValidationException::withMessages([$key => '对应生产工艺模板已变更，请刷新物料后重试。']);
        }

        return [$material, $product];
    }

    private function lockProduct(?int $tenant, int $templateId): ?ProductType
    {
        // Different template versions share the product row as the serialization point.
        return ProductType::where('tenant_id', $tenant)
            ->whereHas('processTemplates', fn ($query) => $query->where('tenant_id', $tenant)->whereKey($templateId))
            ->lockForUpdate()->first(['id']);
    }

    /** All writes to the V2 producer link go through this check inside a transaction. */
    public function save(Material $material, ?ProductType $lockedProduct = null): void
    {
        // An obsolete or soft-deleted template must not prevent retiring its legacy material.
        $retiring = $material->exists && ! $material->is_active && $material->isDirty('is_active')
            && ! $material->isDirty(['is_manufactured', 'producing_process_template_id']);
        if (! $retiring && $material->producing_process_template_id !== null) {
            $this->validateProducer($material, $lockedProduct);
        }
        try {
            $material->save(); // The model checks for direct and indirect BOM cycles.
        } catch (UniqueConstraintViolationException) {
            // A concurrent create or rename can acquire the code after the initial lookup.
            throw ValidationException::withMessages(['code' => '该物料编码已存在。']);
        }
    }

    private function validateProducer(Material $material, ?ProductType $lockedProduct): void
    {
        $key = 'producing_process_template_id';
        if (! $material->is_manufactured) {
            throw ValidationException::withMessages([$key => '只有自制半成品可以关联生产工艺模板。']);
        }
        $tenant = $material->tenant_id;
        $id = (int) $material->producing_process_template_id;
        $product = $lockedProduct ?? $this->lockProduct($tenant, $id);
        $template = ProcessTemplate::where('tenant_id', $tenant)->active()->sharedLock()->find($id);
        if (! $product || ! $template) {
            throw ValidationException::withMessages([$key => '请选择本组织内已启用的生产工艺模板。']);
        }
        if ($template->product_type_id !== $product->id) {
            throw ValidationException::withMessages([$key => '同编码物料已关联其他产品的生产工艺模板。']);
        }
        if (($material->is_active ?? true) && Material::where('tenant_id', $tenant)->active()->manufactured()
            ->when($material->exists, fn ($query) => $query->whereKeyNot($material->id))
            ->whereHas('producingTemplate', fn ($query) => $query->where('tenant_id', $tenant)->where('product_type_id', $product->id))
            ->exists()) {
            throw ValidationException::withMessages([$key => '该产品已关联其他启用的自制半成品物料。']);
        }
        $material->producing_process_template_id = $id;
    }

    /** Shared by the material picker and the route editor, including the revision tie-breaker. */
    public static function templates(?int $tenantId): Builder
    {
        return ProcessTemplate::where('tenant_id', $tenantId)->active()
            ->whereHas('productType', fn ($query) => $query->where('tenant_id', $tenantId))
            ->select('id', 'name', 'product_type_id')
            ->addSelect(['latest_released_revision' => ProductRevision::selectable()
                ->whereColumn('process_template_id', 'process_templates.id')
                ->whereColumn('product_type_id', 'process_templates.product_type_id')
                ->orderByRaw('released_at is null')->latest('released_at')->latest('id')
                ->select('revision_code')->limit(1)]);
    }
}
