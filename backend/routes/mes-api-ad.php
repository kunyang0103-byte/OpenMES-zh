<?php

use App\Http\Controllers\Api\Mes\Core\AdDirectoryController;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Route;

Route::prefix('api/mes/v1/settings/ad-directory')
    ->middleware(['web', 'auth:web'])
    ->withoutMiddleware(HandleInertiaRequests::class)
    ->controller(AdDirectoryController::class)
    ->name('mes.ad.')
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::put('config', 'save')->name('save');
        Route::post('test-connection', 'test')->middleware('throttle:10,1,mes-ad-test:')->name('test');
        Route::post('ous', 'browseOus')->middleware('throttle:10,1,mes-ad-ous:')->name('ous');
        Route::post('sync', 'sync')->middleware('throttle:10,1,mes-ad-sync:')->name('sync');
        Route::post('apply-role-rules', 'applyRoleRules')->middleware('throttle:10,1,mes-ad-rules:')->name('apply-role-rules');
        Route::get('users', 'users')->name('users');
        Route::patch('users/{user}', 'update')->where('user', '[1-9][0-9]{0,15}')->name('update');
        Route::get('runs', 'runs')->name('runs');
    });
