<?php

namespace App\Http\Requests\Api\V1\Erp;

use Illuminate\Foundation\Http\FormRequest;

class ImportMaterialDispatchesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $optional = 'sometimes|nullable|string|max:100';

        return [
            'dispatches' => 'required|array|min:1|max:200',
            'dispatches.*' => 'required|array',
            'dispatches.*.external_reference' => 'required|string|max:100',
            'dispatches.*.erp_transaction_id' => $optional,
            // "sometimes" would bypass required_without when both identifiers are missing.
            'dispatches.*.work_order_no' => 'required_without:dispatches.*.erp_job_no|nullable|string|max:100',
            'dispatches.*.erp_job_no' => 'required_without:dispatches.*.work_order_no|nullable|string|max:100',
            'dispatches.*.erp_project_no' => $optional,
            'dispatches.*.material_code' => 'required|string|max:100',
            'dispatches.*.material_revision' => 'sometimes|nullable|string|max:80',
            'dispatches.*.lot_number' => 'required|string|max:100',
            'dispatches.*.supplier_lot_no' => $optional,
            'dispatches.*.warehouse_code' => $optional,
            'dispatches.*.quantity' => 'required|numeric|decimal:0,3|gt:0',
            'dispatches.*.unit_of_measure' => 'sometimes|nullable|string|max:32',
            'dispatches.*.issued_at' => 'sometimes|nullable|date',
            'dispatches.*.erp_voucher_no' => 'sometimes|nullable|string|max:128',
            'dispatches.*.notes' => 'sometimes|nullable|string|max:1000',
        ];
    }
}
