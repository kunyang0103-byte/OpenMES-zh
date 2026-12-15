<?php

use App\Http\Controllers\Api\Mes\Core\LabelTemplateController;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Route;

Route::prefix('api/mes/v1/settings/label-templates')
    ->middleware(['web', 'auth:web'])
    ->withoutMiddleware(HandleInertiaRequests::class)
    ->where(['labelTemplate' => '[1-9][0-9]{0,15}'])
    ->name('mes.core.settings.label-templates.')
    ->controller(LabelTemplateController::class)
    ->group(function () {
        Route::get('options', 'options')->name('options');
        Route::post('preview-draft', 'previewDraft')->name('preview-draft');
        Route::post('/', 'store')->name('store');
        Route::match(['put', 'patch'], '{labelTemplate}', 'update')->name('update');
        Route::post('{labelTemplate}/default', 'setDefault')->name('default');
        Route::delete('{labelTemplate}', 'destroy')->name('destroy');
        Route::get('{labelTemplate}/preview', 'preview')->name('preview');
    });
