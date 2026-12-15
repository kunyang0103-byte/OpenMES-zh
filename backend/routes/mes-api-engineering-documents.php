<?php

use App\Http\Controllers\Api\Mes\Engineering\EngineeringDocumentController;
use App\Http\Middleware\EnsureAfterSalesScope;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Requests\Api\Mes\Engineering\EngineeringEndpoint;
use App\Http\Requests\Api\Mes\Execution\ExecutionCsrf;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

$documentIds = array_fill_keys(['workOrder', 'document'], '[1-9][0-9]{0,15}');

Route::prefix('api/mes/v1/engineering/documents')->middleware(['web', 'auth:web', EngineeringEndpoint::class])
    ->withoutMiddleware(HandleInertiaRequests::class)->where(['document' => $documentIds['document']])
    ->name('mes.engineering.documents.')->controller(EngineeringDocumentController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('throttle:30,1')->name('store');
        Route::get('{document}/download', 'download')->name('download');
        Route::get('{document}/viewer-url', 'viewerUrl')->name('viewer-url');
        Route::post('{document}/release', 'release')->name('release');
        Route::post('{document}/obsolete', 'obsolete')->name('obsolete');
        Route::delete('{document}', 'destroy')->name('destroy');
    });

Route::prefix('api/mes/v1/orders')->middleware(['web', 'auth:web'])
    ->withoutMiddleware(HandleInertiaRequests::class)->where($documentIds)
    ->name('mes.orders.engineering-documents.')->controller(EngineeringDocumentController::class)->group(function () {
        Route::get('{workOrder}/engineering-documents', 'orderDocuments')->name('index');
        Route::get('{workOrder}/engineering-documents/{document}/viewer-url', 'orderViewerUrl')->name('viewer-url');
        Route::get('{workOrder}/engineering-documents/{document}/download', 'orderDownload')->name('download');
    });

Route::prefix('station-terminal/inline/engineering-documents')->where($documentIds)
    ->withoutMiddleware([EnsurePasswordChanged::class, EnsureAfterSalesScope::class, HandleInertiaRequests::class, ValidateCsrfToken::class, AuthenticateSession::class])
    ->middleware([ExecutionJson::class.':terminal', ExecutionCsrf::class, 'station.badge'])
    ->name('mes-inline.engineering-documents.')->controller(EngineeringDocumentController::class)->group(function () {
        Route::get('orders/{workOrder}', 'terminalOrderDocuments')->name('index');
        Route::get('orders/{workOrder}/{document}/viewer-url', 'terminalViewerUrl')->name('viewer-url');
        Route::get('orders/{workOrder}/{document}/download', 'terminalDownload')->name('download');
    });
