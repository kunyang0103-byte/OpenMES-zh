<?php

namespace App\Services\Material;

use App\Models\Material;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class MaterialService
{
    public function __construct(private readonly MaterialTrackingChangeService $trackingChanges) {}

    public function list(array $filters = []): Collection
    {
        $query = Material::with('materialType')->withCount('bomItems');

        if (isset($filters['material_type_id'])) {
            $query->where('material_type_id', $filters['material_type_id']);
        }

        if (isset($filters['is_active'])) {
            $query->where('is_active', $filters['is_active']);
        }

        if (isset($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->whereContains('code', $search)
                    ->orWhereContains('name', $search)
                    ->orWhereContains('external_code', $search);
            });
        }

        if (isset($filters['external_system'])) {
            $query->where('external_system', $filters['external_system']);
        }

        return $query->orderBy('name')->get();
    }

    public function create(array $data): Material
    {
        return Material::create($data);
    }

    public function update(Material $material, array $data, ?User $actor = null): Material
    {
        return DB::transaction(function () use ($material, $data, $actor) {
            $locked = Material::where('tenant_id', $actor ? $actor->tenant_id : $material->tenant_id)
                ->lockForUpdate()->findOrFail($material->id);
            if (isset($data['tracking_type'])) {
                $this->trackingChanges->change(
                    $locked, $data['tracking_type'], (string) ($data['tracking_reason'] ?? ''), 'api_v1', $actor,
                    requireConfirmIfImpacted: true, confirmed: (bool) ($data['confirm_impact'] ?? false),
                );
            }
            unset($data['tracking_type'], $data['tracking_reason'], $data['confirm_impact']);
            if ($data !== []) {
                $locked->update($data);
            }

            return $locked->fresh('materialType');
        });
    }

    public function delete(Material $material): void
    {
        $material->delete();
    }
}
