<?php

namespace App\Services\Engineering;

use App\Models\EngineeringDocument;
use App\Models\WorkOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class EngineeringDocumentAccess
{
    public function assertOwnedEntity(string $entityType, int $entityId, ?int $tenantId, bool $allowTrashed = false): Model
    {
        return $this->owners($entityType, $tenantId, $allowTrashed)->findOrFail($entityId);
    }

    private function owners(string $type, ?int $tenantId, bool $allowTrashed): Builder
    {
        $class = EngineeringDocument::ENTITY_TYPES[$type] ?? abort(404);
        $query = $class::query();
        if ($allowTrashed) {
            $query->withTrashed();
        }

        $tenant = fn (Builder $q) => $q->when($allowTrashed, fn ($q) => $q->withTrashed())->where('tenant_id', $tenantId);
        $template = fn (Builder $q) => $tenant($q)->whereHas('productType', $tenant);

        return match ($type) {
            'material', 'product_type' => $tenant($query),
            'product_revision' => $query->whereHas('productType', $tenant),
            'subassembly' => $query->where(fn ($q) => $q->whereHas('productType', $tenant)
                ->when($tenantId === null, fn ($q) => $q->orWhereNull('product_type_id'))),
            'process_template' => $template($query),
            'template_step' => $query->whereHas('processTemplate', $template),
            default => abort(404),
        };
    }

    public function ownedDocumentsQuery(?int $tenantId): Builder
    {
        // Only parent records may be trashed. Frozen documents remain readable after parent retirement.
        return EngineeringDocument::query()->where(function (Builder $query) use ($tenantId) {
            foreach (array_keys(EngineeringDocument::ENTITY_TYPES) as $type) {
                $ids = $this->owners($type, $tenantId, true)->select('id');
                $query->orWhere(fn ($q) => $q->where('entity_type', $type)->whereIn('entity_id', $ids));
            }
        });
    }

    public function findOwnedDocument(int $documentId, ?int $tenantId): EngineeringDocument
    {
        return $this->ownedDocumentsQuery($tenantId)->findOrFail($documentId);
    }

    public function frozenOrderDocuments(WorkOrder $order): array
    {
        $refs = collect($order->frozenEngineeringDocuments());
        $ids = $this->ownedDocumentsQuery($order->tenant_id)
            ->whereKey($refs->pluck('document_id')->all())->pluck('id')->flip();

        return $refs->filter(fn ($ref) => $ids->has($ref['document_id'] ?? null))
            ->map(fn ($ref) => Arr::only($ref, [
                'document_id', 'entity_type', 'entity_id', 'original_filename', 'entry_point', 'file_size',
                'revision', 'package_type', 'checksum', 'lifecycle_at_release', 'released_at',
            ]))->values()->all();
    }

    public function findFrozenOrderDocument(WorkOrder $order, int $documentId): EngineeringDocument
    {
        $ids = array_column($order->frozenEngineeringDocuments(), 'document_id');
        abort_unless(in_array($documentId, $ids, true), 404);

        return $this->findOwnedDocument($documentId, $order->tenant_id);
    }
}
