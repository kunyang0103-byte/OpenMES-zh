<?php

use App\Http\Controllers\Api\Mes\Core\AuthController;
use App\Http\Controllers\Api\Mes\Core\HomeController;
use App\Http\Controllers\Api\Mes\Core\LotSequenceController;
use App\Http\Controllers\Api\Mes\Core\SettingsController;
use App\Http\Controllers\Api\Mes\Core\ShiftReportController;
use App\Http\Controllers\Api\Mes\Core\WallboardController;
use App\Http\Controllers\Api\Mes\Core\WorkerSettingsController;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Route;

Route::prefix('api/mes/v1')
    ->middleware('web')
    ->withoutMiddleware(HandleInertiaRequests::class)
    ->name('mes.core.')
    ->group(function () {
        Route::get('csrf-token', [AuthController::class, 'csrf'])->name('csrf');
        Route::get('me', [AuthController::class, 'me'])->name('me');
        Route::prefix('auth')->name('auth.')->controller(AuthController::class)->group(function () {
            Route::post('login', 'login')->middleware('throttle:10,1,mes-password:')->block()->name('login');
            Route::post('pin', 'pin')->middleware('throttle:5,1,mes-pin:')->block()->name('pin');
            Route::post('2fa', 'twoFactor')->middleware('throttle:5,1,mes-2fa:')->block()->name('2fa');
            Route::post('logout', 'logout')->block()->name('logout');
            Route::post('change-password', 'changePassword')->middleware('auth:web')->block()->name('change-password');
        });

        Route::middleware('auth:web')->group(function () {
            Route::get('home', HomeController::class)->name('home');
            Route::get('wallboard', [WallboardController::class, 'index'])->name('wallboard');
            Route::prefix('wallboard/staffing')->name('staffing.')->controller(WallboardController::class)->group(function () {
                Route::get('/', 'staffingIndex')->name('index');
                Route::match(['put', 'post'], '/', 'save')->name('save');
                Route::post('import-preview', 'preview')->name('preview');
                Route::post('import', 'import')->name('import');
                Route::get('export-template', 'export')->name('export');
            });

            Route::prefix('reports/shift-time')->controller(ShiftReportController::class)->group(function () {
                Route::get('/', 'index')->name('shift-time');
                Route::get('export', 'export')->name('shift-time.export');
                Route::post('corrections', 'store')->name('corrections.store');
                Route::post('corrections/{id}/approve', 'approve')->where('id', '[1-9][0-9]{0,15}')->name('corrections.approve');
                Route::post('corrections/{id}/reject', 'reject')->where('id', '[1-9][0-9]{0,15}')->name('corrections.reject');
            });

            Route::prefix('settings')->name('settings.')->controller(SettingsController::class)
                ->where(['station' => '[1-9][0-9]{0,15}', 'user' => '[1-9][0-9]{0,15}'])->group(function () {
                    Route::get('account-pin', 'accountPin')->name('account-pin');
                    Route::put('account-pin', 'accountPin')->middleware('throttle:10,1,mes-account-pin:')->block()->name('account-pin-update');
                    Route::get('terminals', 'terminals')->name('terminals');
                    Route::post('terminals/{station}/bind', 'bind')->block()->name('bind');
                    Route::delete('terminals/{station}/binding', 'unbind')->name('unbind');
                    Route::delete('terminals/bindings/{terminal}', 'unbindTerminal')->where('terminal', '[1-9][0-9]{0,15}')->name('terminal-binding-delete');
                    Route::post('badges/{user}', 'assignBadge')->name('badge');
                    Route::delete('badges/{user}', 'revokeBadge')->name('revoke');
                    Route::controller(WorkerSettingsController::class)->group(function () {
                        Route::get('workers', 'workers')->name('workers');
                        Route::post('workers', 'createWorker')->name('workers.create');
                        Route::post('workers/batch', 'batchCreateWorkers')->name('workers.batch');
                        Route::post('workers/batch-update', 'batchUpdateWorkers')->name('workers.batch-update');
                        Route::patch('workers/{user}', 'updateWorker')->name('workers.update');
                        Route::post('workers/{user}/enable-workbench', 'enableWorkbenchLogin')->name('workers.enable-workbench');
                        Route::post('crafts/presets', 'seedCraftPresets')->name('crafts.presets');
                    });
                    Route::get('users', 'users')->name('users');
                    Route::post('users', 'saveUser')->name('user-create');
                    Route::post('users/batch', 'batchCreateUsers')->name('user-batch-create');
                    Route::get('users/{user}', 'showUser')->name('user');
                    Route::match(['put', 'patch'], 'users/{user}', 'saveUser')->name('user-update');
                    Route::put('users/{user}/roles', 'saveUser')->name('user-roles');
                    Route::get('roles', 'roles')->name('roles');
                    Route::get('certifications', 'certifications')->name('certifications');
                    Route::post('certifications', 'saveCertification')->name('certifications.save');
                    Route::delete('certifications/{id}', 'deleteCertification')->where('id', '[1-9][0-9]{0,15}')->name('certifications.delete');
                    Route::get('people', 'people')->name('people');
                    Route::get('qualifications', 'qualifications')->name('qualifications');
                    Route::post('qualifications', 'saveQualification')->name('qualifications.save');
                    Route::post('qualifications/{qualification}/approve', 'approveQualification')->where('qualification', '[1-9][0-9]{0,15}')->name('qualifications.approve');
                    Route::delete('qualifications/{qualification}', 'deleteQualification')->where('qualification', '[1-9][0-9]{0,15}')->name('qualifications.delete');
                    Route::get('crafts', 'crafts')->name('crafts');
                    Route::post('crafts', 'saveCraft')->name('crafts.save');
                    Route::match(['put', 'patch'], 'crafts/{craft}', 'saveCraft')->where('craft', '[1-9][0-9]{0,15}')->name('crafts.update');
                    Route::delete('crafts/{craft}', 'deleteCraft')->where('craft', '[1-9][0-9]{0,15}')->name('crafts.delete');
                    Route::get('user-crafts', 'userCrafts')->name('user-crafts');
                    Route::put('user-crafts/{user}', 'saveUserCrafts')->name('user-crafts.update');
                    Route::post('user-crafts/batch', 'batchUserCrafts')->name('user-crafts.batch');
                    Route::get('capability-packs', 'capabilityPacks')->name('capability-packs');
                    Route::post('capability-packs', 'saveCapabilityPack')->name('capability-packs.save');
                    Route::match(['put', 'patch'], 'capability-packs/{pack}', 'saveCapabilityPack')->where('pack', '[1-9][0-9]{0,15}')->name('capability-packs.update');
                    Route::delete('capability-packs/{pack}', 'deleteCapabilityPack')->where('pack', '[1-9][0-9]{0,15}')->name('capability-packs.delete');
                    Route::get('label-templates', 'labelTemplates')->name('label-templates');
                    Route::prefix('lot-sequences')->name('lot-sequences.')->controller(LotSequenceController::class)
                        ->where(['lotSequence' => '[1-9][0-9]{0,15}'])->group(function () {
                            Route::get('/', 'index')->name('index');
                            Route::get('options', 'options')->name('options');
                            Route::post('preview', 'preview')->name('preview');
                            Route::post('/', 'store')->name('store');
                            Route::match(['put', 'patch'], '{lotSequence}', 'update')->name('update');
                            Route::delete('{lotSequence}', 'destroy')->name('destroy');
                        });
                    Route::get('erp-sync', 'erpSync')->name('erp-sync');
                    Route::post('erp-sync/trigger', 'triggerErpSync')->middleware('throttle:10,1')->name('erp-trigger');
                    Route::get('erp-sync/jobs/{run}', 'erpSyncJob')->where('run', '[1-9][0-9]{0,15}')->name('erp-job');
                    Route::get('audit-logs', 'auditLogs')->name('audit-logs');

                    Route::get('station-terminals', 'stationTerminals')->name('station-terminals');
                    Route::post('station-terminals/{station}/bind', 'bind')->block()->name('station-bind');
                    Route::delete('station-terminals/{station}/binding', 'unbind')->name('station-unbind');
                    Route::get('user-badges', 'badges')->name('user-badges');
                    Route::post('user-badges/{user}', 'assignBadge')->name('user-badge');
                    Route::delete('user-badges/{user}', 'revokeBadge')->name('user-badge-revoke');
                    Route::get('erp-sync/status', 'erpSync')->name('erp-status');
                });
        });
    });
