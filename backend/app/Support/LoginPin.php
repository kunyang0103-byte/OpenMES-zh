<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class LoginPin
{
    public const FORMAT = 'regex:/\A[0-9]{4,8}\z/';

    public static function enabled(): bool
    {
        return json_decode(DB::table('system_settings')->where('key', 'pin_login_enabled')->value('value') ?? 'false', true) === true;
    }

    public static function setEnabled(bool $enabled): void
    {
        DB::table('system_settings')->upsert([
            ['key' => 'pin_login_enabled', 'value' => json_encode($enabled), 'updated_at' => now()],
        ], ['key'], ['value', 'updated_at']);
    }
}
