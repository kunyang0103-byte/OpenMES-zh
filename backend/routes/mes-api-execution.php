<?php

use App\Http\Controllers\Api\Mes\Execution\BadPartController;
use App\Http\Controllers\Api\Mes\Execution\LinesideWarehouseController;
use App\Http\Controllers\Api\Mes\Execution\MobilePhotoApiController;
use App\Http\Controllers\Api\Mes\Execution\OrderPackagingController;
use App\Http\Controllers\Api\Mes\Execution\OrderTravelerController;
use App\Http\Controllers\Api\Mes\Execution\PreassemblyApiController;
use App\Http\Controllers\Api\Mes\Execution\QualityController;
use App\Http\Controllers\Api\Mes\Execution\ShippingController;
use App\Http\Controllers\Api\Mes\Execution\StationReworkController;
use App\Http\Controllers\Api\Mes\Execution\TerminalInlineController;
use App\Http\Controllers\Api\Mes\Execution\TraceController;
use App\Http\Middleware\EnsureAfterSalesScope;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Requests\Api\Mes\Execution\ExecutionCsrf;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionReceipt;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

foreach (['id', 'workOrder', 'serialUnit', 'evidence', 'media', 'report', 'batch', 'binding', 'case', 'inspection', 'result', 'plan', 'shipment', 'item', 'test', 'carton', 'pallet', 'container', 'warehouse', 'balance', 'stocktake'] as $key) {
    // Parameter constraints are applied to the route groups below.
    $executionIds[$key] = '[1-9][0-9]{0,15}';
}
$executionIds['task'] = '[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}';
$executionWeb = [EnsurePasswordChanged::class, EnsureAfterSalesScope::class, HandleInertiaRequests::class, ValidateCsrfToken::class, AuthenticateSession::class];

