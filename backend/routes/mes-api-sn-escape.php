<?php

use App\Http\Controllers\Api\Mes\Execution\StationSnEscapeController;
use App\Http\Middleware\EnsureAfterSalesScope;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Requests\Api\Mes\Execution\ExecutionCsrf;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionReceipt;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

Route::prefix('station-terminal/inline/sn-escape')
    ->withoutMiddleware([EnsurePasswordChanged::class, EnsureAfterSalesScope::class, HandleInertiaRequests::class,
        ValidateCsrfToken::class, AuthenticateSession::class])
    ->middleware([ExecutionJson::class.':terminal', ExecutionCsrf::class, 'station.badge'])
    ->name('mes-inline.sn-escape.')->controller(StationSnEscapeController::class)->group(function () {
        Route::post('jit-register', 'jitRegister')->middleware(ExecutionReceipt::class)->name('jit-register');
        Route::post('generate-label', 'generateLabel')->middleware('throttle:station-badge-ingress')->middleware(ExecutionReceipt::class)->name('generate-label');
        Route::get('label/{serialUnit}', 'label')->where('serialUnit', '[1-9][0-9]{0,15}')->name('label');
    });
