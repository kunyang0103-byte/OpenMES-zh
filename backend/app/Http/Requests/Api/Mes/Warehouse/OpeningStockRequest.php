<?php

namespace App\Http\Requests\Api\Mes\Warehouse;

use App\Models\OpeningStockCount;
use App\Services\Execution\Execution;
use App\Support\InspectionPermissions as Permissions;

class OpeningStockRequest extends WarehouseRequest
{
    public function authorize(): bool
    {
        return Execution::can($this->user(), Permissions::RECEIVE) || Execution::can($this->user(), Permissions::DISPOSITION);
    }

    public function rules(): array
    {
        $states = implode(',', OpeningStockCount::STATES);

        return match ($this->route()->getActionMethod()) {
            'index' => [...self::LIST, 'state' => 'nullable|in:'.$states, 'reference' => 'nullable|string|max:100'],
            'confirm' => ['token' => 'required|string|max:60000'],
            'preview' => [
                'source_reference' => 'required|string|max:100',
                'source_row' => 'required|string|max:80',
                'review_id' => 'nullable|'.self::ID,
                'material_code' => 'required_unless:quality_state,pending|nullable|string|max:100',
                'revision' => 'nullable|string|max:80',
                'no_revision' => 'sometimes|boolean',
                'location_code' => 'required_unless:quality_state,pending|nullable|string|max:100',
                'lot_number' => 'nullable|string|max:100',
                'serial_labels' => 'nullable|string|max:10000',
                'original_label' => 'required_unless:quality_state,pending|nullable|string|max:500',
                'quantity' => 'required_unless:quality_state,pending|nullable|numeric|decimal:0,3|min:0|max:99999999.999',
                'quality_state' => 'required|in:'.$states,
                'quality_reference' => 'required_unless:quality_state,pending|nullable|string|max:500',
                'notes' => 'nullable|string|max:500',
            ],
        };
    }
}
