<?php

namespace App\Http\Requests\Concerns;

trait NormalizesOptionalEmail
{
    protected function prepareForValidation(): void
    {
        $email = $this->input('email');
        if (is_string($email)) {
            $this->merge(['email' => self::nullableEmail($email)]);
        }
    }

    protected static function nullableEmail(string $email): ?string
    {
        $email = trim($email);

        return $email === '' ? null : $email;
    }
}
