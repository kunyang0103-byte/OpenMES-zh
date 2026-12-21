<?php

use App\Http\Controllers\Api\Mes\Engineering\MaterialMasterController;
use App\Http\Middleware\EnsureAfterSalesScope;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RejectMalformedModelKeys;
use App\Http\Requests\Api\Mes\Engineering\EngineeringEndpoint;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

Route::prefix('api/mes/v1/engineering')
    ->withoutMiddleware([
        EnsureAfterSalesScope::class, EnsurePasswordChanged::class, HandleInertiaRequests::class,
        ValidateCsrfToken::class, AuthenticateSession::class, SubstituteBindings::class, RejectMalformedModelKeys::class,
    ])
    ->where(['material' => '[1-9][0-9]{0,15}', 'materialType' => '[1-9][0-9]{0,15}', 'unitAlias' => '[1-9][0-9]{0,15}'])
    ->controller(MaterialMasterController::class)
    ->group(function () {
        Route::middleware(EngineeringEndpoint::class.':material-read')->group(function () {
            Route::get('materials/reference', 'reference');
            Route::get('materials/{material}', 'showMaterial');
            Route::get('materials/{material}/tracking-impact', 'trackingImpact');
            Route::get('materials/{material}/tracking-changes', 'trackingChanges');
            Route::get('material-types', 'materialTypes');
            Route::get('unit-aliases', 'unitAliases');
        });

        Route::middleware(EngineeringEndpoint::class.':materials')->group(function () {
            Route::match(['put', 'patch'], 'materials/{material}', 'updateMaterial');
            Route::post('materials/{material}/toggle-active', 'toggleMaterial');
            Route::delete('materials/{material}', 'destroyMaterial');

            Route::post('material-types', 'storeMaterialType');
            Route::match(['put', 'patch'], 'material-types/{materialType}', 'updateMaterialType');
            Route::delete('material-types/{materialType}', 'destroyMaterialType');

            Route::post('unit-aliases', 'storeUnitAlias');
            Route::match(['put', 'patch'], 'unit-aliases/{unitAlias}', 'updateUnitAlias');
            Route::delete('unit-aliases/{unitAlias}', 'destroyUnitAlias');
        });
    });
