<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\LotSequenceRequest;
use App\Models\LotSequence;
use App\Rules\ValidLotPattern;
use Illuminate\Validation\Rule;

class StoreLotSequenceRequest extends LotSequenceRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'product_type_id' => $this->productRules(),
            'pattern' => ['nullable', 'string', 'max:100', new ValidLotPattern],
            'prefix' => ['required_without:pattern', 'nullable', 'string', 'max:20'],
            'suffix' => ['nullable', 'string', 'max:20'],
            'pad_size' => ['nullable', 'integer', 'min:1', 'max:10'],
            'year_prefix' => ['nullable', 'boolean'],
            'reset_period' => ['nullable', Rule::in(LotSequence::RESET_PERIODS)],
        ];
    }
}
