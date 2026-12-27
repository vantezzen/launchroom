<?php

declare(strict_types=1);

use App\Http\Controllers\Storage\HandoverController;
use App\Http\Controllers\Storage\NetworkStorageController;
use App\Http\Controllers\Storage\ServiceStorageController;
use App\Http\Controllers\Storage\StorageController;
use App\Http\Controllers\Storage\StorageCopyController;
use App\Http\Controllers\Storage\StorageSuggestionController;
use App\Http\Controllers\Storage\StorageTestController;
use App\Http\Controllers\Storage\TakeoverController;
use App\Http\Controllers\Storage\VolumeAccessController;
use Illuminate\Support\Facades\Route;

/*
| Storage (D170): extra disks and network shares of servers, and moving a
| service's data between them. Loaded by App\Providers\StorageServiceProvider.
| Every binding is team-scoped.
*/

Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    Route::get('storage', [StorageController::class, 'index'])->name('storage.index');

    Route::get('storage-choices', [StorageController::class, 'choices'])->middleware('throttle:120,1')->name('storage.choices');

    // Before storage/{storage}: fixed paths.
    Route::get('storage/hosts', [StorageController::class, 'hosts'])->middleware('throttle:120,1')->name('storage.hosts');
    Route::delete('storage/copies/{storageCopy}', [StorageCopyController::class, 'destroy'])
        ->middleware('throttle:20,1')
        ->name('storage.copies.destroy');

    Route::get('storage/servers/{server}', [StorageController::class, 'builtIn'])->name('storage.servers.show');

    Route::get('storage/{storage}', [StorageController::class, 'show'])->name('storage.show');

    Route::middleware('throttle:6,1')->group(function (): void {
        Route::post('servers/{server}/storage', [StorageController::class, 'store'])->name('servers.storage.store');
        Route::post('storage/{storage}/test', [StorageTestController::class, 'store'])->name('storage.test');
        Route::post('services/{serviceInstance}/storage-move', [ServiceStorageController::class, 'store'])->name('services.storage-move.store');
    });

    // Every request here can make a server ask an address (docs/09 §6.7), so they share one limit.
    Route::middleware('throttle:network-storage')->group(function (): void {
        Route::post('servers/{server}/network-storage', [NetworkStorageController::class, 'store'])->name('servers.network-storage.store');
        Route::post('storage/{storage}/confirm-public', [NetworkStorageController::class, 'confirmPublic'])->name('storage.confirm-public');
        Route::post('storage/{storage}/servers/{server}', [NetworkStorageController::class, 'connect'])->withoutScopedBindings()->name('storage.servers.connect');
        Route::put('storage/{storage}/address', [NetworkStorageController::class, 'changeAddress'])->name('storage.address.update');
        Route::post('storage/{storage}/retry', [StorageController::class, 'retry'])->name('storage.retry');
    });

    Route::get('storage/{storage}/setup', [NetworkStorageController::class, 'show'])->middleware('throttle:120,1')->name('storage.setup');

    Route::middleware('throttle:20,1')->group(function (): void {
        Route::patch('storage/{storage}', [StorageController::class, 'update'])->name('storage.update');
        Route::delete('storage/{storage}/servers/{server}', [NetworkStorageController::class, 'disconnect'])->withoutScopedBindings()->name('storage.servers.disconnect');
        Route::delete('storage/{storage}/address', [NetworkStorageController::class, 'cancelAddress'])->name('storage.address.cancel');
        Route::post('storage/{storage}/confirm-shared', [StorageController::class, 'confirmShared'])->name('storage.confirm-shared');
        Route::post('storage/{storage}/detach', [StorageController::class, 'detach'])->name('storage.detach');
        Route::post('storage/{storage}/attach', [StorageController::class, 'attach'])->name('storage.attach');
        Route::delete('storage/{storage}', [StorageController::class, 'destroy'])->name('storage.destroy');
        Route::post('services/{serviceInstance}/storage-move/{storageMove}/cancel', [ServiceStorageController::class, 'cancel'])->name('services.storage-move.cancel');
        Route::post('services/{serviceInstance}/storage-move/{storageMove}/confirm', [ServiceStorageController::class, 'confirm'])->name('services.storage-move.confirm');
        Route::post('services/{serviceInstance}/storage-move/{storageMove}/go-back', [ServiceStorageController::class, 'goBack'])->name('services.storage-move.go-back');
    });

    Route::post('storage-takeovers/{storageTakeover}/close', [TakeoverController::class, 'close'])->middleware('throttle:20,1')->name('storage-takeovers.close');

    // To another server without copying (docs/14 §13.8).
    Route::middleware('throttle:120,1')->group(function (): void {
        Route::get('storage/{storage}/server-plan', [HandoverController::class, 'diskPlan'])->name('storage.server-plan');
        Route::get('services/{serviceInstance}/server-plan', [HandoverController::class, 'servicePlan'])->name('services.server-plan');
    });
    Route::middleware('throttle:20,1')->group(function (): void {
        Route::post('storage/{storage}/server-move', [HandoverController::class, 'moveDisk'])->name('storage.server-move');
        Route::post('services/{serviceInstance}/server-move', [HandoverController::class, 'moveService'])->name('services.server-move');
        Route::post('server-moves/{move}/cancel', [HandoverController::class, 'cancel'])->name('server-moves.cancel');
        Route::post('server-moves/{move}/confirm-off', [HandoverController::class, 'confirmOff'])->name('server-moves.confirm-off');
        Route::post('server-moves/{move}/retry', [HandoverController::class, 'retry'])->name('server-moves.retry');
        Route::post('server-moves/{move}/items/{item}/retry', [HandoverController::class, 'retryItem'])->withoutScopedBindings()->name('server-moves.items.retry');
        Route::post('server-moves/{move}/redirect/{server}', [HandoverController::class, 'redirect'])->withoutScopedBindings()->name('server-moves.redirect');
    });

    Route::middleware('throttle:20,1')->group(function (): void {
        Route::post('services/{serviceInstance}/volumes/{volume}/several-servers', [VolumeAccessController::class, 'share'])->withoutScopedBindings()->name('services.volumes.share');
        Route::delete('services/{serviceInstance}/volumes/{volume}/several-servers', [VolumeAccessController::class, 'keep'])->withoutScopedBindings()->name('services.volumes.keep');
    });

    Route::get('services/{serviceInstance}/storage-suggestion', [StorageSuggestionController::class, 'show'])
        ->middleware('throttle:120,1')
        ->name('services.storage-suggestion.show');

    Route::get('services/{serviceInstance}/disk-growth', [StorageSuggestionController::class, 'growth'])
        ->middleware('throttle:120,1')
        ->name('services.disk-growth');

    Route::post('services/{serviceInstance}/storage-suggestion/dismiss', [StorageSuggestionController::class, 'dismiss'])
        ->middleware('throttle:20,1')
        ->name('services.storage-suggestion.dismiss');

    Route::get('services/{serviceInstance}/storage-plan', [ServiceStorageController::class, 'plan'])
        ->middleware('throttle:120,1')
        ->name('services.storage-plan');
});
