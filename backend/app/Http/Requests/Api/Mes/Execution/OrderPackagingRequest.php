<?php

namespace App\Http\Requests\Api\Mes\Execution;

use App\Services\Execution\Execution;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class OrderPackagingRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor
            && $actor->isUserAccount()
            && ! $actor->force_password_change
            && (Execution::can($actor, Execution::OPERATE)
                || (in_array($this->route()?->getActionMethod(), ['show', 'unpack'], true)
                    && Execution::can($actor, Execution::QUALITY)));
    }

    public function withValidator(Validator $validator): void
    {
        if ($this->isMethodSafe()) {
            return;
        }

        $validator->after(function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), array_keys($validator->getRules()), ['_token']) as $field) {
                $validator->errors()->add($field, 'This field is not accepted.');
            }
        });
    }

    public function rules(): array
    {
        $id = 'integer|min:1|max:9007199254740991';
        $optionalId = 'sometimes|nullable|'.$id;
        $requiredId = 'required|'.$id;
        $codeRule = ['nullable', 'string', 'max:30', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_.\/-]*\z/'];

        return match ($this->route()?->getActionMethod()) {
            'openCarton' => ['station_id' => $optionalId, 'code' => $codeRule, 'pallet_id' => $optionalId],
            'openPallet' => ['station_id' => $optionalId, 'code' => $codeRule],
            'pack' => ['station_id' => $optionalId, 'carton_id' => $optionalId, 'pallet_id' => $optionalId],
            'unpack' => ['station_id' => $optionalId, 'reason' => 'required|string|max:1500'],
            'assignCartonPallet' => ['station_id' => $optionalId, 'pallet_id' => $requiredId],
            'closeCarton', 'discardCarton', 'closePallet' => ['station_id' => $optionalId],
            default => [],
        };
    }

    public function messages(): array
    {
        return ['reason.required' => '移出容器必须填写原因。'];
    }
}
