<?php

use App\Http\Controllers\Api\Mes\Core\ShiftController;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Route;

Route::prefix('api/mes/v1/settings/shifts')
    ->middleware(['web', 'auth:web'])
    ->withoutMiddleware(HandleInertiaRequests::class)
    ->where(['shift' => '[1-9][0-9]{0,15}'])
    ->name('mes.core.settings.shifts.')
    ->controller(ShiftController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::match(['put', 'patch'], '{shift}', 'update')->name('update');
        Route::post('{shift}/toggle-active', 'toggleActive')->name('toggle-active');
        Route::delete('{shift}', 'destroy')->name('destroy');
    });
