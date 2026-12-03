<?php

use App\Http\Controllers\Web\Operator\StationTerminalWorkController;
use Illuminate\Support\Facades\Route;

Route::prefix('station-terminal')->name('station-terminal.')->controller(StationTerminalWorkController::class)->group(function () {
    Route::get('/', 'page')->name('page');
    Route::middleware('station.badge')->group(function () {
        Route::get('work', 'work')->name('work');
        Route::post('scan', 'scan')->name('scan');
        Route::post('action', 'action')->name('action');
        Route::get('label/{unit}', 'label')->whereNumber('unit')->name('label');
    });
});
