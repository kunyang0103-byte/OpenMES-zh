<?php

use App\Http\Controllers\Api\Mes\Engineering\BomController;
use App\Http\Controllers\Api\Mes\Engineering\LineWorkstationController;
use App\Http\Controllers\Api\Mes\Engineering\MaterialMasterController;
use App\Http\Controllers\Api\Mes\Engineering\ProductController;
use App\Http\Controllers\Api\Mes\Engineering\RouteImportController;
use App\Http\Controllers\Api\Mes\Engineering\RouteSopMediaController;
use App\Http\Controllers\Api\Mes\Engineering\RouteVersionController;
use App\Http\Controllers\Api\Mes\Engineering\StandardActionController;
use App\Http\Middleware\EnsureAfterSalesScope;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RejectMalformedModelKeys;
use App\Http\Requests\Api\Mes\Engineering\EngineeringEndpoint;
use App\Http\Requests\Api\Mes\Engineering\RouteRequest;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

Route::prefix('api/mes/v1/engineering')
    ->withoutMiddleware([
        EnsureAfterSalesScope::class, EnsurePasswordChanged::class, HandleInertiaRequests::class,
        ValidateCsrfToken::class, AuthenticateSession::class, SubstituteBindings::class, RejectMalformedModelKeys::class,
    ])->group(function () {
        Route::controller(ProductController::class)->group(function () {
            Route::middleware(EngineeringEndpoint::class.':read')->group(function () {
                Route::get('products', 'index');
                Route::get('products/{product}', 'show');
                Route::get('products/{product}/subassembly-tree', 'subassemblyTree');
                Route::get('products/{product}/revisions', 'revisionIndex');
                Route::get('revisions/{revision}', 'revisionShow');
                Route::get('products/{product}/templates', 'templateIndex');
                Route::get('templates/{template}', 'templateShow');
            });
            Route::middleware(EngineeringEndpoint::class.':configure')->group(function () {
                Route::post('products', 'store');
                Route::match(['put', 'patch'], 'products/{product}', 'update');
                Route::post('products/{product}/toggle-active', 'toggle');
                Route::post('products/{product}/templates', 'templateStore');
                Route::match(['put', 'patch'], 'templates/{template}', 'templateUpdate');
                Route::post('templates/{template}/toggle-active', 'templateToggle');
            });
            Route::middleware(EngineeringEndpoint::class.':product-engineering')->group(function () {
                Route::post('products/quick-start', 'quickStart');
                Route::post('products/{product}/revisions', 'revisionStore');
                Route::match(['put', 'patch'], 'revisions/{revision}', 'revisionUpdate');
                Route::post('revisions/{revision}/associate-template', 'associate')->name('mes.engineering.revisions.associate');
                Route::post('revisions/{revision}/release', 'release');
                Route::post('revisions/{revision}/obsolete', 'obsolete');
            });
            Route::delete('products/{product}', 'destroy')->middleware(EngineeringEndpoint::class.':production');
        });

        Route::controller(MaterialMasterController::class)->middleware(EngineeringEndpoint::class.':materials')->group(function () {
            Route::post('materials/batch-tracking-impact', 'batchTrackingImpact');
            Route::post('materials/batch-tracking', 'batchTracking');
        });

        Route::controller(BomController::class)->group(function () {
            Route::get('materials', 'materials')->middleware(EngineeringEndpoint::class.':material-read');
            Route::post('materials', 'materialStore')->middleware(EngineeringEndpoint::class.':materials');
            Route::get('templates/{template}/bom', 'index')->middleware(EngineeringEndpoint::class.':read');
            Route::get('templates/{template}/bom/snapshots', 'snapshots')->middleware(EngineeringEndpoint::class.':route-snapshot');
            Route::middleware(EngineeringEndpoint::class.':product-engineering')->group(function () {
                Route::post('templates/{template}/bom', 'store');
                Route::post('templates/{template}/bom/sync-from-snapshot', 'syncFromSnapshot');
                Route::match(['put', 'patch'], 'templates/{template}/bom/{item}', 'update');
                Route::delete('templates/{template}/bom/{item}', 'destroy');
                Route::post('bom-import/preview', 'previewImport');
                Route::post('bom-import/commit', 'commitImport');
                Route::post('templates/{template}/bom/import-preview', 'previewImport');
                Route::post('templates/{template}/bom/import', 'commitImport');
            });
        });

        Route::controller(LineWorkstationController::class)->group(function () {
            Route::middleware(EngineeringEndpoint::class.':read')->group(function () {
                Route::get('lines', 'index');
                Route::get('lines/{line}', 'show');
                Route::get('warehouses', 'warehouses');
                Route::get('workstations', 'stationIndex');
                Route::get('workstations/{workstation}', 'stationShow');
                Route::get('crafts', 'crafts');
            });
            Route::middleware(EngineeringEndpoint::class.':configure')->group(function () {
                Route::post('lines', 'store');
                Route::match(['put', 'patch'], 'lines/{line}', 'update');
                Route::post('lines/{line}/toggle-active', 'toggle');
                Route::post('lines/{line}/product-types', 'syncProducts')->name('mes.engineering.lines.product-types');
                Route::post('lines/{line}/workstations', 'stationStore');
                Route::post('workstations', 'stationStore')->name('mes.engineering.workstations.store');
                Route::match(['put', 'patch'], 'workstations/{workstation}', 'stationUpdate');
                Route::post('workstations/{workstation}/toggle-active', 'stationToggle');
            });
            Route::middleware(EngineeringEndpoint::class.':production')->group(function () {
                Route::delete('lines/{line}', 'destroy');
                Route::delete('workstations/{workstation}', 'stationDestroy');
            });
            Route::get('capabilities', 'capabilityIndex')->middleware(EngineeringEndpoint::class.':capability-read');
            Route::middleware(EngineeringEndpoint::class.':capability')->group(function () {
                Route::post('capabilities', 'capabilityStore');
                Route::match(['put', 'patch'], 'capabilities/{capability}', 'capabilityUpdate');
                Route::post('capabilities/{capability}/toggle-active', 'capabilityToggle');
            });
        });

        Route::controller(StandardActionController::class)->group(function () {
            Route::middleware(EngineeringEndpoint::class.':read')->group(function () {
                Route::get('standard-actions', 'index');
                Route::get('operation-templates', 'operationIndex');
                Route::get('inspection-presets', 'inspectionPresets');
            });
            Route::middleware(EngineeringEndpoint::class)->group(function () {
                Route::post('standard-actions', 'store');
                Route::post('standard-actions/{segment}/versions', 'store');
                Route::post('operation-templates', 'operationStore');
                Route::post('revisions/{revision}/operation-templates', 'operationStore');
                Route::delete('operation-templates/{operationTemplate}', 'operationDestroy');
            });
        });

        Route::prefix('import')->middleware(EngineeringEndpoint::class)->controller(RouteImportController::class)->group(function () {
            Route::post('inspection-excel', 'inspection');
            Route::post('picking-excel', 'picking');
            Route::post('staffing-excel', 'staffing');
        });

        Route::prefix('routes/{revision}/sop-media')->controller(RouteSopMediaController::class)->group(function () {
            Route::get('/', 'index')->middleware(EngineeringEndpoint::class.':route');
            Route::post('/', 'store')->middleware(EngineeringEndpoint::class);
            Route::get('{media}', 'show')->middleware(EngineeringEndpoint::class.':route-media')->name('mes.engineering.sop-media.show');
            Route::delete('{media}', 'destroy')->middleware(EngineeringEndpoint::class);
        });

        Route::controller(RouteVersionController::class)->group(function () {
            Route::get('routes', 'index')->middleware(EngineeringEndpoint::class.':route');
            Route::get('route-blueprints', 'blueprints')->middleware(EngineeringEndpoint::class.':read');
            Route::post('routes/{revision}/apply-blueprint', 'applyBlueprint')->middleware(EngineeringEndpoint::class);
            foreach (['routes/{revision}', 'revisions/{revision}/route'] as $path) {
                Route::middleware(EngineeringEndpoint::class.':route')->group(function () use ($path) {
                    Route::get($path, 'show');
                    Route::get($path.'/options', 'options');
                    Route::get($path.'/inspection', 'inspection');
                    Route::get($path.'/draft/receipts/{requestId}', 'receipt')->where('requestId', RouteRequest::REQUEST_ID);
                    Route::post($path.'/simulate', 'simulate');
                    Route::post($path.'/validate', 'validateDesign');
                });
                Route::middleware(EngineeringEndpoint::class)->group(function () use ($path) {
                    Route::post($path.'/draft', 'start');
                    Route::delete($path.'/draft', 'discard');
                    Route::post($path.'/publish', 'publish');
                });
                Route::put($path.'/draft', 'save')->middleware(EngineeringEndpoint::class.':route-save');
                Route::post($path.'/approve', 'approve')->middleware(EngineeringEndpoint::class.':quality');
            }
        });
    });
