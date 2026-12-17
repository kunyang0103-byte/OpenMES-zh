<?php

use App\Http\Controllers\Api\Mes\Execution\UnitShortageController;
use App\Http\Middleware\EnsureAfterSalesScope;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Requests\Api\Mes\Execution\ExecutionCsrf;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionReceipt;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

$shortageIds = array_fill_keys(['workOrder', 'serialUnit', 'shortage'], '[1-9][0-9]{0,15}');
$shortageWeb = [EnsurePasswordChanged::class, EnsureAfterSalesScope::class, HandleInertiaRequests::class, ValidateCsrfToken::class, AuthenticateSession::class];

Route::prefix('api/mes/v1')->where($shortageIds)->withoutMiddleware($shortageWeb)
    ->middleware([ExecutionJson::class.':personal', ExecutionCsrf::class, ExecutionReceipt::class])
    ->name('mes-execution.')->controller(UnitShortageController::class)->group(function () {
        Route::get('shortages/pending', 'pending')->name('shortages-pending');
        Route::post('orders/units/shortages/{shortage}/approve', 'approve')->name('shortage-approve');
        Route::post('orders/units/shortages/{shortage}/reject', 'reject')->name('shortage-reject');
        Route::get('orders/{workOrder}/readiness', 'readiness')->name('order-readiness');
        Route::get('orders/units/{serialUnit}/shortages', 'index')->name('shortages');
        Route::post('orders/units/{serialUnit}/shortages', 'authorize')->name('shortage-authorize');
        Route::post('orders/shortages/{shortage}/resolve', 'resolve')->name('shortage-resolve');
        Route::post('orders/shortages/{shortage}/cancel', 'cancel')->name('shortage-cancel');
    });

Route::prefix('station-terminal/inline/shortages')->where($shortageIds)->withoutMiddleware($shortageWeb)
    ->middleware([ExecutionJson::class.':terminal', ExecutionCsrf::class, 'station.badge', ExecutionReceipt::class])
    ->name('mes-inline.')->controller(UnitShortageController::class)->group(function () {
        Route::get('/', 'index')->name('shortages');
        Route::post('authorize', 'authorize')->middleware('throttle:station-badge-ingress')->name('shortage-authorize');
        Route::post('{shortage}/resolve', 'resolve')->name('shortage-resolve');
        Route::post('{shortage}/cancel', 'cancel')->middleware('throttle:station-badge-ingress')->name('shortage-cancel');
    });
