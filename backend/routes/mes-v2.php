<?php

use App\Http\Middleware\EnsureAfterSalesScope;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Route;

require __DIR__.'/mes-api-core.php';
require __DIR__.'/mes-api-engineering.php';
require __DIR__.'/mes-api-warehouse.php';
require __DIR__.'/mes-api-execution.php';

// The SPA host serves the same HTML to guests and signed-in users. Data
// endpoints still apply their own session, password and scope restrictions.
Route::get('/mes/{any?}', fn () => view('mes'))
    ->middleware('web')
    ->withoutMiddleware([EnsurePasswordChanged::class, EnsureAfterSalesScope::class, HandleInertiaRequests::class])
    ->where('any', '.*')
    ->name('mes.shell');