Route::prefix('api/mes/v1')->where($executionIds)->withoutMiddleware($executionWeb)
    ->middleware([ExecutionJson::class.':personal', ExecutionCsrf::class, ExecutionReceipt::class])->name('mes-execution.')->group(function () {
        Route::controller(LinesideWarehouseController::class)->group(function () {
            Route::get('lineside/warehouses', 'warehouses')->name('lineside-warehouses');
            Route::post('lineside/warehouses', 'store')->name('lineside-store');
            Route::patch('lineside/warehouses/{warehouse}', 'configure')->name('lineside-configure');
            Route::get('lineside/balances', 'balances')->name('lineside-balances');
            Route::patch('lineside/balances/{balance}/high-value', 'highValue')->name('lineside-high-value');
            Route::get('lineside/summary', 'summary')->name('lineside-summary');
            Route::get('lineside/summary/export', 'export')->name('lineside-export');
            Route::get('lineside/movements', 'movements')->name('lineside-movements');
            Route::post('lineside/movements', 'manual')->name('lineside-manual');
            Route::get('lineside/stocktakes', 'stocktakes')->name('lineside-stocktakes');
            Route::post('lineside/stocktakes', 'create')->name('lineside-create');
            Route::get('lineside/stocktakes/{stocktake}', 'show')->name('lineside-show');
            Route::post('lineside/stocktakes/{stocktake}/counts', 'counts')->name('lineside-counts');
            Route::post('lineside/stocktakes/{stocktake}/confirm', 'confirm')->name('lineside-confirm');
            Route::post('lineside/stocktakes/{stocktake}/cancel', 'cancel')->name('lineside-cancel');
        });

        Route::controller(OrderTravelerController::class)->group(function () {
            Route::get('execution/station-exceptions', 'stationExceptions')->name('station-exceptions');
            Route::post('execution/units/{serialUnit}/semi-finished-store', 'semiFinishedStore')->name('semi-finished-store');
            Route::get('orders', 'index')->name('orders');
            Route::get('orders/{workOrder}/traveler', 'traveler')->name('traveler');
            Route::get('orders/{workOrder}/traveler/reference', 'reference')->name('reference');
            Route::get('orders/{workOrder}/sop-media/{media}', 'sopMedia')->name('sop-media');
            Route::post('orders/{workOrder}/units/launch', 'launch')->name('launch');
            Route::post('orders/{workOrder}/units/batch-launch', 'batchLaunch')->name('batch-launch');
            Route::get('orders/{workOrder}/labels/{format}', 'orderLabels')->whereIn('format', ['pdf', 'zpl'])->name('order-labels');
            Route::post('orders/{workOrder}/preparations', 'completePreparation')->name('order-preparation');
            Route::post('orders/units/{serialUnit}/label-confirm', 'label')->name('label-confirm');
            Route::post('orders/units/{serialUnit}/label-cancel', 'cancelLabel')->name('label-cancel');
            Route::post('orders/units/{serialUnit}/label-reprint', 'label')->name('label-reprint');
            Route::post('orders/units/{serialUnit}/bind-final-sn', 'label')->name('bind-final-sn');
            Route::post('orders/execution/start', 'execute')->name('start');
            Route::post('orders/execution/bind', 'execute')->name('bind');
            Route::post('orders/execution/remove', 'execute')->name('remove');
            Route::post('orders/execution/route-task', 'execute')->name('route-task');
            Route::post('orders/execution/finish', 'execute')->name('finish');
            Route::post('orders/execution/crew-checkin', 'execute')->name('crew-checkin');
            Route::post('orders/execution/crew-checkout', 'execute')->name('crew-checkout');
            Route::post('orders/execution/station-actions', 'execute')->name('station-actions');
            Route::post('orders/execution/store-product', 'execute')->name('store-product');
            Route::post('orders/execution/return-station', 'execute')->name('return-station');
            Route::get('orders/units/{serialUnit}/inspection', 'inspection')->name('inspection');
            Route::post('orders/units/{serialUnit}/inspection/record', 'inspect')->name('record');
            Route::post('orders/units/{serialUnit}/inspection/evidence', 'inspect')->middleware('throttle:30,1')->name('evidence-upload');
            Route::post('orders/units/{serialUnit}/inspection/mobile-token', 'inspect')->middleware('throttle:20,1')->name('mobile-token');
            Route::post('orders/units/{serialUnit}/inspection/sign', 'inspect')->name('sign');
            Route::post('orders/units/{serialUnit}/inspection/ng-hold', 'inspect')->name('ng-hold');
            Route::delete('orders/units/{serialUnit}/inspection/evidence/{evidence}', 'inspect')->name('evidence-delete');
            Route::get('orders/units/{serialUnit}/inspection/evidence/{evidence}', 'evidence')->name('evidence');
            Route::post('orders/testing/tasks', 'testing')->name('test-tasks');
            Route::post('orders/testing/tasks/{task}/start', 'testing')->name('test-start');
            Route::post('orders/testing/tasks/{task}/interrupt', 'testing')->name('test-interrupt');
            Route::post('orders/testing/tasks/{task}/match', 'testing')->name('test-match');
            Route::post('orders/testing/tasks/{task}/manual', 'testing')->name('test-manual');
            Route::post('orders/testing/upload', 'testing')->middleware('throttle:30,1')->name('test-upload');
            Route::post('orders/testing/reports/{report}/review', 'review')->name('test-review');
            Route::get('orders/testing/reports/{report}/original', 'original')->name('test-original');
        });

        Route::controller(OrderPackagingController::class)->group(function () {
            Route::get('orders/units/{serialUnit}/packaging', 'show')->name('unit-packaging');
            Route::post('orders/units/{serialUnit}/packaging/cartons', 'openCarton')->name('unit-packaging-cartons');
            Route::post('orders/units/{serialUnit}/packaging/pallets', 'openPallet')->name('unit-packaging-pallets');
            Route::post('orders/units/{serialUnit}/packaging/pack', 'pack')->name('unit-packaging-pack');
            Route::post('orders/units/{serialUnit}/packaging/unpack', 'unpack')->name('unit-packaging-unpack');
            Route::post('orders/units/{serialUnit}/packaging/cartons/{carton}/discard', 'discardCarton')->name('unit-packaging-carton-discard');
            Route::post('orders/units/{serialUnit}/packaging/cartons/{carton}/pallet', 'assignCartonPallet')->name('unit-packaging-carton-pallet');
            Route::post('orders/units/{serialUnit}/packaging/cartons/{carton}/close', 'closeCarton')->name('unit-packaging-carton-close');
            Route::post('orders/units/{serialUnit}/packaging/pallets/{pallet}/close', 'closePallet')->name('unit-packaging-pallet-close');
        });

        Route::controller(PreassemblyApiController::class)->group(function () {
            Route::get('execution/preassembly/semi-finished', 'semiFinished')->name('semi-finished');
            Route::get('preassembly', 'index')->name('preassembly');
            Route::get('preassembly/batches', 'index')->name('batches');
            Route::get('preassembly/batches/{batch}', 'show')->name('batch');
            Route::get('preassembly/catalog', 'catalog')->name('catalog');
            Route::post('preassembly/batches', 'create')->name('batch-create');
            Route::post('preassembly/batches/{batch}/receive', 'updateBatch')->name('batch-receive');
            Route::post('preassembly/batches/{batch}/inspect', 'updateBatch')->name('batch-inspect');
            Route::post('preassembly/allocations', 'allocate')->name('allocation');
            Route::post('preassembly/bindings/{binding}/detach', 'detach')->name('detach');
            Route::post('preassembly/bindings/{binding}/disposition/signature', 'disposition')->name('preassembly-disposition-prepare');
            Route::post('preassembly/bindings/{binding}/disposition', 'disposition')->name('preassembly-disposition');
            Route::get('preassembly/labels/{code}', 'label')->name('preassembly-label');
        });

        Route::controller(QualityController::class)->group(function () {
            Route::get('quality/summary', 'summary')->name('summary');
            Route::get('quality/ipqc-queue', 'ipqcQueue')->name('ipqc-queue');
            Route::get('quality/ipqc-spot-units', 'ipqcSpotUnits')->name('ipqc-spot-units');
            Route::post('quality/ipqc', 'recordIpqc')->name('ipqc-record');
            Route::get('quality/ipqc-lookup', 'ipqcLookup')->name('ipqc-lookup');
            Route::get('quality/ipqc-units/{serialUnit}', 'ipqcUnit')->name('ipqc-unit');
            Route::get('quality/iqc', 'iqc')->name('iqc');
            Route::get('quality/iqc/plans', 'plans')->name('plans');
            Route::post('quality/iqc/plans', 'plan')->name('plan-create');
            Route::put('quality/iqc/plans/{plan}', 'plan')->name('plan-update');
            Route::post('quality/iqc/plans/{plan}/publish', 'plan')->name('plan-publish');
            Route::get('quality/iqc/{inspection}', 'inspection')->name('iqc-show');
            Route::patch('quality/iqc/{inspection}/results/{result}', 'inspect')->name('iqc-result');
            Route::post('quality/iqc/{inspection}/complete', 'inspect')->name('iqc-complete');
            Route::post('quality/iqc/{inspection}/disposition', 'inspect')->name('iqc-disposition');
            Route::post('quality/iqc/{inspection}/sampling', 'inspect')->name('iqc-sampling');
            Route::get('quality/iqc/{inspection}/sampling/photo', 'samplingPhoto')->name('iqc-photo');
            Route::post('quality/receiving/resolution', 'receiving')->name('resolution');
            Route::post('quality/receiving/approve-resolution', 'receiving')->name('approve-resolution');
            Route::post('quality/receiving/allow-return', 'receiving')->name('allow-return');
            Route::post('quality/receiving/supplier-return', 'receiving')->name('supplier-return');
            Route::get('quality/holds', 'holds')->name('holds');
            Route::post('quality/holds/lot-stop', 'lotStop')->name('lot-stop');
            Route::get('quality/holds/impact', 'holdImpact')->name('hold-impact');
            Route::post('quality/holds/clear/signature', 'signature')->name('clear-hold-prepare');
            Route::post('quality/holds/clear', 'signature')->name('clear-hold');
            Route::post('quality/rework', 'rework')->name('rework');
            Route::post('quality/rework/claim', 'rework')->name('claim');
            Route::post('quality/rework/handover', 'rework')->name('handover');
            Route::post('quality/rework/release-claim', 'rework')->name('release-claim');
            Route::post('quality/rework/reassign', 'rework')->name('reassign');
            Route::post('quality/rework/repair', 'rework')->name('repair');
            Route::post('quality/rework/authorize-retest/signature', 'signature')->name('authorize-retest-prepare');
            Route::post('quality/rework/authorize-retest', 'signature')->name('authorize-retest');
            Route::post('quality/scrap', 'scrap')->name('scrap');
            Route::post('quality/scrap/replacement', 'scrap')->name('replacement');
            Route::post('quality/salvage', 'salvage')->name('salvage');
            Route::post('quality/salvage/{binding}/release/signature', 'salvage')->name('salvage-release-prepare');
            Route::post('quality/salvage/{binding}/reject/signature', 'salvage')->name('salvage-reject-prepare');
            Route::post('quality/salvage/{binding}/release', 'salvage')->name('salvage-release');
            Route::post('quality/salvage/{binding}/reject', 'salvage')->name('salvage-reject');
            Route::get('quality/fqc-queue', 'fqcQueue')->name('fqc-queue');
            Route::post('quality/fqc/reject', 'rejectFqc')->name('fqc-reject');
            Route::post('quality/fqc/signature', 'signature')->name('fqc-prepare');
            Route::post('quality/fqc', 'signature')->name('fqc');
        });

        Route::controller(BadPartController::class)->group(function () {
            Route::get('quality/bad-parts', 'index')->name('bad-parts');
            Route::get('quality/bad-parts/options', 'options')->name('bad-part-options');
            Route::get('quality/bad-parts/{case}', 'show')->name('bad-part');
            Route::post('quality/bad-parts', 'register')->name('bad-part-register');
            Route::post('quality/bad-parts/{case}/quarantine-scan', 'update')->name('quarantine-scan');
            Route::post('quality/bad-parts/{case}/dispose', 'update')->name('bad-part-dispose');
            Route::post('quality/bad-parts/{case}/emergency-reissue', 'update')->name('emergency-reissue');
            Route::post('quality/bad-parts/{case}/reinstall', 'update')->name('reinstall');
            Route::post('quality/bad-parts/{case}/close', 'update')->name('bad-part-close');
            Route::post('quality/bad-parts/{case}/cancel', 'update')->name('bad-part-cancel');
        });

        Route::controller(ShippingController::class)->group(function () {
            Route::get('shipping/shipments', 'index')->name('shipments');
            Route::get('shipping/dispatch-scan', 'dispatch')->name('dispatch-scan');
            Route::post('shipping/shipments', 'create')->name('shipment-create');
            Route::get('shipping/shipments/{shipment}', 'show')->name('shipment');
            Route::patch('shipping/shipments/{shipment}/logistics', 'updateLogistics')->name('shipment-logistics');
            Route::post('shipping/shipments/{shipment}/scan', 'change')->name('shipment-scan');
            Route::post('shipping/shipments/{shipment}/items/{item}/unload', 'change')->name('shipment-unload');
            Route::post('shipping/shipments/{shipment}/confirm', 'change')->name('shipment-confirm');
            Route::post('shipping/shipments/{shipment}/cancel', 'change')->name('shipment-cancel');
        });

        Route::controller(TraceController::class)->group(function () {
            Route::get('trace/search', 'search')->name('trace-search');
            Route::get('trace/factory-test-report', 'factoryTestReport')->name('trace-factory-report');
            Route::get('trace/inspection-evidence/{evidence}', 'internalEvidence')->name('trace-evidence');
        });
    });

