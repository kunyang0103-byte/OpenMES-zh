<?php

use App\Services\Erp\ErpReadSyncService;
use App\Services\Execution\StationBadgeAccess;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('mes:sync-ad --trigger=schedule --due-only')->everyMinute()->withoutOverlapping(10);

if (ErpReadSyncService::isScheduleConfigured()) {
    $tenant = config('execution.erp_read_tenant');
    $params = ['--trigger' => 'schedule'];
    if ($tenant !== null && $tenant !== '') {
        $params['--tenant'] = $tenant;
    }
    Schedule::command('execution:sync-erp', $params)
        ->cron(ErpReadSyncService::cronExpression())
        ->withoutOverlapping(10);
}

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Demo-only: a tenant with an `expires_at` is a throwaway demo account, and this
// deletes it once the time has passed. Scheduled only when DEMO_MODE=true. On
// any other installation nothing sets an expiry, so the run found nothing --
// but it ran every minute all the same, and a tenant given an expiry by hand
// would lose its registry row and everything cascading from it within sixty
// seconds. The command can still be run by hand.
Schedule::command('tenants:prune')->everyMinute()->when(fn () => (bool) config('openmmes.demo_mode'));
// Demo-only: roll OEE/production forward to today so the report never shows N/A
// on a long-running demo. No-op unless DEMO_MODE=true (the command self-guards).
// Runs before oee:calculate so today's production exists first.
Schedule::command('demo:refresh-oee')->dailyAt('00:30')->withoutOverlapping(30);
Schedule::command('oee:calculate')->dailyAt('01:00')->withoutOverlapping();
Schedule::command('maintenance:generate-events')->hourly()->withoutOverlapping();
Schedule::command('quality:fire-due-triggers')->everyMinute()->withoutOverlapping();
Schedule::command('quality:notify-overdue-actions')->dailyAt('07:00')->withoutOverlapping();
// Keep time-based priority rules (hours-until-due) fresh as due dates approach.
Schedule::command('priority:recalculate')->hourly()->withoutOverlapping();
// Uploads the importer abandoned (previewed but never run, validated and left).
Schedule::command('imports:prune-uploads')->dailyAt('03:20')->withoutOverlapping();
Schedule::command('mes:prune-operational-logs')->dailyAt('03:10')->withoutOverlapping();
Schedule::command('sanctum:prune-expired --hours=24')->dailyAt('03:15')->withoutOverlapping();
Schedule::command('queue:prune-failed --hours=720')->dailyAt('03:25')->withoutOverlapping();
// Polled counters write an "unchanged" reading every poll; keep a week of them.
Schedule::command('machine-counters:prune-readings')->dailyAt('03:40')->withoutOverlapping();
// Operator-panel rows on Admin -> Workstation devices left inactive for weeks
// (cleared browser data, retired tablets) go to the trash.
Schedule::command('workstation-devices:prune-panels')->dailyAt('03:50')->withoutOverlapping();
Artisan::command('mes:expire-station-badges', function () {
    app(StationBadgeAccess::class)->expire();
})->purpose('Expire stale station badge sessions');
Schedule::command('mes:expire-station-badges')->everyMinute()->withoutOverlapping();
Schedule::command('mes:prune-photo-tokens')->dailyAt('03:30')->withoutOverlapping();
Schedule::command('mes:reconcile-inventory')
    ->dailyAt('02:30')
    ->when(fn () => array_key_exists('mes:reconcile-inventory', Artisan::all()))
    ->withoutOverlapping();
Schedule::command('webhooks:sweep-pending')
    ->everyMinute()
    ->when(fn () => array_key_exists('webhooks:sweep-pending', Artisan::all()))
    ->withoutOverlapping();
// Hourly, but the command sends at most once a day and only in the hour its own
// installation id maps to — a fixed time would have every OpenMES in the world
// arrive at getopenmes.com within the same minute.
Schedule::command('telemetry:send')->hourly()->withoutOverlapping();
