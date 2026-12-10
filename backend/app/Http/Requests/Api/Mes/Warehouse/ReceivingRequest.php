<?php

namespace App\Http\Requests\Api\Mes\Warehouse;

use App\Services\Execution\Execution;
use App\Support\InspectionPermissions as Permissions;

class ReceivingRequest extends WarehouseRequest
{
    public function authorize(): bool
    {
        $permissions = match ($this->route()->getActionMethod()) {
            'purchaseLines', 'delivery', 'receipts' => [Permissions::RECEIVE, Permissions::CLOSE_RECEIVING, Permissions::DISPOSITION, Execution::QUALITY],
            'review', 'close' => [Permissions::CLOSE_RECEIVING],
            'certificate' => [Permissions::DISPOSITION],
            'refreshStandard', 'standard' => [Execution::QUALITY],
            default => [Permissions::RECEIVE],
        };

        return collect($permissions)->contains(fn ($permission) => Execution::can($this->user(), $permission));
    }

    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'purchaseLines' => [...self::LIST, 'supplier_code' => 'nullable|string|max:80', 'order_no' => 'nullable|string|max:80',
                'material_code' => 'nullable|string|max:100', 'revision' => 'nullable|string|max:80'],
            'delivery' => ['supplier_code' => 'required_without:barcode|string|max:80',
                'delivery_no' => 'required_without:barcode|string|max:80', 'barcode' => 'sometimes|required|string|max:100'],
            'receipts' => [...self::LIST, 'status' => 'nullable|in:all,pending_putaway,pending_iqc,held,put_away',
                'supplier_code' => 'nullable|string|max:80', 'delivery_no' => 'nullable|string|max:80',
                'range' => 'nullable|in:today,7d,30d,all', 'date' => 'nullable|date_format:Y-m-d',
                'date_from' => 'nullable|date_format:Y-m-d', 'date_to' => 'nullable|date_format:Y-m-d'],
            'intake' => [
                'header' => 'sometimes|required|array:supplier_code,delivery_no,delivery_date,location_code|prohibits:supplier_code,delivery_no,delivery_date,location_code',
                'header.supplier_code' => 'required_with:header|string|max:80',
                'header.delivery_no' => 'required_with:header|string|max:80',
                'header.delivery_date' => 'nullable|date_format:Y-m-d',
                'header.location_code' => 'nullable|string|max:100',
                'supplier_code' => 'required_without:header|string|max:80',
                'delivery_no' => 'required_without:header|string|max:80',
                'delivery_date' => 'nullable|date_format:Y-m-d',
                'location_code' => 'nullable|string|max:100',
                'rows' => 'required|array|list|max:100',
                'rows.*' => 'required|array:delivery_line_no,organization_code,order_no,purchase_line_no,material_code,material_revision,expected_qty,received_qty,supplier_lots',
                'rows.*.delivery_line_no' => 'required|string|max:40|distinct:strict',
                'rows.*.organization_code' => 'nullable|string|max:40',
                'rows.*.order_no' => 'required|string|max:80',
                'rows.*.purchase_line_no' => 'nullable|string|max:40',
                'rows.*.material_code' => 'required|string|max:100',
                'rows.*.material_revision' => 'nullable|string|max:80',
                'rows.*.expected_qty' => 'required|'.self::QUANTITY,
                'rows.*.received_qty' => 'required|'.self::NONNEGATIVE_QUANTITY,
                'rows.*.supplier_lots' => 'sometimes|array|list|max:100',
                'rows.*.supplier_lots.*' => 'required|array:reference,quantity',
                'rows.*.supplier_lots.*.reference' => 'required|string|max:100',
                'rows.*.supplier_lots.*.quantity' => 'required|'.self::QUANTITY,
            ],
            'review' => ['purchase_review_note' => 'required|string|max:500', 'purchase_line_id' => 'nullable|'.self::ID],
            'certificate' => ['certificate_ref' => 'required|string|max:150'],
            'refreshStandard' => [],
            'putAway' => [
                'lot_code' => 'required|string|max:100', 'location_code' => 'required|string|max:100',
                'serials' => 'sometimes|array|list|prohibits:serials_by_lot', 'serials.*' => 'required|string|max:100|distinct:strict',
                'serials_by_lot' => 'sometimes|array|list|max:100', 'serials_by_lot.*' => 'present|array|list',
                'serials_by_lot.*.*' => 'required|string|max:100|distinct:strict',
            ],
            'standard' => ['mode' => 'required|in:ordinary,quality,iqc', 'certificate_name' => 'nullable|string|max:120', 'receipt_id' => 'nullable|'.self::ID],
            'close' => ['close_reason' => 'required|string|max:500'],
        };
    }
}