Route::prefix('api/mes/v1/after-sales')->where($executionIds)->withoutMiddleware($executionWeb)
    ->middleware(ExecutionJson::class.':personal')->name('after-sales.')->group(function () {
        Route::controller(TraceController::class)->group(function () {
            Route::get('unit', 'unit')->name('mes.trace-unit');
            Route::get('evidence/{test}', 'test')->name('mes.trace-test');
            Route::get('inspection-evidence/{id}', 'photo')->name('inspection-evidence');
            Route::get('packing-list', 'packingList')->name('mes.packing-list');
            Route::get('factory-test-report', 'afterSalesFactoryTestReport')->name('mes.factory-test-report');
        });
    });

Route::prefix('station-terminal/inline')->where($executionIds)->withoutMiddleware($executionWeb)
    ->middleware([ExecutionJson::class.':terminal', ExecutionCsrf::class, 'station.badge', ExecutionReceipt::class])->name('mes-inline.')->group(function () {
        Route::controller(StationReworkController::class)->group(function () {
            Route::post('rework/claim', 'execute')->name('rework-claim');
            Route::post('rework/handover', 'execute')->name('rework-handover');
            Route::post('rework/repair', 'execute')->name('rework-repair');
        });

        Route::controller(TerminalInlineController::class)->group(function () {
            Route::post('inspection/record', 'inspect')->name('record');
            Route::post('inspection/evidence', 'inspect')->middleware('throttle:30,1')->name('evidence-upload');
            Route::post('inspection/mobile-token', 'inspect')->middleware('throttle:20,1')->name('mobile-token');
            Route::post('inspection/sign', 'inspect')->name('sign');
            Route::post('inspection/sign/challenge', 'inspect')->name('sign-prepare');
            Route::post('inspection/ng-hold', 'inspect')->name('ng-hold');
            Route::delete('inspection/evidence/{evidence}', 'inspect')->name('evidence-delete');
            Route::get('inspection/evidence/{evidence}', 'evidence')->name('evidence');
            Route::post('test/manual', 'test')->name('inline-manual');
            Route::post('test/upload', 'test')->middleware('throttle:30,1')->name('inline-upload');
            Route::post('test/interrupt', 'test')->name('inline-interrupt');
            Route::get('packaging', 'packaging')->name('packaging');
            Route::post('packaging/cartons', 'pack')->name('cartons');
            Route::post('packaging/pallets', 'pack')->name('pallets');
            Route::post('packaging/scan-unit', 'pack')->name('scan-unit');
            Route::post('packaging/unpack', 'pack')->name('unpack');
            Route::post('packaging/cartons/{carton}/discard', 'pack')->name('carton-discard');
            Route::post('packaging/cartons/{carton}/pallet', 'pack')->name('carton-pallet');
            Route::post('packaging/cartons/{carton}/close', 'pack')->name('carton-close');
            Route::post('packaging/pallets/{pallet}/close', 'pack')->name('pallet-close');
            Route::post('packaging/put-away', 'pack')->name('put-away');
            Route::get('packaging/labels/{type}/{container}/{format}', 'printLabel')->name('packing-label');
            Route::post('packaging/labels/{type}/{container}/result', 'printResult')->name('print-result');
            Route::post('bad-part', 'badPart')->name('bad-part-inline');
            Route::get('bins', 'bins')->name('bins');
        });
    });

Route::get('station-terminal/label/packing/{type}/{container}', [TerminalInlineController::class, 'printLabel'])
    ->where($executionIds)->whereIn('type', ['carton', 'pallet'])->defaults('format', 'pdf')
    ->withoutMiddleware($executionWeb)
    ->middleware([ExecutionJson::class.':terminal', ExecutionCsrf::class, 'station.badge'])
    ->name('mes-inline.packing-label-pdf');

Route::prefix('api/mes/v1/mobile-upload')->withoutMiddleware(['web'])
    ->middleware([ExecutionJson::class.':mobile', 'throttle:20,1'])->name('mes-mobile.')->controller(MobilePhotoApiController::class)->group(function () {
        Route::get('info', 'info')->name('mobile-info');
        Route::post('upload', 'upload')->name('mobile-upload');
    });
