<?php

declare(strict_types=1);

use App\Http\Controllers\Imports\ImportController;
use App\Http\Controllers\Imports\ImportItemController;
use App\Http\Controllers\Imports\ImportRunController;
use App\Http\Controllers\Imports\ImportSourceController;
use Illuminate\Support\Facades\Route;

/*
| Project imports from other platforms (D134, docs/25 §6.4). Registered from
| bootstrap/app.php. {importSource}, {importRun} and {importItem} resolve
| through the team-scoped bindings; every action authorizes again.
*/

Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    Route::get('imports', [ImportController::class, 'index'])->name('imports.index');
    Route::get('imports/new', [ImportController::class, 'create'])->name('imports.create');

    Route::post('imports/sources', [ImportSourceController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('imports.sources.store');
    Route::post('imports/docker-hosts', [ImportSourceController::class, 'dockerHost'])
        ->middleware('throttle:10,1')
        ->name('imports.docker-hosts.store');
    Route::put('imports/sources/{importSource}', [ImportSourceController::class, 'update'])
        ->middleware('throttle:30,1')
        ->name('imports.sources.update');
    Route::put('imports/sources/{importSource}/token', [ImportSourceController::class, 'token'])
        ->middleware('throttle:10,1')
        ->name('imports.sources.token');
    Route::delete('imports/sources/{importSource}', [ImportSourceController::class, 'destroy'])
        ->middleware('throttle:30,1')
        ->name('imports.sources.destroy');
    Route::post('imports/sources/{importSource}/runs', [ImportSourceController::class, 'run'])
        ->middleware('throttle:10,1')
        ->name('imports.sources.runs.store');

    Route::get('imports/{importRun}', [ImportController::class, 'show'])->name('imports.show');
    Route::get('imports/{importRun}/cutover', [ImportController::class, 'cutover'])->name('imports.cutover');

    Route::put('imports/{importRun}/choices', [ImportRunController::class, 'choices'])
        ->middleware('throttle:120,1')
        ->name('imports.choices');
    Route::post('imports/{importRun}/answers', [ImportRunController::class, 'answer'])
        ->middleware('throttle:120,1')
        ->name('imports.answers');
    Route::post('imports/{importRun}/start', [ImportRunController::class, 'start'])
        ->middleware('throttle:10,1')
        ->name('imports.start');
    Route::post('imports/{importRun}/discover', [ImportRunController::class, 'discover'])
        ->middleware('throttle:10,1')
        ->name('imports.discover');
    Route::post('imports/{importRun}/cancel', [ImportRunController::class, 'cancel'])
        ->middleware('throttle:10,1')
        ->name('imports.cancel');

    Route::post('imports/{importRun}/items/{importItem}/retry', [ImportItemController::class, 'retry'])
        ->middleware('throttle:30,1')
        ->name('imports.items.retry');
    Route::post('imports/{importRun}/items/{importItem}/skip', [ImportItemController::class, 'skip'])
        ->middleware('throttle:30,1')
        ->name('imports.items.skip');
    Route::post('imports/{importRun}/items/{importItem}/upload', [ImportItemController::class, 'upload'])
        ->middleware('throttle:30,1')
        ->name('imports.items.upload');
    Route::post('imports/{importRun}/items/{importItem}/copy-latest', [ImportItemController::class, 'copyLatest'])
        ->middleware('throttle:10,1')
        ->name('imports.items.copy-latest');
    Route::post('imports/{importRun}/items/{importItem}/check', [ImportItemController::class, 'check'])
        ->middleware('throttle:30,1')
        ->name('imports.items.check');
});
