<?php

namespace App\Http\Requests\Api\V1;

use App\Models\BatchStep;
use App\Models\MaterialSublot;
use App\Rules\VisibleToCaller;
use App\Services\Execution\Execution;
use App\Support\InspectionPermissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;

class ConsumeMaterialLotRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor && ! $actor->isWorkstationAccount()
            && ($actor->hasAnyRole(['Admin', 'Supervisor', 'Warehouse Manager', 'Operator'])
                || $actor->canAny([Execution::OPERATE, Execution::MATERIAL_SIGN, InspectionPermissions::RECEIVE]));
    }

    public function steps(): Builder
    {
        $actor = $this->user();

        return BatchStep::whereHas('batch.workOrder', fn ($order) => $order
            ->where('tenant_id', $actor->tenant_id)
            ->when(! $actor->hasRole('Warehouse Manager') && ! $actor->can(InspectionPermissions::RECEIVE),
                fn ($q) => $q->forUser($actor)));
    }

    public function rules(): array
    {
        return [
            'batch_step_id' => ['bail', 'required', 'integer', 'min:1', new VisibleToCaller($this->steps(...))],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'sublot_id' => ['bail', 'nullable', 'integer', 'min:1', new VisibleToCaller(
                fn () => MaterialSublot::where('parent_lot_id', $this->route('materialLot')->id)
            )],
        ];
    }
}
