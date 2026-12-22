<?php

use App\Http\Controllers\Api\Mes\Warehouse\InventoryErpController;
use App\Http\Controllers\Api\Mes\Warehouse\MaterialSerialSupplementController;
use App\Http\Controllers\Api\Mes\Warehouse\MaterialVoucherController;
use App\Http\Controllers\Api\Mes\Warehouse\OpeningStockController;
use App\Http\Controllers\Api\Mes\Warehouse\PlanningController;
use App\Http\Controllers\Api\Mes\Warehouse\ReceivingController;
use App\Http\Middleware\EnsureAfterSalesScope;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Requests\Api\Mes\Warehouse\WarehouseRequestMiddleware;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

Route::prefix('api/mes/v1')
    ->withoutMiddleware([ValidateCsrfToken::class, AuthenticateSession::class, EnsurePasswordChanged::class,
        EnsureAfterSalesScope::class, HandleInertiaRequests::class])
    ->middleware(WarehouseRequestMiddleware::class)
    ->where(array_fill_keys(['workOrder', 'receipt', 'purchaseLine', 'voucher', 'line', 'transfer', 'id', 'bin', 'document', 'run', 'lot'], '[1-9][0-9]{0,15}'))
    ->group(function () {
        Route::prefix('planning')->controller(PlanningController::class)->group(function () {
            Route::get('options', 'options');
            Route::get('order-no-preview', 'orderNoPreview');
            Route::get('readiness-preview', 'readinessPreview');
            Route::get('sales-lines', 'salesLines');
            Route::get('orders', 'orders');
            Route::post('orders', 'store');
            Route::patch('orders/{workOrder}/erp-binding', 'updateErpBinding');
            Route::post('orders/{workOrder}/reduce-quantity', 'reduce');
            Route::post('orders/{workOrder}/cancel', 'cancel');
        });

        Route::prefix('warehouse')->group(function () {
            Route::prefix('lots/{lot}')->controller(MaterialSerialSupplementController::class)->group(function () {
                Route::get('serials', 'index');
                Route::post('serials', 'store');
                Route::get('serial-labels', 'labels');
            });

            Route::prefix('receiving')->controller(ReceivingController::class)->group(function () {
                Route::get('purchase-lines', 'purchaseLines');
                Route::get('delivery', 'delivery');
                Route::post('intake-delivery', 'intake');
                Route::get('receipts', 'receipts');
                Route::post('receipts/{receipt}/review', 'review');
                Route::post('receipts/{receipt}/certificate', 'certificate');
                Route::post('receipts/{receipt}/refresh-standard', 'refreshStandard');
                Route::post('receipts/{receipt}/put-away', 'putAway');
                Route::post('purchase-lines/{purchaseLine}/standard', 'standard');
                Route::post('purchase-lines/{purchaseLine}/close', 'close');
            });

            Route::prefix('opening-stock')->controller(OpeningStockController::class)->group(function () {
                Route::get('/', 'index');
                Route::post('preview', 'preview');
                Route::post('confirm', 'confirm');
            });

            Route::controller(MaterialVoucherController::class)->group(function () {
                Route::get('vouchers', 'index');
                Route::post('vouchers', 'store');
                Route::get('vouchers/{voucher}', 'show');
                Route::get('material-vouchers/{voucher}', 'show');
                Route::get('vouchers/{voucher}/prep-list', 'prepList');
                Route::get('vouchers/{voucher}/prep-list/export', 'exportPrepList');
                Route::get('vouchers/{voucher}/outbound-pdf', 'outboundPdf');
                Route::post('vouchers/{voucher}/batch-issue', 'batchIssue');
                Route::post('vouchers/{voucher}/batch-receive', 'batchReceive');
                Route::post('vouchers/{voucher}/lines/{line}/issue', 'issue');
                Route::post('vouchers/{voucher}/lines/{line}/receive', 'receive');
                Route::post('vouchers/{voucher}/erp-voucher', 'stampErp');
                Route::get('vouchers/{voucher}/erp-dispatches', 'erpDispatches');
                Route::post('vouchers/{voucher}/erp-dispatches/sync', 'syncErpDispatches');
                Route::post('vouchers/{voucher}/erp-dispatches/rollback', 'rollbackErpDispatches');
                Route::post('vouchers/{voucher}/close', 'close');
                Route::post('vouchers/{voucher}/cancel', 'cancel');
                Route::post('transfers/{transfer}/supplement', 'supplement');
                Route::post('transfers/{transfer}/write-off', 'writeOff');
                Route::post('returns', 'returnStock');
                Route::get('extra-requests', 'extraRequests');
                Route::post('extra-requests', 'createExtra');
                Route::post('extra-requests/{id}/approve', 'approveExtra');
                Route::get('substitutes', 'substitutes');
                Route::post('substitutes', 'createSubstitute');
                Route::post('substitutes/{id}/confirm-quality', 'confirmSubstitute');
                Route::post('substitutes/{id}/revoke', 'revokeSubstitute');
            });

            Route::controller(InventoryErpController::class)->group(function () {
                Route::get('inventory/materials', 'materials');
                Route::get('inventory/finished-goods', 'finishedGoods');
                Route::post('warehouses', 'storeWarehouse');
                Route::get('bins', 'bins');
                Route::post('bins', 'storeBin');
                Route::put('bins/{bin}', 'updateBin');
                Route::get('erp/reconciliation', 'reconciliation');
                Route::post('erp/sync', 'triggerSync')->middleware('throttle:10,1');
                Route::get('erp/sync-runs/{run}', 'syncRun');
                Route::post('erp/stock-documents/{document}/reconcile', 'reconcile');
            });
        });
    });
