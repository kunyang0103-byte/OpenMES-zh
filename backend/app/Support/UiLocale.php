<?php

namespace App\Support;

class UiLocale
{
    public static function resolve(mixed $locale): ?string
    {
        if (! is_string($locale)) {
            return null;
        }

        $normalized = strtolower(str_replace('_', '-', $locale));
        foreach (array_keys(config('app.available_locales', [])) as $code) {
            if (strtolower($code) === $normalized) {
                return $code;
            }
        }

        return null;
    }
}
