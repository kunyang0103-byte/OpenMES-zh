<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Services\Execution\StandardActions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

class ListRequest extends EngineeringRequest
{
    protected function prepareForValidation(): void
    {
        if (in_array($this->query('is_active'), ['true', 'false'], true)) {
            $this->merge(['is_active' => $this->query('is_active') === 'true']);
        }
    }

    public function rules(): array
    {
        return [
            'page' => 'sometimes|integer|min:1|max:2147483647',
            'per_page' => 'sometimes|integer|between:1,100',
            'q' => 'sometimes|nullable|string|max:120',
            'is_active' => 'sometimes|boolean',
            'tracking_type' => 'sometimes|nullable|string|in:none,batch,serial',
            'material_type_id' => 'sometimes|nullable|integer|min:0',
            'lifecycle_status' => 'sometimes|in:draft,released,obsolete',
            'template_step_id' => 'sometimes|integer|min:1',
            'line_id' => 'sometimes|integer|min:1',
            'capability_id' => 'sometimes|integer|min:1',
            'segment_id' => 'sometimes|integer|min:1',
            'kind' => ['sometimes', 'string', Rule::in(array_keys(StandardActions::EXECUTORS))],
        ];
    }

    public function attributes(): array
    {
        return ['tracking_type' => '追溯方式', 'material_type_id' => '物料分类'];
    }

    public function filter(Builder $query, bool $search = true, bool $active = true): Builder
    {
        if ($search && $this->filled('q')) {
            $term = '%'.$this->validated('q').'%';
            $query->where(fn (Builder $rows) => $rows->whereLike('name', $term)->orWhereLike('code', $term));
        }

        return $query->when($active && $this->has('is_active'), fn (Builder $rows) => $rows->where('is_active', $this->boolean('is_active')));
    }

    public function paginate(Builder $query): LengthAwarePaginator
    {
        return $query->paginate($this->integer('per_page', 25), page: $this->integer('page', 1));
    }
}
