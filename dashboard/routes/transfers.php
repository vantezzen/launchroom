<?php

declare(strict_types=1);

use App\Http\Controllers\Databases\DatabaseMaintenanceController;
use App\Http\Controllers\Databases\DatabasePasswordController;
use App\Http\Controllers\Databases\DatabaseUpgradeController;
use App\Http\Controllers\Transfers\CopyController;
use App\Http\Controllers\Transfers\DownloadController;
use App\Http\Controllers\Transfers\ServiceTransfersController;
use App\Http\Controllers\Transfers\TransferController;
use App\Models\DaemonTask;
use App\Support\PublicId;
use App\Support\Transfers\DownloadToken;
use Illuminate\Support\Facades\Route;

/*
| Data import and export (D55, docs/14 §12). Loaded by
| App\Providers\TransfersServiceProvider with the `web` group. Every binding
| is team-scoped; chunks have their own limiter.
*/

Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    Route::get('transfers/services/{serviceInstance}', [ServiceTransfersController::class, 'show'])
        ->middleware('throttle:120,1')
        ->name('transfers.services.show');
    Route::post('transfers/services/{serviceInstance}/transfers', [ServiceTransfersController::class, 'storeTransfer'])
        ->middleware('throttle:30,1')
        ->name('transfers.services.transfers.store');
    Route::post('transfers/services/{serviceInstance}/inspect', [ServiceTransfersController::class, 'inspect'])
        ->middleware('throttle:20,1')
        ->name('transfers.services.inspect');
    Route::get('transfers/services/{serviceInstance}/inspect/{task}', [ServiceTransfersController::class, 'inspection'])
        ->where('task', PublicId::routePattern(DaemonTask::publicIdPrefix()))
        ->middleware('throttle:120,1')
        ->name('transfers.services.inspection');
    Route::post('transfers/services/{serviceInstance}/imports', [ServiceTransfersController::class, 'storeImport'])
        ->middleware('throttle:10,1')
        ->name('transfers.services.imports.store');
    // Before its task starts an import can be called off (docs/14 §12.5).
    Route::post('transfers/services/{serviceInstance}/imports/{import}/cancel', [ServiceTransfersController::class, 'cancelImport'])
        ->middleware('throttle:30,1')
        ->name('transfers.services.imports.cancel');
    // A database never deployed runs alone for an import (docs/14 §12.9).
    Route::post('transfers/services/{serviceInstance}/prepare', [ServiceTransfersController::class, 'prepare'])
        ->middleware('throttle:30,1')
        ->name('transfers.services.prepare');
    Route::delete('transfers/services/{serviceInstance}/prepare', [ServiceTransfersController::class, 'unprepare'])
        ->middleware('throttle:30,1')
        ->name('transfers.services.unprepare');
    Route::post('transfers/services/{serviceInstance}/exports', [ServiceTransfersController::class, 'storeExport'])
        ->middleware('throttle:10,1')
        ->name('transfers.services.exports.store');
    Route::post('transfers/services/{serviceInstance}/exports/{export}/link', [ServiceTransfersController::class, 'link'])
        ->middleware('throttle:20,1')
        ->name('transfers.services.exports.link');

    // Copy data from another environment (D110, docs/14 §14).
    Route::get('transfers/services/{serviceInstance}/copies/options', [CopyController::class, 'options'])
        ->middleware('throttle:60,1')
        ->name('transfers.services.copies.options');
    Route::post('transfers/services/{serviceInstance}/copies/inspect', [CopyController::class, 'inspect'])
        ->middleware('throttle:20,1')
        ->name('transfers.services.copies.inspect');
    Route::get('transfers/services/{serviceInstance}/copies/inspect/{task}', [CopyController::class, 'inspection'])
        ->where('task', PublicId::routePattern(DaemonTask::publicIdPrefix()))
        ->middleware('throttle:120,1')
        ->name('transfers.services.copies.inspection');
    Route::post('transfers/services/{serviceInstance}/copies', [CopyController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('transfers.services.copies.store');
    Route::post('transfers/services/{serviceInstance}/copies/{copy}/cancel', [CopyController::class, 'cancel'])
        ->middleware('throttle:30,1')
        ->name('transfers.services.copies.cancel');

    // Major database upgrades (D148, docs/14 §15).
    Route::get('transfers/services/{serviceInstance}/upgrade', [DatabaseUpgradeController::class, 'show'])
        ->middleware('throttle:120,1')
        ->name('transfers.services.upgrade.show');
    Route::post('transfers/services/{serviceInstance}/upgrade', [DatabaseUpgradeController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('transfers.services.upgrade.store');
    Route::post('transfers/services/{serviceInstance}/upgrade/cancel', [DatabaseUpgradeController::class, 'cancel'])
        ->middleware('throttle:30,1')
        ->name('transfers.services.upgrade.cancel');
    Route::post('transfers/services/{serviceInstance}/upgrade/rollback', [DatabaseUpgradeController::class, 'rollback'])
        ->middleware('throttle:10,1')
        ->name('transfers.services.upgrade.rollback');
    Route::post('transfers/services/{serviceInstance}/upgrade/keep', [DatabaseUpgradeController::class, 'keep'])
        ->middleware('throttle:30,1')
        ->name('transfers.services.upgrade.keep');

    // Table sizes and cleanup of a managed database (D169, docs/08 §16.1).
    Route::get('transfers/services/{serviceInstance}/maintenance', [DatabaseMaintenanceController::class, 'show'])
        ->middleware('throttle:120,1')
        ->name('transfers.services.maintenance.show');
    Route::post('transfers/services/{serviceInstance}/maintenance', [DatabaseMaintenanceController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('transfers.services.maintenance.store');
    Route::post('transfers/services/{serviceInstance}/maintenance/cancel', [DatabaseMaintenanceController::class, 'cancel'])
        ->middleware('throttle:30,1')
        ->name('transfers.services.maintenance.cancel');

    // Another password for a managed database (D180, docs/14 §20).
    Route::get('transfers/services/{serviceInstance}/password', [DatabasePasswordController::class, 'show'])
        ->middleware('throttle:120,1')
        ->name('transfers.services.password.show');
    Route::post('transfers/services/{serviceInstance}/password', [DatabasePasswordController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('transfers.services.password.store');
    Route::post('transfers/services/{serviceInstance}/password/continue', [DatabasePasswordController::class, 'continue'])
        ->middleware('throttle:10,1')
        ->name('transfers.services.password.continue');

    Route::get('transfers/{transfer}', [TransferController::class, 'show'])
        ->middleware('throttle:120,1')
        ->name('transfers.show');
    Route::put('transfers/{transfer}/chunks/{index}', [TransferController::class, 'chunk'])
        ->whereNumber('index')
        ->middleware('throttle:transfer-chunks')
        ->name('transfers.chunks');
    Route::post('transfers/{transfer}/complete', [TransferController::class, 'complete'])
        ->middleware('throttle:30,1')
        ->name('transfers.complete');
    Route::delete('transfers/{transfer}', [TransferController::class, 'destroy'])
        ->middleware('throttle:30,1')
        ->name('transfers.destroy');

    Route::get('transfers/download/{token}', DownloadController::class)
        ->where('token', DownloadToken::ROUTE_PATTERN)
        ->middleware('throttle:30,1')
        ->name('transfers.download');
});
