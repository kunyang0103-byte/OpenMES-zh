<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Telemetry
    |--------------------------------------------------------------------------
    |
    | OpenMES reports on ITSELF — versions, which features are switched on,
    | rough size bands, and where errors occur (class, file, line). It never
    | reports anything entered into OpenMES: no material or product codes, no
    | lot numbers, no order data, no recipes, no personal data, and no error
    | message text. That boundary is enforced by tests, not by convention —
    | see tests/Feature/Telemetry/.
    |
    | Reporting requires both OPENMES_TELEMETRY=true and a stored opt-in.
    | Without the environment opt-in the check returns before touching the DB.
    |
    */

    'enabled' => env('OPENMES_TELEMETRY', false) === true,

    'endpoint' => env('TELEMETRY_URL', 'https://getopenmes.com/telemetry.php'),

    // Bumped only when the payload shape changes in a way the receiver must
    // notice. The receiver rejects versions it does not know.
    'schema_version' => 1,

    // Where the error buffer lives. Deliberately the cache rather than a table:
    // errors spike exactly when the database is in trouble, and a buffer that
    // needs a healthy database to record a database failure is no buffer.
    'buffer_store' => env('TELEMETRY_BUFFER_STORE'),

    // Distinct error fingerprints kept per window. Beyond this only a count of
    // what was dropped is carried, so a storm cannot inflate the payload.
    'max_fingerprints' => 50,

    'buffer_ttl_hours' => 48,
];
