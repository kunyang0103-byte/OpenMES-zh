<?php

use App\Http\Controllers\Api\Mes\Core\IntegrationsController;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Route;

Route::prefix('api/mes/v1/settings')
    ->middleware(['web', 'auth:web'])
    ->withoutMiddleware(HandleInertiaRequests::class)
    ->group(function () {
        Route::prefix('webhooks')
            ->name('mes.core.settings.webhooks.')
            ->controller(IntegrationsController::class)
            ->where(['webhook' => '[1-9][0-9]{0,15}'])
            ->group(function () {
                Route::get('/', 'webhooks')->name('index');
                Route::post('/', 'storeWebhook')->name('store');
                Route::put('allowlist', 'updateAllowlist')->name('allowlist');
                Route::match(['put', 'patch'], '{webhook}', 'updateWebhook')->name('update');
                Route::post('{webhook}/toggle', 'toggleWebhook')->name('toggle');
                Route::post('{webhook}/test', 'testWebhook')->name('test');
                Route::get('{webhook}/deliveries', 'webhookDeliveries')->name('deliveries');
                Route::delete('{webhook}', 'destroyWebhook')->name('destroy');
            });

        Route::prefix('api-keys')
            ->name('mes.core.settings.api-keys.')
            ->controller(IntegrationsController::class)
            ->where(['apiKey' => '[1-9][0-9]{0,15}'])
            ->group(function () {
                Route::get('/', 'apiKeys')->name('index');
                Route::post('/', 'storeApiKey')->name('store');
                Route::match(['put', 'patch'], '{apiKey}', 'updateApiKey')->name('update');
                Route::post('{apiKey}/toggle', 'toggleApiKey')->name('toggle');
                Route::delete('{apiKey}', 'destroyApiKey')->name('destroy');
            });
    });
