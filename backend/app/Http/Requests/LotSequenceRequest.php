<?php

namespace App\Http\Requests;

use App\Models\LotSequence;
use App\Models\Material;
use App\Models\ProductType;
use App\Rules\ValidLotPattern;
use App\Rules\VisibleToCaller;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Shared store/update validation for LOT sequences (web admin).
 * Two modes: token pattern (e.g. "test-[date]-[seq]-[hour]") or legacy
 * prefix/suffix — prefix is only required when no pattern is given.
 */
class LotSequenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Route is behind auth + admin middleware
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'purpose' => ['nullable', Rule::in(LotSequence::PURPOSES)],
            'product_type_id' => $this->productRules(),
            'pattern' => ['nullable', 'string', 'max:100', new ValidLotPattern],
            'prefix' => ['required_without:pattern', 'nullable', 'string', 'max:20'],
            'suffix' => ['nullable', 'string', 'max:20'],
            'pad_size' => ['nullable', 'integer', 'min:1', 'max:10'],
            'year_prefix' => ['nullable', 'boolean'],
            'reset_period' => ['nullable', Rule::in(LotSequence::RESET_PERIODS)],
        ];
    }

    protected function productRules(): array
    {
        return ['bail', 'nullable', 'integer', new VisibleToCaller(fn () => ProductType::where('tenant_id', $this->user()->tenant_id))];
    }

    /**
     * Normalized payload with defaults applied.
     */
    public function payload(): array
    {
        $validated = $this->validated();

        $validated['year_prefix'] = $this->boolean('year_prefix');
        $validated['pad_size'] = $validated['pad_size'] ?? 4;
        $validated['reset_period'] = $validated['reset_period'] ?? 'none';
        if (! isset($validated['purpose'])) {
            unset($validated['purpose']);
        }
        // Legacy column is NOT NULL; pattern mode doesn't use it.
        $validated['prefix'] = $validated['prefix'] ?? '';

        return $validated;
    }

    /** Share the MES transaction lock across both legacy entry points, including PATCH to a global rule. */
    public function persist(array $data, ?LotSequence $existing = null): LotSequence
    {
        $tenant = $this->user()->tenant_id;
        $conflict = ['product_type_id' => '相同范围和用途的编号规则已存在。'];
        try {
            return DB::transaction(function () use ($tenant, $existing, $data, $conflict) {
                if (DB::getDriverName() === 'pgsql') {
                    DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['mes-lot-sequences:'.($tenant ?? 'standalone')]);
                }

                $sequence = $existing
                    ? LotSequence::where('tenant_id', $tenant)->lockForUpdate()->findOrFail($existing->id)
                    : new LotSequence(['tenant_id' => $tenant, 'purpose' => LotSequence::PURPOSE_LOT]);
                $sequence->fill($data);
                $sequence->prefix ??= '';
                $sequence->reset_period ??= 'none';
                $sequence->assertResetConfiguration();
                $isMaterial = $sequence->purpose === LotSequence::PURPOSE_MATERIAL_SERIAL;
                if ($isMaterial && $sequence->product_type_id !== null || ! $isMaterial && $sequence->material_id !== null) {
                    throw ValidationException::withMessages(['purpose' => '编号用途与产品或物料范围不匹配。']);
                }
                $field = $isMaterial ? 'material_id' : 'product_type_id';
                if ($sequence->{$field} !== null) {
                    $target = $isMaterial ? Material::query() : ProductType::query();
                    $target->where('tenant_id', $tenant)->lockForUpdate()->findOrFail($sequence->{$field});
                }

                $others = LotSequence::where('tenant_id', $tenant)->where('purpose', $sequence->purpose)
                    ->where('product_type_id', $sequence->product_type_id)->where('material_id', $sequence->material_id);
                if ($sequence->exists) {
                    $others->whereKeyNot($sequence->id);
                }
                if ($others->exists()) {
                    throw ValidationException::withMessages($conflict);
                }
                $sequence->save();

                return $sequence;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages($conflict);
        }
    }
}
