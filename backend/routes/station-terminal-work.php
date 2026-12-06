<?php

use App\Http\Controllers\Web\Operator\StationTerminalWorkController;
use App\Http\Controllers\Web\Operator\MobileInspectionPhotoController;
use Illuminate\Support\Facades\Route;

Route::prefix('station-terminal')->name('station-terminal.')->controller(StationTerminalWorkController::class)->group(function () {
    Route::get('/', 'page')->name('page');
    Route::middleware('station.badge')->group(function () {
        Route::get('work', 'work')->name('work');
        Route::post('scan', 'scan')->name('scan');
        Route::post('action', 'action')->name('action');
        Route::get('label/{unit}', 'label')->whereNumber('unit')->name('label');
        Route::get('inspection-photos/{evidence}', 'inspectionPhoto')->whereNumber('evidence')->name('inspection-photo');
    });
});

Route::get('/inspection-photo', [MobileInspectionPhotoController::class, 'page'])->name('inspection-photo.page');
