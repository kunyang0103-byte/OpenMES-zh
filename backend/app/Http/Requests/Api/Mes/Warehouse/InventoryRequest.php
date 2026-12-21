<?php

namespace App\Http\Requests\Api\Mes\Warehouse;

use App\Models\ExecutionErpSyncRun;
use App\Models\MaterialLot;
use App\Models\StockDocument;
use App\Models\Warehouse;
use App\Services\Execution\Execution;
use App\Support\InspectionPermissions as Permissions;
use App\Support\UnitSerialisation;
use Illuminate\Validation\Rule;

class InventoryRequest extends WarehouseRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        $manager = $actor->hasAnyRole(['Admin', 'Warehouse Manager']);

        return match ($this->route()->getActionMethod()) {
            'storeWarehouse', 'storeBin', 'updateBin', 'triggerSync' => $manager,
            'reconcile', 'reconciliation', 'syncRun' => $manager || Execution::can($actor, Permissions::RECEIVE),
            default => $manager || Execution::can($actor, Permissions::RECEIVE)
                || Execution::can($actor, 'tab:warehouse') || Execution::can($actor, 'warehouse.inventory')
                || Execution::can($actor, Permissions::DISPOSITION) || Execution::can($actor, Execution::SHIP),
        };
    }

    public function rules(): array
    {
        $warehouseStock = ['warehouse_id' => 'nullable|'.self::ID, 'bin_id' => 'nullable|'.self::ID];
        $bin = ['code' => 'required|string|max:128', 'name' => 'required|string|max:160',
            'is_active' => 'sometimes|boolean', 'is_quarantine' => 'sometimes|boolean'];

        return match ($this->route()->getActionMethod()) {
            'materials' => [...self::LIST, ...$warehouseStock, 'material_id' => 'nullable|'.self::ID,
                'scope' => 'sometimes|string|in:raw,semi_finished,all',
                'status' => 'nullable|in:'.implode(',', [...MaterialLot::STATUSES, 'held', 'quarantined'])],
            'finishedGoods' => [...self::LIST, ...$warehouseStock, 'product_id' => 'nullable|'.self::ID,
                'serial' => 'nullable|string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH],
            'bins' => [...self::LIST, 'warehouse_id' => 'nullable|'.self::ID, 'is_active' => 'sometimes|boolean',
                'is_quarantine' => 'sometimes|boolean'],
            'storeWarehouse' => [
                'code' => ['required', 'string', 'max:50', Rule::unique('warehouses')->where('tenant_id', $this->user()->tenant_id)->withoutTrashed()],
                'name' => 'required|string|max:255',
                'kind' => ['required', 'string', Rule::in(Warehouse::KINDS)],
                'description' => 'nullable|string|max:1500',
                'is_default' => 'sometimes|boolean',
            ],
            'storeBin' => ['warehouse_id' => 'required|'.self::ID, ...$bin],
            'updateBin' => ['warehouse_id' => 'missing', ...array_map(
                fn ($rule) => str_starts_with($rule, 'required') ? 'sometimes|'.$rule : $rule,
                $bin,
            )],
            'triggerSync' => ['source' => 'sometimes|string|in:'.implode(',', ExecutionErpSyncRun::SCOPES)],
            'syncRun' => [],
            'reconciliation' => [...self::LIST, 'unsynced_only' => 'sometimes|boolean', 'warehouse_id' => 'nullable|'.self::ID,
                'work_order_id' => 'nullable|'.self::ID, 'type' => 'nullable|in:'.implode(',', StockDocument::TYPES)],
            'reconcile' => ['erp_reference' => 'required|string|max:128', 'erp_notes' => 'nullable|string|max:1500'],
        };
    }
}
