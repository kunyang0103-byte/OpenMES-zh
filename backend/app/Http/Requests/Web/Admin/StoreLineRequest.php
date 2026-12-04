<?php

namespace App\Http\Requests\Web\Admin;

use App\Http\Requests\Concerns\AllowsModuleFields;
use App\Http\Requests\Concerns\MergesCustomFieldRules;
use App\Http\Requests\Concerns\ValidatesLineStockLocation;
use App\Models\Line;
use Illuminate\Foundation\Http\FormRequest;

class StoreLineRequest extends FormRequest
{
    use AllowsModuleFields;
    use MergesCustomFieldRules;
    use ValidatesLineStockLocation;

    public function authorize(): bool
    {
        // The named route is authorized by TabAccessMiddleware.
        return true;
    }

    protected function customFieldEntityType(): string
    {
        return 'line';
    }

    /** A missing checkbox on create means "not filled in", not "unchecked". */
    protected function prepareForValidation(): void
    {
        $this->merge(['is_active' => $this->boolean('is_active', true)]);

        // A cleared efficiency field means "no derating", not "no capacity".
        if ($this->exists('planning_efficiency_pct') && blank($this->input('planning_efficiency_pct'))) {
            $this->merge(['planning_efficiency_pct' => 100]);
        }
    }

    public function rules(): array
    {
        $basic = [
            'code' => ['required', 'string', 'max:50', 'unique:lines,code'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'is_active' => ['boolean'],
        ];

        if (! $this->user()->can('administerProduction', Line::class)) {
            return $basic;
        }

        return $this->withModuleFields(array_merge($basic, [
            // The stock location this line's consumption comes off.
            'warehouse_id' => $this->stockLocationRules(),
            // Share of calendar capacity planning may load (100 = all of it).
            'planning_efficiency_pct' => ['nullable', 'numeric', 'min:1', 'max:100'],
        ], $this->customFieldRules()));
    }

    /** Fields an installed module adds to the line form (e.g. the plant area). */
    protected function moduleFieldFilter(): string
    {
        return 'validation.admin.lines';
    }

    protected function moduleFieldContext(): array
    {
        return ['action' => $this->moduleFieldAction(), 'line' => $this->route('line')];
    }
}
