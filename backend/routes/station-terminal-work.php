<?php

use App\Http\Controllers\Api\Mes\Execution\TerminalInlineController;
use App\Http\Controllers\Api\Mes\Execution\UnitShortageController;
use App\Http\Controllers\Web\Operator\MobileInspectionPhotoController;
use App\Http\Controllers\Web\Operator\StationMaterialSignController;
use App\Http\Controllers\Web\Operator\StationTerminalWorkController;
use App\Http\Middleware\EnsureAfterSalesScope;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Requests\Api\Mes\Execution\ExecutionCsrf;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionReceipt;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

Route::post('station-terminal/inline/shortages/request', [UnitShortageController::class, 'request'])
    ->withoutMiddleware([EnsurePasswordChanged::class, EnsureAfterSalesScope::class, HandleInertiaRequests::class, ValidateCsrfToken::class, AuthenticateSession::class])
    ->middleware([ExecutionJson::class.':terminal', ExecutionCsrf::class, 'station.badge', ExecutionReceipt::class])
    ->name('mes-inline.shortage-request');

Route::prefix('station-terminal')->name('station-terminal.')->controller(StationTerminalWorkController::class)->group(function () {
    Route::get('/', 'page')->name('page');
    Route::middleware('station.badge')->group(function () {
        Route::prefix('inline/secondary-sign')->name('secondary-sign.')->middleware('throttle:station-badge-ingress')
            ->controller(TerminalInlineController::class)->group(function () {
                Route::post('identify', 'identifySecondary')->name('identify');
                Route::post('execute', 'executeSecondary')->name('execute');
            });
        Route::get('work', 'work')->name('work');
        Route::post('scan', 'scan')->name('scan');
        Route::post('action', 'action')->name('action');
        Route::post('exceptions', 'openException')->name('exceptions.open');
        Route::post('exceptions/{exception}/resolve', 'resolveException')->whereNumber('exception')->name('exceptions.resolve');
        Route::post('crew-checkin', 'crew')->name('crew-checkin');
        Route::post('crew-checkout', 'crew')->name('crew-checkout');
        Route::prefix('material-sign')->name('material-sign.')->controller(StationMaterialSignController::class)->group(function () {
            Route::get('queue', 'queue')->name('queue');
            Route::post('authorize', 'authorizeSigner')->middleware('throttle:station-badge-ingress')->name('authorize');
            Route::post('scan', 'scan')->name('scan');
            Route::post('batch-sign', 'batchSign')->name('batch-sign');
        });
        Route::get('label/{unit}', 'label')->whereNumber('unit')->name('label');
        Route::get('inspection-photos/{evidence}', 'inspectionPhoto')->whereNumber('evidence')->name('inspection-photo');
        Route::get('sop-media/{media}', 'sopMedia')->where('media', '[1-9][0-9]{0,15}')->name('sop-media');
        Route::get('reference-photos/{order}/{step}/{photo}', 'referencePhoto')->whereNumber(['order', 'step', 'photo'])->name('reference-photo');
    });
});

Route::get('/inspection-photo', [MobileInspectionPhotoController::class, 'page'])->name('inspection-photo.page');
