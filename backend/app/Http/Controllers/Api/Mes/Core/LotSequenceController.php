<?php

namespace App\Http\Controllers\Api\Mes\Core;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Requests\Api\Mes\Core\LotSequenceRequest;
use App\Models\LotSequence;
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
        $query = LotSequence::where('tenant_id', $tenantId)->with($this->productRelation($tenantId));

        if (isset($filters['purpose'])) {
            $query->where('purpose', $filters['purpose']);
        }
        if (isset($filters['product_type_id'])) {
            ProductType::where('tenant_id', $tenantId)->findOrFail($filters['product_type_id']);
            $query->where('product_type_id', $filters['product_type_id']);
        }
        if (($filters['scope'] ?? null) === 'global') {
            $query->whereNull('product_type_id');
        } elseif (($filters['scope'] ?? null) === 'product') {
            $query->whereNotNull('product_type_id');
        }
        if (filled($filters['q'] ?? null)) {
            $needle = '%'.$filters['q'].'%';
            $query->where(fn ($rows) => $rows->whereLike('name', $needle)
                ->orWhereLike('pattern', $needle)->orWhereLike('prefix', $needle)
                ->orWhereHas('productType', fn ($products) => $products->withTrashed()->where('tenant_id', $tenantId)
                    ->where(fn ($matches) => $matches->whereLike('code', $needle)->orWhereLike('name', $needle))));
        }

        return $this->page($query->orderBy('name')->orderBy('id')->paginate($filters['per_page'] ?? 25), $this->present(...));
    }

    public function options(LotSequenceRequest $request): JsonResponse
    {
        $products = ProductType::where('tenant_id', $request->user()->tenant_id)->active()
            ->orderBy('code')->orderBy('id')->get(['id', 'code', 'name']);

        return $this->ok([
            'products' => $products,
            'pattern_tokens' => (new LotPatternFormatter)->describe(now(), locale: 'zh-CN'),
            'purposes' => [
                'unit_serial' => '成品序列号（SN）',
                'process_serial' => '过程序列号（PSN）',
                'lot' => '生产批次号（LOT）',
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
        $data = $request->validated();
        $product = isset($data['product_type_id'])
            ? ProductType::where('tenant_id', $request->user()->tenant_id)->findOrFail($data['product_type_id'])
            : null;
        $sequence = new LotSequence([
            ...$this->formatFields($data),
            'pad_size' => $data['pad_size'] ?? 4,
            'next_number' => $data['next_number'] ?? 1,
            'reset_period' => 'none',
        ]);
        $sequence->setRelation('productType', $product);

        return $this->ok(['preview' => $sequence->previewNext()]);
    }

    public function store(LotSequenceRequest $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $data = $request->validated();

        try {
            $sequence = DB::transaction(function () use ($tenantId, $data) {
                $this->lockSettings($tenantId);
                $productId = isset($data['product_type_id']) ? (int) $data['product_type_id'] : null;
                $purpose = $data['purpose'] ?? LotSequence::PURPOSE_LOT;
                $this->verifyProduct($tenantId, $productId);
                $this->ensureAvailable($tenantId, $productId, $purpose);

                $sequence = new LotSequence([
                    'name' => $data['name'],
                    'tenant_id' => $tenantId,
                    'product_type_id' => $productId,
                    'purpose' => $purpose,
                    ...$this->formatFields($data),
                    'pad_size' => $data['pad_size'] ?? 4,
                    'next_number' => $data['next_number'] ?? 1,
                    'reset_period' => $data['reset_period'] ?? 'none',
                ]);
                $sequence->last_reset_key = $sequence->currentResetKey();
                $sequence->save();

                return $sequence->load($this->productRelation($tenantId));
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
                $productId = isset($effective['product_type_id']) ? (int) $effective['product_type_id'] : null;
                $purpose = $effective['purpose'];
                $this->verifyProduct($tenantId, $productId, $productId === $sequence->product_type_id);
                $this->ensureAvailable($tenantId, $productId, $purpose, $sequence->id);

                $format = $this->formatFields($effective);
                if ($format['pattern'] === null && blank($format['prefix'])) {
                    throw ValidationException::withMessages(['prefix' => '请填写前缀，或输入包含 [seq] 的编码模板。']);
                }

                $sequence->fill([...$data, ...$format, 'reset_period' => $effective['reset_period'] ?? 'none']);
                if ($sequence->reset_period === 'none' || $sequence->isDirty('reset_period') || array_key_exists('next_number', $data)) {
                    $sequence->last_reset_key = $sequence->currentResetKey();
                }
                $sequence->save();

                return $sequence->load($this->productRelation($tenantId));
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

    private function verifyProduct(?int $tenantId, ?int $productId, bool $keepExisting = false): void
    {
        if ($productId !== null) {
            $products = ProductType::where('tenant_id', $tenantId)->lockForUpdate();
            if ($keepExisting) {
                $products->withTrashed();
            }
            $products->findOrFail($productId);
        }
    }

    private function ensureAvailable(?int $tenantId, ?int $productId, string $purpose, ?int $except = null): void
    {
        $sequences = LotSequence::where('tenant_id', $tenantId)->where('purpose', $purpose);
        if ($productId === null) {
            $sequences->whereNull('product_type_id');
        } else {
            $sequences->where('product_type_id', $productId);
        }

        if ($except !== null) {
            $sequences->whereKeyNot($except);
        }

        if ($sequences->lockForUpdate()->first(['id'])) {
            throw ValidationException::withMessages([
                'product_type_id' => $productId === null ? '此发号类型已配置全局默认规则。' : '该产品已存在此类型的发号规则。',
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
        return $this->fail('STATE_CONFLICT', '该产品已存在此类型的发号规则，请刷新后重试。', 409);
    }

    private function productRelation(?int $tenantId): array
    {
        return ['productType' => fn ($query) => $query->withTrashed()->where('tenant_id', $tenantId)
            ->select('id', 'code', 'name', 'is_active', 'deleted_at')];
    }

    private function present(LotSequence $sequence): array
    {
        $product = $sequence->productType;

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
            'next_preview' => $sequence->previewNext(),
            'updated_at' => $sequence->updated_at?->toIso8601String(),
        ];
    }
}
