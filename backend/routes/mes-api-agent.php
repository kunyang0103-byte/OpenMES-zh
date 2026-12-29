<?php

use App\Http\Controllers\Api\Mes\Execution\BadPartController;
use App\Http\Controllers\Api\Mes\Execution\LinesideWarehouseController;
use App\Http\Controllers\Api\Mes\Execution\QualityController;
use App\Http\Controllers\Api\Mes\Execution\TraceController;
use App\Http\Controllers\Api\Mes\Execution\UnitShortageController;
use App\Http\Controllers\Api\Mes\Maintenance\MaintenanceController;
use App\Http\Controllers\Api\Mes\Warehouse\MaterialVoucherController;
use App\Http\Controllers\Api\V1\Agent\AgentController;
use App\Http\Middleware\SetLocale;
use App\Http\Requests\Api\Mes\Execution\ExecutionReceipt;
use App\Http\Requests\Api\V1\Agent\AgentJson;
use Illuminate\Support\Facades\Route;

Route::prefix('agent')->name('api.agent.')
    ->where(array_fill_keys(['workOrder', 'shortage', 'voucher'], '[1-9][0-9]{0,15}'))
    ->withoutMiddleware(SetLocale::class)
    ->group(function () {
        // ExecutionRequest and receipt replay select the command by the final route name segment.
        $routes = [
            Route::get('shortages/pending', [UnitShortageController::class, 'pending'])->name('shortages-pending'),
            Route::get('orders/{workOrder}/readiness', [UnitShortageController::class, 'readiness'])->name('order-readiness'),
            Route::post('shortages/{shortage}/approve', [UnitShortageController::class, 'approve'])
                ->middleware(ExecutionReceipt::class)->name('shortage-approve'),
            Route::post('shortages/{shortage}/reject', [UnitShortageController::class, 'reject'])
                ->middleware(ExecutionReceipt::class)->name('shortage-reject'),

            Route::get('lineside/warehouses', [LinesideWarehouseController::class, 'warehouses'])->name('lineside-warehouses'),
            Route::get('lineside/balances', [AgentController::class, 'balances'])->name('lineside-balances'),
            Route::get('lineside/summary', [AgentController::class, 'summary'])->name('lineside-summary'),
            Route::get('warehouse/vouchers', [MaterialVoucherController::class, 'index'])->name('vouchers'),
            Route::get('warehouse/vouchers/{voucher}', [MaterialVoucherController::class, 'show'])->name('voucher'),
            Route::get('warehouse/vouchers/{voucher}/prep-list/export', [MaterialVoucherController::class, 'exportPrepList'])->name('prep-list-export'),
            Route::get('warehouse/vouchers/{voucher}/outbound-pdf', [MaterialVoucherController::class, 'outboundPdf'])->name('outbound-pdf'),

            Route::get('quality/summary', [QualityController::class, 'summary'])->name('summary'),
            Route::get('quality/analytics/overview', [AgentController::class, 'overview'])->name('quality-overview'),
            Route::get('quality/ipqc-queue', [QualityController::class, 'ipqcQueue'])->name('ipqc-queue'),
            Route::get('quality/holds', [QualityController::class, 'holds'])->name('holds'),
            Route::get('quality/holds/impact', [QualityController::class, 'holdImpact'])->name('hold-impact'),
            Route::get('quality/bad-parts', [BadPartController::class, 'index'])->name('bad-parts'),

            Route::get('trace/search', [TraceController::class, 'search'])->name('trace-search'),
            Route::get('trace/factory-test-report', [TraceController::class, 'factoryTestReport'])->name('trace-factory-report'),
            Route::get('maintenance/calibration-alerts', [MaintenanceController::class, 'calibrationAlerts'])->name('calibration-alerts'),
        ];

        // Negotiate JSON before auth:sanctum, including downloads without an Accept header.
        foreach ($routes as $route) {
            $read = in_array('GET', $route->methods(), true)
                && ! $route->named('api.agent.prep-list-export', 'api.agent.outbound-pdf');
            $route->middleware($read ? 'throttle:120,1,agent-read' : 'throttle:30,1,agent-write');
            $action = $route->getAction();
            array_unshift($action['middleware'], AgentJson::class);
            $route->setAction($action);
        }
    });
