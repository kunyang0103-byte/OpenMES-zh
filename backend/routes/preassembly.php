<?php

use App\Http\Controllers\Web\PreassemblyController;
use Illuminate\Support\Facades\Route;

Route::prefix('preassembly')->name('preassembly.')->middleware('role:Operator|Supervisor|Admin')->controller(PreassemblyController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/batches', 'create')->name('create');
    Route::post('/allocations', 'allocate')->name('allocate');
    Route::post('/bindings/{binding}/detach', 'detach')->whereNumber('binding')->name('detach');
    Route::post('/batches/{batch}/receive', 'receive')->whereNumber('batch')->name('receive');
    Route::post('/batches/{batch}/inspect', 'inspect')->whereNumber('batch')->name('inspect');
    Route::get('/labels/{code}', 'label')->name('label');
});
