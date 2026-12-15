<?php

use App\Http\Controllers\Api\Mes\Execution\QualityAnalyticsController;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Route;

Route::prefix('api/mes/v1/quality')
    ->middleware(['web', 'auth:web'])
    ->withoutMiddleware(HandleInertiaRequests::class)
    ->where(['scrapReason' => '[1-9][0-9]{0,15}'])
    ->name('mes.execution.quality-analytics.')
    ->controller(QualityAnalyticsController::class)
    ->group(function () {
        Route::get('analytics/overview', 'overview')->name('overview');
        Route::get('scrap-reasons', 'scrapReasons')->name('scrap-reasons.index');
        Route::post('scrap-reasons', 'storeScrapReason')->name('scrap-reasons.store');
        Route::match(['put', 'patch'], 'scrap-reasons/{scrapReason}', 'updateScrapReason')->name('scrap-reasons.update');
        Route::post('scrap-reasons/{scrapReason}/toggle-active', 'toggleScrapReason')->name('scrap-reasons.toggle');
        Route::delete('scrap-reasons/{scrapReason}', 'destroyScrapReason')->name('scrap-reasons.destroy');
    });
