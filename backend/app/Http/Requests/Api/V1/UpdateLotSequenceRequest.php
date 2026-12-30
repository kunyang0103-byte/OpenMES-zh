<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\LotSequenceRequest;
use App\Models\LotSequence;
use App\Rules\ValidLotPattern;
use Illuminate\Validation\Rule;

class UpdateLotSequenceRequest extends LotSequenceRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:50'],
            'product_type_id' => $this->productRules(),
            'pattern' => ['nullable', 'string', 'max:100', new ValidLotPattern],
            'prefix' => ['sometimes', 'nullable', 'string', 'max:20'],
            'suffix' => ['nullable', 'string', 'max:20'],
            'pad_size' => ['sometimes', 'integer', 'min:1', 'max:10'],
            'year_prefix' => ['sometimes', 'boolean'],
            'reset_period' => ['nullable', Rule::in(LotSequence::RESET_PERIODS)],
        ];
    }
}
