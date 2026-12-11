<?php

namespace App\Http\Requests;

use App\Enums\PalletStatus;
use App\Models\Pallet;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PalletRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Route is behind auth + role:Admin middleware.
    }

    public function rules(): array
    {
        $pallet = $this->route('pallet');
        $palletId = $pallet?->id;

        return [
            'work_order_id' => ['required', 'exists:work_orders,id'],
            // One batch per pallet; nullable, and must belong to the chosen work order.
            'batch_id' => [
                'nullable',
                'integer',
                Rule::exists('batches', 'id')->where(fn ($q) => $q->where('work_order_id', $this->input('work_order_id'))),
            ],
            'qty' => ['nullable', 'integer', 'min:0'],
            'status' => [
                'required',
                Rule::enum(PalletStatus::class),
                function (string $attribute, mixed $value, \Closure $fail) use ($pallet): void {
                    $target = PalletStatus::tryFrom((string) $value);
                    if (! $target) {
                        return;
                    }
                    if (! $pallet instanceof Pallet) {
                        if ($target === PalletStatus::Shipped) {
                            $fail('不能直接创建已发运状态的托盘。');
                        }

                        return;
                    }
                    $current = $pallet->status instanceof PalletStatus
                        ? $pallet->status
                        : PalletStatus::from((string) $pallet->status);
                    if (! $current->canTransitionTo($target)) {
                        $fail("托盘当前状态（{$current->value}）不允许变更为 {$target->value}。");
                    }
                },
            ],
            'location' => ['nullable', 'string', 'max:100'],
            'destination' => ['nullable', 'string', 'max:100'],
            'erp_reference' => ['nullable', 'string', 'max:100'],
            // pallet_no is sequence-generated on create; editable but kept unique on update.
            'pallet_no' => [
                'nullable',
                'string',
                'max:30',
                Rule::unique('pallets', 'pallet_no')->ignore($palletId),
            ],
        ];
    }

    /**
     * Normalized payload. On create, pallet_no is omitted so the model draws it
     * from the sequence; qty defaults to 0.
     */
    public function payload(): array
    {
        $validated = $this->validated();
        $validated['qty'] = $validated['qty'] ?? 0;

        if (empty($validated['pallet_no'])) {
            unset($validated['pallet_no']);
        }

        return $validated;
    }
}
