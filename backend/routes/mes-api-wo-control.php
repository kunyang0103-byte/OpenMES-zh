<?php

use App\Http\Controllers\Api\Mes\Core\ShiftHandoverController;
use App\Http\Controllers\Api\Mes\Warehouse\WorkOrderControlController;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Route;

Route::prefix('api/mes/v1')
    ->middleware(['web', 'auth:web'])
    ->withoutMiddleware(HandleInertiaRequests::class)
    ->where(['workOrder' => '[1-9][0-9]{0,15}', 'changeRequest' => '[1-9][0-9]{0,15}'])
    ->group(function () {
        Route::prefix('work-orders')->name('mes.wo-control.')->controller(WorkOrderControlController::class)->group(function () {
            Route::get('change-requests', 'changeRequests')->name('cr.index');
            Route::get('change-requests/{changeRequest}', 'showChangeRequest')->name('cr.show');
            Route::put('change-requests/{changeRequest}', 'updateChangeRequest')->name('cr.update');
            Route::patch('change-requests/{changeRequest}', 'updateChangeRequest')->name('cr.patch');
            Route::post('change-requests/{changeRequest}/submit', 'submitChangeRequest')->name('cr.submit');
            Route::post('change-requests/{changeRequest}/approve', 'approveChangeRequest')->name('cr.approve');
            Route::post('change-requests/{changeRequest}/reject', 'rejectChangeRequest')->name('cr.reject');
            Route::post('change-requests/{changeRequest}/cancel', 'cancelChangeRequest')->name('cr.cancel');
            Route::post('change-requests/{changeRequest}/apply', 'applyChangeRequest')->name('cr.apply');

            Route::get('{workOrder}/control', 'control')->name('control');
            Route::post('{workOrder}/stop', 'stop')->name('stop');
            Route::post('{workOrder}/resume', 'resume')->name('resume');
            Route::post('{workOrder}/change-requests', 'storeChangeRequest')->name('cr.store');
        });

        Route::prefix('shift-handovers')->name('mes.shift-handovers.')->controller(ShiftHandoverController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('preview', 'preview')->name('preview');
            Route::post('/', 'store')->name('store');
        });
    });
