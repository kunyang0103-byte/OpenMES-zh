<?php

use App\Http\Controllers\Web\Operator\OperatorHandoffController;
use App\Http\Controllers\Web\Operator\ShiftSupportController;
use Illuminate\Support\Facades\Route;

Route::prefix('handoff')->name('handoff.')->controller(OperatorHandoffController::class)->group(function () {
    Route::post('/', 'begin')->name('begin');
    Route::get('/resume', 'resume')->name('resume');
    Route::post('/take-over', 'takeOver')->name('take-over');
});

Route::prefix('shift-support')->name('shift-support.')->controller(ShiftSupportController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->name('store');
    Route::delete('/{grant}', 'destroy')->whereNumber('grant')->name('destroy');
});
