<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Http\Controllers\Api\Mes\Engineering\ProductController;
use App\Http\Controllers\Api\Mes\Engineering\RouteVersionController;
use App\Models\ProductType;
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
            ...($this->route()?->getControllerClass() === RouteVersionController::class
                ? ['quality_review_status' => 'sometimes|in:pending'] : []),
            ...($this->route()?->getControllerClass() === ProductController::class && $this->route()->getActionMethod() === 'index'
                ? ['product_kind' => ['sometimes', 'string', Rule::in(ProductType::KINDS)]] : []),
            'page' => 'sometimes|integer|min:1|max:2147483647',
            'per_page' => 'sometimes|integer|between:1,100',
            'q' => 'sometimes|nullable|string|max:120',
            'is_active' => 'sometimes|boolean',
            'tracking_type' => 'sometimes|nullable|string|in:none,batch,serial',
            'default_intake_mode' => 'sometimes|nullable|string|in:default,ordinary,quality',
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
        return [
            'page' => '页码', 'per_page' => '每页条数', 'q' => '搜索内容', 'is_active' => '启用状态',
            'tracking_type' => '追溯方式', 'material_type_id' => '物料分类', 'lifecycle_status' => '生命周期状态',
            'default_intake_mode' => '默认来料质检',
            'template_step_id' => '模板工序', 'line_id' => '产线', 'capability_id' => '工位能力',
            'segment_id' => '标准动作', 'kind' => '动作类型', 'quality_review_status' => '质量签核状态',
            'product_kind' => '产品属性',
        ];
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
