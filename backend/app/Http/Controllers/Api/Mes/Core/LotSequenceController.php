<?php

namespace App\Http\Controllers\Api\Mes\Core;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Requests\Api\Mes\Core\LotSequenceRequest;
use App\Models\LotSequence;
use App\Models\Material;
use App\Models\ProductType;
use App\Services\Lot\LotPatternFormatter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LotSequenceController
{
    use RespondsWithMesJson;

    public function index(LotSequenceRequest $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $filters = $request->validated();
        $query = LotSequence::where('tenant_id', $tenantId)->with($this->scopeRelations($tenantId));

        if (isset($filters['purpose'])) {
            $query->where('purpose', $filters['purpose']);
        }
        if (isset($filters['product_type_id'])) {
            ProductType::where('tenant_id', $tenantId)->findOrFail($filters['product_type_id']);
            $query->where('product_type_id', $filters['product_type_id']);
        }
        if (isset($filters['material_id'])) {
            Material::where('tenant_id', $tenantId)->findOrFail($filters['material_id']);
            $query->where('material_id', $filters['material_id']);
        }
        if (($filters['scope'] ?? null) === 'global') {
            $query->whereNull('product_type_id')->whereNull('material_id');
        } elseif (($filters['scope'] ?? null) === 'product') {
            $query->whereNotNull('product_type_id');
        } elseif (($filters['scope'] ?? null) === 'material') {
            $query->whereNotNull('material_id');
        }
        if (filled($filters['q'] ?? null)) {
            $needle = '%'.$filters['q'].'%';
            $matchesScope = fn ($scope) => $scope->withTrashed()->where('tenant_id', $tenantId)
                ->where(fn ($matches) => $matches->whereLike('code', $needle)->orWhereLike('name', $needle));
            $query->where(fn ($rows) => $rows->whereLike('name', $needle)
                ->orWhereLike('pattern', $needle)->orWhereLike('prefix', $needle)
                ->orWhereHas('productType', $matchesScope)->orWhereHas('material', $matchesScope));
        }

        return $this->page($query->orderBy('name')->orderBy('id')->paginate($filters['per_page'] ?? 25), $this->present(...));
    }

    public function options(LotSequenceRequest $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $products = ProductType::where('tenant_id', $tenantId)->active()
            ->orderBy('code')->orderBy('id')->get(['id', 'code', 'name']);
        $materials = Material::where('tenant_id', $tenantId)->active()->where('tracking_type', 'serial')
            ->orderBy('code')->orderBy('id')->get(['id', 'code', 'name', 'tracking_type']);

        return $this->ok([
            'products' => $products,
            'materials' => $materials,
            'pattern_tokens' => (new LotPatternFormatter)->describe(now(), locale: 'zh-CN'),
            'purposes' => [
                'unit_serial' => '成品序列号（SN）',
                'process_serial' => '过程序列号（PSN）',
                'material_serial' => '原料核心件序列号（MSN）',
                'lot' => '生产批次号（LOT）',
                'work_order' => '生产工单号（WO）',
            ],
            'reset_periods' => [
                'none' => '不重置',
                'yearly' => '按年重置',
                'monthly' => '按月重置',
                'daily' => '按日重置',
                'hourly' => '按小时重置',
            ],
        ]);
    }

    public function preview(LotSequenceRequest $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $data = $request->validated();
        $product = isset($data['product_type_id'])
            ? ProductType::where('tenant_id', $tenantId)->findOrFail($data['product_type_id'])
            : null;
        $material = isset($data['material_id'])
            ? Material::where('tenant_id', $tenantId)->findOrFail($data['material_id'])
            : null;
        $sequence = new LotSequence([
            'purpose' => $data['purpose'] ?? LotSequence::PURPOSE_LOT,
            ...$this->formatFields($data),
            'pad_size' => $data['pad_size'] ?? 4,
            'next_number' => $data['next_number'] ?? 1,
            'reset_period' => 'none',
        ]);
        $sequence->setRelation('productType', $product)->setRelation('material', $material);

        $projectCode = $data['project_code'] ?? LotPatternFormatter::PROJECT_EXAMPLE;
        if (LotPatternFormatter::sanitizeProjectCode($projectCode) === null) {
            throw ValidationException::withMessages(['project_code' => '预览项目号仅支持字母、数字及 ._-。']);
        }

        return $this->ok(['preview' => $sequence->previewNext($projectCode)]);
    }

    public function store(LotSequenceRequest $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $data = $request->validated();

        try {
            $sequence = DB::transaction(function () use ($tenantId, $data) {
                $this->lockSettings($tenantId);
                $sequence = new LotSequence([
                    'name' => $data['name'],
                    'tenant_id' => $tenantId,
                    'product_type_id' => isset($data['product_type_id']) ? (int) $data['product_type_id'] : null,
                    'material_id' => isset($data['material_id']) ? (int) $data['material_id'] : null,
                    'purpose' => $data['purpose'] ?? LotSequence::PURPOSE_LOT,
                    ...$this->formatFields($data),
                    'pad_size' => $data['pad_size'] ?? 4,
                    'next_number' => $data['next_number'] ?? 1,
                    'reset_period' => $data['reset_period'] ?? 'none',
                ]);
                $sequence->assertResetConfiguration();
                $this->ensureAvailable($sequence);
                $sequence->last_reset_key = $sequence->currentResetKey();
                $sequence->save();

                return $sequence->load($this->scopeRelations($tenantId));
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return $this->conflict();
        }

        return $this->ok($this->present($sequence), status: 201);
    }

    public function update(LotSequenceRequest $request, int $lotSequence): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $data = $request->validated();

        try {
            $sequence = DB::transaction(function () use ($tenantId, $data, $lotSequence) {
                $this->lockSettings($tenantId);
                $sequence = LotSequence::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($lotSequence);
                $effective = array_replace($sequence->getAttributes(), $data);
                $format = $this->formatFields($effective);
                if ($format['pattern'] === null && blank($format['prefix'])) {
                    throw ValidationException::withMessages(['prefix' => '请填写前缀，或输入包含 [seq] 的编码模板。']);
                }

                $sequence->fill([...$data, ...$format, 'reset_period' => $effective['reset_period'] ?? 'none']);
                $sequence->assertResetConfiguration();
                $this->ensureAvailable($sequence);
                if ($sequence->reset_period === 'none' || $sequence->isDirty('reset_period') || array_key_exists('next_number', $data)) {
                    $sequence->last_reset_key = $sequence->currentResetKey();
                }
                $sequence->save();

                return $sequence->load($this->scopeRelations($tenantId));
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return $this->conflict();
        }

        return $this->ok($this->present($sequence));
    }

    public function destroy(LotSequenceRequest $request, int $lotSequence): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        return DB::transaction(function () use ($tenantId, $lotSequence) {
            $this->lockSettings($tenantId);
            $sequence = LotSequence::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($lotSequence);
            $sequence->delete();

            return $this->ok(['id' => $sequence->id, 'deleted' => true]);
        }, 3);
    }

    private function lockSettings(?int $tenantId): void
    {
        // PostgreSQL row locks cannot protect an empty uniqueness slot with nullable keys.
        if (DB::getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['mes-lot-sequences:'.($tenantId ?? 'standalone')]);
        }
    }

    private function ensureAvailable(LotSequence $sequence): void
    {
        // PATCH may change just the purpose or just an id. Check the merged, locked row.
        $isMaterial = $sequence->purpose === LotSequence::PURPOSE_MATERIAL_SERIAL;
        if ($isMaterial && $sequence->product_type_id !== null) {
            throw ValidationException::withMessages(['product_type_id' => '原料核心件序列号规则不能指定产品。']);
        }
        if (! $isMaterial && $sequence->material_id !== null) {
            throw ValidationException::withMessages(['material_id' => '只有原料核心件序列号规则可以指定物料。']);
        }

        $field = $isMaterial ? 'material_id' : 'product_type_id';
        if ($sequence->{$field} !== null) {
            $targets = $isMaterial ? Material::query() : ProductType::query();
            if ($sequence->exists && ! $sequence->isDirty($field)) {
                $targets->withTrashed();
            }
            $targets->where('tenant_id', $sequence->tenant_id)->lockForUpdate()->findOrFail($sequence->{$field});
        }

        $sequences = LotSequence::where('tenant_id', $sequence->tenant_id)->where('purpose', $sequence->purpose)
            ->where('product_type_id', $sequence->product_type_id)->where('material_id', $sequence->material_id);
        if ($sequence->exists) {
            $sequences->whereKeyNot($sequence->id);
        }

        if ($sequences->lockForUpdate()->first(['id'])) {
            throw ValidationException::withMessages([
                $field => $sequence->{$field} === null ? '此发号类型已配置全局默认规则。'
                    : ($isMaterial ? '该物料已存在此类型的发号规则。' : '该产品已存在此类型的发号规则。'),
            ]);
        }
    }

    private function formatFields(array $data): array
    {
        if (filled($data['pattern'] ?? null)) {
            return ['pattern' => $data['pattern'], 'prefix' => '', 'suffix' => null, 'year_prefix' => false];
        }

        return [
            'pattern' => null,
            'prefix' => (string) ($data['prefix'] ?? ''),
            'suffix' => $data['suffix'] ?? null,
            'year_prefix' => (bool) ($data['year_prefix'] ?? false),
        ];
    }

    private function conflict(): JsonResponse
    {
        return $this->fail('STATE_CONFLICT', '该范围内已存在此类型的发号规则，请刷新后重试。', 409);
    }

    private function scopeRelations(?int $tenantId): array
    {
        return [
            'productType' => fn ($query) => $query->withTrashed()->where('tenant_id', $tenantId)
                ->select('id', 'code', 'name', 'is_active', 'deleted_at'),
            'material' => fn ($query) => $query->withTrashed()->where('tenant_id', $tenantId)
                ->select('id', 'code', 'name', 'tracking_type', 'is_active', 'deleted_at'),
        ];
    }

    private function present(LotSequence $sequence): array
    {
        $product = $sequence->productType;
        $material = $sequence->material;

        return [
            'id' => $sequence->id,
            'name' => $sequence->name,
            'product_type_id' => $sequence->product_type_id,
            'product_type' => $product ? [
                'id' => $product->id,
                'code' => $product->code,
                'name' => $product->name,
                'is_active' => (bool) $product->is_active && ! $product->trashed(),
            ] : null,
            'material_id' => $sequence->material_id,
            'material' => $material ? [
                'id' => $material->id,
                'code' => $material->code,
                'name' => $material->name,
                'tracking_type' => $material->tracking_type,
                'is_active' => (bool) $material->is_active && ! $material->trashed(),
            ] : null,
            'purpose' => $sequence->purpose,
            'mode' => filled($sequence->pattern) ? 'pattern' : 'simple',
            'pattern' => $sequence->pattern,
            'prefix' => $sequence->prefix,
            'suffix' => $sequence->suffix,
            'pad_size' => (int) $sequence->pad_size,
            'next_number' => (int) $sequence->next_number,
            'year_prefix' => (bool) $sequence->year_prefix,
            'reset_period' => $sequence->reset_period ?? 'none',
            'last_reset_key' => $sequence->last_reset_key,
            'next_preview' => $sequence->previewNext(LotPatternFormatter::PROJECT_EXAMPLE),
            'updated_at' => $sequence->updated_at?->toIso8601String(),
        ];
    }
}
