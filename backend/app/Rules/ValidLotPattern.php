<?php

namespace App\Rules;

use App\Services\Lot\LotPatternFormatter;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidLotPattern implements ValidationRule
{
    public function __construct(private ?string $locale = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail(__('The :attribute must be a string.', locale: $this->locale));

            return;
        }

        foreach ((new LotPatternFormatter)->validate($value, $this->locale) as $error) {
            $fail($error);
        }
    }
}
