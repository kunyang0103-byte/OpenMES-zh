<?php

namespace App\Services\Erp;

use DateTimeInterface;
use Illuminate\Support\Carbon;

/** ERP offsets name instants. The database stores timezone-less plant wall time. */
final class ErpTimestamp
{
    public static function local(string|DateTimeInterface|null $value = null): Carbon
    {
        $zone = config('app.timezone');

        return Carbon::parse($value ?? now(), $zone)->setTimezone($zone);
    }
}
