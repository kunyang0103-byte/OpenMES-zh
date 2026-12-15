<?php

use App\Http\Controllers\Api\Mes\Maintenance\MaintenanceController;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Route;

Route::prefix('api/mes/v1/maintenance')
    ->middleware(['web', 'auth:web'])
    ->withoutMiddleware(HandleInertiaRequests::class)
    ->where(['tool' => '[1-9][0-9]{0,15}', 'schedule' => '[1-9][0-9]{0,15}', 'event' => '[1-9][0-9]{0,15}'])
    ->name('mes.maintenance.')
    ->controller(MaintenanceController::class)
    ->group(function () {
        Route::get('options', 'options')->name('options');
        Route::get('calibration-alerts', 'calibrationAlerts')->name('calibration-alerts');

        Route::get('tools', 'tools')->name('tools.index');
        Route::post('tools', 'saveTool')->name('tools.store');
        Route::match(['put', 'patch'], 'tools/{tool}', 'saveTool')->name('tools.update');
        Route::delete('tools/{tool}', 'deleteTool')->name('tools.destroy');

        Route::get('schedules', 'schedules')->name('schedules.index');
        Route::post('schedules', 'saveSchedule')->name('schedules.store');
        Route::match(['put', 'patch'], 'schedules/{schedule}', 'saveSchedule')->name('schedules.update');
        Route::post('schedules/{schedule}/toggle-active', 'toggleActive')->name('schedules.toggle-active');
        Route::post('schedules/generate', 'generate')->name('schedules.generate');
        Route::delete('schedules/{schedule}', 'deleteSchedule')->name('schedules.destroy');

        Route::get('events', 'events')->name('events.index');
        Route::post('events', 'saveEvent')->name('events.store');
        Route::match(['put', 'patch'], 'events/{event}', 'saveEvent')->name('events.update');
        Route::delete('events/{event}', 'deleteEvent')->name('events.destroy');
        Route::post('events/{event}/start', 'start')->name('events.start');
        Route::post('events/{event}/complete', 'complete')->name('events.complete');
        Route::post('events/{event}/cancel', 'cancel')->name('events.cancel');
    });
