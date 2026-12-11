<?php

namespace App\Http\Requests;

use App\Models\BatchStep;
use App\Models\IssueType;
use App\Models\WorkOrder;
use App\Rules\VisibleToCaller;
use Illuminate\Foundation\Http\FormRequest;

class CreateIssueRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && ($user->hasAnyRole(['Admin', 'Supervisor', 'Operator']) || $user->can('create issues'));
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'work_order_id' => ['bail', 'required', 'integer', new VisibleToCaller(fn () => WorkOrder::query())],
            'batch_step_id' => ['bail', 'nullable', 'integer', new VisibleToCaller(function () {
                $workOrderId = $this->input('work_order_id');
                if (is_numeric($workOrderId)) {
                    return BatchStep::query()->whereHas('batch', fn ($q) => $q
                        ->where('work_order_id', (int) $workOrderId)
                        ->whereHas('workOrder'));
                }

                return BatchStep::query()->whereHas('batch.workOrder');
            })],
            'issue_type_id' => ['bail', 'required', 'integer', new VisibleToCaller(fn () => IssueType::query())],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * Get custom messages for validator errors.
     */
    public function messages(): array
    {
        return [
            'work_order_id.required' => 'Work order is required',
            'work_order_id.exists' => 'The selected work order does not exist',
            'issue_type_id.required' => 'Issue type is required',
            'issue_type_id.exists' => 'The selected issue type does not exist',
            'title.required' => 'Issue title is required',
            'title.max' => 'Issue title cannot exceed 255 characters',
        ];
    }
}
