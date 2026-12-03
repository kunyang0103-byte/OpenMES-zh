<?php

use App\Http\Controllers\Web\Operator\RouteDesignController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('operator')->name('operator.routing.')->controller(RouteDesignController::class)->group(function () {
    Route::get('standard-actions', 'actions')->name('actions');
    Route::post('standard-actions/{segment?}', 'storeAction')->whereNumber('segment')->name('actions.store');
    Route::get('product-routes', 'index')->name('index');
    Route::get('product-routes/{revision}', 'show')->whereNumber('revision')->name('show');
    Route::post('product-routes/{revision}/draft', 'start')->whereNumber('revision')->name('start');
    Route::put('product-routes/{revision}/draft', 'save')->whereNumber('revision')->name('save');
    Route::delete('product-routes/{revision}/draft', 'discard')->whereNumber('revision')->name('discard');
    Route::post('product-routes/{revision}/approve', 'approve')->whereNumber('revision')->name('approve');
    Route::post('product-routes/{revision}/publish', 'publish')->whereNumber('revision')->name('publish');
    Route::post('product-routes/{revision}/operation-templates', 'storeOperation')->whereNumber('revision')->name('operations.store');
});
