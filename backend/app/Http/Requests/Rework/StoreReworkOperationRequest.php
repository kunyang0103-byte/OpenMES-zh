<?php

namespace App\Http\Requests\Rework;

use App\Models\BatchStep;
use App\Models\Issue;
use App\Rules\VisibleToCaller;
use App\Rules\WholePieces;
use App\Services\Quality\NonConformanceReportService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Send pieces of a non-conformance back to an earlier operation (#400).
 * Route-gated to Supervisor|Admin; here the issue's work order must also be
 * one the caller may change.
 */
class StoreReworkOperationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $issue = $this->route('issue');
        if (! $issue instanceof Issue || ! $this->user()) {
            return false;
        }

        return $issue->workOrder && app(NonConformanceReportService::class)->visibleIssues()->whereKey($issue->id)->exists()
            && $this->user()->can('update', $issue->workOrder);
    }

    public function rules(): array
    {
        $issue = $this->route('issue');
        $issue = $issue instanceof Issue ? $issue : null;

        $step = fn () => new VisibleToCaller(fn () => BatchStep::whereHas('batch',
            fn ($q) => $q->where('work_order_id', $issue?->work_order_id)));

        return [
            'quantity' => ['required', 'numeric', 'gt:0', 'max:9999999', new WholePieces($issue?->workOrder?->productType)],
            'reason' => ['required', 'string', 'max:2000'],
            'target_batch_step_id' => ['required', 'bail', 'integer', $step()],
            // Defaults to the issue's step.
            'source_batch_step_id' => ['nullable', 'bail', 'integer', $step()],
        ];
    }
}
