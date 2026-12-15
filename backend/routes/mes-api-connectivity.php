<?php

use App\Http\Controllers\Api\Mes\Connectivity\ConnectivityController;
use App\Http\Controllers\Api\Mes\Execution\TestLogImportController;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Route;

Route::post('api/mes/v1/orders/{workOrder}/testing/import-jsonl', [TestLogImportController::class, 'import'])
    ->middleware(['web', 'auth:web', 'throttle:30,1'])->withoutMiddleware(HandleInertiaRequests::class)
    ->where(['workOrder' => '[1-9][0-9]{0,15}'])->name('mes.orders.testing.import-jsonl');

Route::prefix('api/mes/v1/connectivity')->middleware(['web', 'auth:web'])
    ->withoutMiddleware(HandleInertiaRequests::class)
    ->where(array_fill_keys(['connection', 'topic', 'mapping', 'tag', 'counter', 'reading', 'workstation', 'token'], '[1-9][0-9]{0,15}'))
    ->name('mes.connectivity.')->controller(ConnectivityController::class)->group(function () {
        Route::get('options', 'options')->name('options');
        Route::get('connections', 'connections')->name('connections.index');
        Route::post('connections', 'saveConnection')->name('connections.store');
        Route::get('connections/{connection}', 'show')->name('connections.show');
        Route::match(['put', 'patch'], 'connections/{connection}', 'saveConnection')->name('connections.update');
        Route::post('connections/{connection}/toggle', 'toggle')->name('connections.toggle');
        Route::delete('connections/{connection}', 'destroyConnection')->name('connections.destroy');
        Route::get('connections/{connection}/messages', 'messages')->name('connections.messages');

        Route::get('connections/{connection}/topics', 'topics')->name('topics.index');
        Route::post('connections/{connection}/topics', 'saveTopic')->name('topics.store');
        Route::match(['put', 'patch'], 'connections/{connection}/topics/{topic}', 'saveTopic')->name('topics.update');
        Route::delete('connections/{connection}/topics/{topic}', 'destroyTopic')->name('topics.destroy');
        Route::post('connections/{connection}/topics/{topic}/mappings', 'saveMapping')->name('mappings.store');
        Route::match(['put', 'patch'], 'connections/{connection}/topics/{topic}/mappings/{mapping}', 'saveMapping')->name('mappings.update');
        Route::delete('connections/{connection}/topics/{topic}/mappings/{mapping}', 'destroyMapping')->name('mappings.destroy');
        Route::get('connections/{connection}/tags', 'tags')->name('tags.index');
        Route::post('connections/{connection}/tags', 'saveTag')->name('tags.store');
        Route::match(['put', 'patch'], 'connections/{connection}/tags/{tag}', 'saveTag')->name('tags.update');
        Route::delete('connections/{connection}/tags/{tag}', 'destroyTag')->name('tags.destroy');

        Route::get('counters', 'counters')->name('counters.index');
        Route::post('counters/register', 'register')->name('counters.register');
        Route::match(['put', 'patch'], 'counters/{counter}', 'configure')->name('counters.update');
        Route::post('counters/{counter}/reset', 'reset')->name('counters.reset');
        Route::get('counters/{counter}/readings', 'readings')->name('counters.readings');
        Route::post('counters/{counter}/readings/{reading}/review', 'review')->name('counters.review');
        Route::post('counters/{counter}/simulate', 'simulate')->name('counters.simulate');
        Route::get('monitor', 'monitor')->name('monitor.index');
        Route::post('monitor/workstations/{workstation}/state', 'state')->name('monitor.state');
        Route::get('gateway-tokens', 'gatewayTokens')->name('gateway-tokens.index');
        Route::post('gateway-tokens', 'storeGatewayToken')->name('gateway-tokens.store');
        Route::delete('gateway-tokens/{token}', 'destroyGatewayToken')->name('gateway-tokens.destroy');
    });
