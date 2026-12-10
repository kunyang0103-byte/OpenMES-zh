<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Models\Line;

class LineRequest extends EngineeringRequest
{
    public function rules(): array
    {
        if ($this->routeIs('mes.engineering.lines.product-types')) {
            return [
                'product_type_ids' => 'present|array|list|max:1000',
                'product_type_ids.*' => ['required', 'integer', 'distinct', $this->activeTenantReference('product_types')],
            ];
        }
        abort_if($this->has('planning_efficiency_pct') && ! $this->user()->can('administerProduction', Line::class), 403);
        $required = $this->requiredOnCreateRules();

        return [
            'code' => [...$required, 'string', 'max:50', $this->uniqueCode('lines', $this->route('line')?->id)],
            'name' => [...$required, 'string', 'max:255'],
            'description' => 'nullable|string',
            'is_active' => 'sometimes|boolean',
            'planning_efficiency_pct' => 'nullable|numeric|between:1,100',
        ];
    }
}
