<?php

use App\Http\Controllers\Api\Mes\Execution\AndonDowntimeController;
use App\Http\Middleware\EnsureAfterSalesScope;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Requests\Api\Mes\Execution\ExecutionCsrf;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

$andonIds = array_fill_keys(['issue', 'action', 'downtime', 'issueType', 'downtimeReason'], '[1-9][0-9]{0,15}');

Route::prefix('api/mes/v1/andon')->middleware(['web', 'auth:web'])
    ->withoutMiddleware(HandleInertiaRequests::class)->where($andonIds)
    ->name('mes.andon.')->controller(AndonDowntimeController::class)->group(function () {
        Route::get('summary', 'summary')->name('summary');
        Route::get('issues', 'issues')->name('issues');
        Route::post('issues', 'report')->name('report');
        Route::post('issues/{issue}/acknowledge', 'transition')->name('acknowledge');
        Route::post('issues/{issue}/resolve', 'transition')->name('resolve');
        Route::post('issues/{issue}/close', 'transition')->name('close');
        Route::get('issues/{issue}/actions', 'actions')->name('actions');
        Route::post('issues/{issue}/actions', 'addAction')->name('actions.add');
        Route::post('actions/{action}/start', 'transitionAction')->name('actions.start');
        Route::post('actions/{action}/complete', 'transitionAction')->name('actions.complete');
        Route::post('actions/{action}/verify', 'transitionAction')->name('actions.verify');
        Route::get('downtimes', 'downtimes')->name('downtimes');
        Route::post('downtimes/start', 'start')->name('start');
        Route::post('downtimes/{downtime}/stop', 'stop')->name('stop');

        Route::get('issue-types', 'dictionary')->name('types.index');
        Route::post('issue-types', 'save')->name('types.store');
        Route::match(['put', 'patch'], 'issue-types/{issueType}', 'save')->name('types.update');
        Route::post('issue-types/{issueType}/toggle-active', 'save')->name('types.toggle');
        Route::delete('issue-types/{issueType}', 'save')->name('types.destroy');
        Route::get('downtime-reasons', 'dictionary')->name('reasons.index');
        Route::post('downtime-reasons', 'save')->name('reasons.store');
        Route::match(['put', 'patch'], 'downtime-reasons/{downtimeReason}', 'save')->name('reasons.update');
        Route::post('downtime-reasons/{downtimeReason}/toggle-active', 'save')->name('reasons.toggle');
        Route::delete('downtime-reasons/{downtimeReason}', 'save')->name('reasons.destroy');
    });

Route::prefix('station-terminal/inline/andon')->where($andonIds)
    ->withoutMiddleware([EnsurePasswordChanged::class, EnsureAfterSalesScope::class, HandleInertiaRequests::class, ValidateCsrfToken::class, AuthenticateSession::class])
    ->middleware([ExecutionJson::class.':terminal', ExecutionCsrf::class, 'station.badge'])
    ->name('mes-inline.andon.')->controller(AndonDowntimeController::class)->group(function () {
        Route::get('options', 'options')->name('options');
        Route::post('issues', 'report')->name('report');
        Route::post('downtime/start', 'start')->name('start');
        Route::post('downtime/{downtime}/stop', 'stop')->name('stop');
    });
