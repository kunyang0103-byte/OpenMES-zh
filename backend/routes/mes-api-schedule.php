<?php

use App\Http\Controllers\Api\Mes\Warehouse\SchedulePlannerController;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Route;

Route::prefix('api/mes/v1/planning')
    ->middleware(['web', 'auth:web'])
    ->withoutMiddleware(HandleInertiaRequests::class)
    ->where(['workOrder' => '[1-9][0-9]{0,15}', 'change' => '[1-9][0-9]{0,15}'])
    ->name('mes.planning.')
    ->controller(SchedulePlannerController::class)
    ->group(function () {
        Route::get('schedule', 'board')->name('schedule.board');
        Route::match(['put', 'patch'], 'schedule/orders/{workOrder}', 'updateOrder')->name('schedule.update');
        Route::patch('schedule/orders/{workOrder}/resize', 'resizeOrder')->name('schedule.resize');
        Route::get('schedule/changes', 'changes')->name('schedule.changes');
        Route::post('schedule/changes/{change}/undo', 'undo')->name('schedule.undo');
        Route::get('capacity', 'capacity')->name('capacity.index');
        Route::get('capacity/cell-orders', 'cellOrders')->name('capacity.cell-orders');
    });
