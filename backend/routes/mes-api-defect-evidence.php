<?php

use App\Http\Controllers\Api\Mes\Execution\BadPartController;
use App\Http\Controllers\Api\Mes\Execution\BadPartEvidenceController;
use App\Http\Controllers\Api\Mes\Execution\DefectCodeController;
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

$defectIds = array_fill_keys(['defectCode', 'case', 'evidence', 'badPartEvidence'], '[1-9][0-9]{0,15}');
$defectWeb = [EnsurePasswordChanged::class, EnsureAfterSalesScope::class, HandleInertiaRequests::class, ValidateCsrfToken::class, AuthenticateSession::class];

Route::prefix('api/mes/v1/quality')->where($defectIds)->withoutMiddleware($defectWeb)
    ->middleware([ExecutionJson::class.':personal', ExecutionCsrf::class, ExecutionReceipt::class])->name('mes-execution.')->group(function () {
        Route::controller(DefectCodeController::class)->group(function () {
            Route::get('defect-codes', 'index')->name('defect-codes');
            Route::post('defect-codes', 'store')->name('defect-code-create');
            Route::match(['PUT', 'PATCH'], 'defect-codes/{defectCode}', 'update')->name('defect-code-update');
            Route::delete('defect-codes/{defectCode}', 'destroy')->name('defect-code-delete');
        });
        Route::controller(BadPartEvidenceController::class)->group(function () {
            Route::get('bad-parts/{case}/evidences', 'index')->name('bad-part-evidences');
            Route::post('bad-parts/{case}/evidences', 'store')->middleware('throttle:30,1')->name('bad-part-evidence-upload');
            Route::get('bad-parts/{case}/evidences/{evidence}', 'show')->name('bad-part-evidence');
            Route::delete('bad-parts/{case}/evidences/{badPartEvidence?}', 'destroy')->name('bad-part-evidence-delete');
        });
    });

Route::prefix('station-terminal/inline')->where($defectIds)->withoutMiddleware($defectWeb)
    ->middleware([ExecutionJson::class.':terminal', ExecutionCsrf::class, 'station.badge', ExecutionReceipt::class])->name('mes-inline.')->group(function () {
        Route::get('defect-codes', [DefectCodeController::class, 'index'])->name('defect-codes');
        Route::get('bad-parts/options', [BadPartController::class, 'options'])->name('bad-part-options');
        Route::post('bad-parts/{case}/evidences', [BadPartEvidenceController::class, 'store'])->middleware('throttle:30,1')->name('bad-part-evidence-upload');
        Route::post('label-reprint', [StationTerminalWorkController::class, 'reprintLabel'])->middleware('throttle:station-badge-ingress')->name('label-reprint');
    });
