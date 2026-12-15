<?php

use App\Http\Controllers\Api\Mes\Core\TrashController;
use App\Http\Controllers\Api\Mes\Core\TwoFactorSettingsController;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Route;

Route::prefix('api/mes/v1/settings')
    ->middleware(['web', 'auth:web'])
    ->withoutMiddleware(HandleInertiaRequests::class)
    ->group(function () {
        Route::prefix('trash')
            ->name('mes.core.settings.trash.')
            ->controller(TrashController::class)
            ->where(['id' => '[1-9][0-9]{0,15}', 'type' => '[a-z0-9_]+'])
            ->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('{type}/{id}/restore', 'restore')->name('restore');
            });

        Route::prefix('two-factor')
            ->name('mes.core.settings.two-factor.')
            ->controller(TwoFactorSettingsController::class)
            ->group(function () {
                Route::get('/', 'status')->name('status');
                Route::post('setup', 'setup')->middleware('throttle:10,1,mes-2fa-setup:')->block()->name('setup');
                Route::post('confirm', 'confirm')->middleware('throttle:10,1,mes-2fa-confirm:')->block()->name('confirm');
                Route::post('recovery-codes', 'regenerateRecoveryCodes')->middleware('throttle:5,1,mes-2fa-codes:')->block()->name('recovery-codes');
                Route::delete('/', 'disable')->middleware('throttle:5,1,mes-2fa-disable:')->block()->name('disable');
            });
    });
