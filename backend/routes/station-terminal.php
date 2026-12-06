<?php

use App\Http\Controllers\Web\Admin\StationTerminalController;
use App\Http\Controllers\Web\Operator\StationBadgeController;
use Illuminate\Support\Facades\Route;

Route::prefix('station-terminal')->name('station-terminal.')->group(function () {
    Route::get('/session', [StationBadgeController::class, 'session'])->name('session');
    Route::get('/csrf-token', [StationBadgeController::class, 'csrfToken'])->name('csrf-token');
    Route::post('/badge', [StationBadgeController::class, 'scan'])->middleware('throttle:station-badge-ingress')->name('badge');
});

Route::prefix('admin/station-terminals')->name('admin.station-terminals.')
    ->middleware(['auth', 'role:Admin'])->controller(StationTerminalController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/{station}/bind', 'bind')->block(10, 10)->whereNumber('station')->name('bind');
        Route::delete('/{station}/binding', 'unbind')->whereNumber('station')->name('unbind');
        Route::post('/badges/{user}', 'assign')->whereNumber('user')->name('badges.assign');
        Route::delete('/badges/{user}', 'revoke')->whereNumber('user')->name('badges.revoke');
    });

if (is_file(__DIR__.'/station-terminal-work.php')) {
    require __DIR__.'/station-terminal-work.php';
}
