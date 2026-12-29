<?php

use App\Http\Middleware\EnsureAfterSalesScope;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Route;

require __DIR__.'/mes-api-core.php';
require __DIR__.'/mes-api-ad.php';
require __DIR__.'/mes-api-engineering.php';
require __DIR__.'/mes-api-warehouse.php';
require __DIR__.'/mes-api-execution.php';
require __DIR__.'/mes-api-sn-escape.php';
require __DIR__.'/mes-api-shortages.php';
require __DIR__.'/mes-api-defect-evidence.php';
require __DIR__.'/mes-api-shifts.php';
require __DIR__.'/mes-api-label-templates.php';
require __DIR__.'/mes-api-material-master.php';
require __DIR__.'/mes-api-governance.php';
require __DIR__.'/mes-api-quality-analytics.php';
require __DIR__.'/mes-api-maintenance.php';
require __DIR__.'/mes-api-wo-control.php';
require __DIR__.'/mes-api-integrations.php';
require __DIR__.'/mes-api-schedule.php';
require __DIR__.'/mes-api-engineering-documents.php';
require __DIR__.'/mes-api-connectivity.php';

// The SPA host serves the same HTML to guests and signed-in users. Data
// endpoints still apply their own session, password and scope restrictions.
Route::get('/mes/{any?}', fn () => view('mes'))
    ->middleware('web')
    ->withoutMiddleware([EnsurePasswordChanged::class, EnsureAfterSalesScope::class, HandleInertiaRequests::class])
    ->where('any', '.*')
    ->name('mes.shell');
