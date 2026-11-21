<?php

declare(strict_types=1);

use App\Http\Controllers\Hibernation\HibernationController;
use Illuminate\Support\Facades\Route;

/*
| Hibernation (D115, docs/24): a service's setting and recommendation, a
| preview's opt-out, Wake now and Hibernate now. Loaded by
| App\Providers\HibernationServiceProvider.
*/

Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    Route::get('p/{project}/{environment}/s/{service}/hibernation', [HibernationController::class, 'show'])
        ->middleware('throttle:120,1')
        ->name('hibernation.services.show');
    Route::patch('p/{project}/{environment}/s/{service}/hibernation', [HibernationController::class, 'update'])
        ->middleware('throttle:30,1')
        ->name('hibernation.services.update');
    Route::post('p/{project}/{environment}/s/{service}/hibernation/dismiss', [HibernationController::class, 'dismiss'])
        ->middleware('throttle:30,1')
        ->name('hibernation.services.dismiss');
    Route::post('p/{project}/{environment}/s/{service}/hibernation/wake', [HibernationController::class, 'wake'])
        ->middleware('throttle:30,1')
        ->name('hibernation.services.wake');
    Route::post('p/{project}/{environment}/s/{service}/hibernation/hibernate', [HibernationController::class, 'hibernate'])
        ->middleware('throttle:30,1')
        ->name('hibernation.services.hibernate');

    Route::get('p/{project}/{environment}/-/hibernation', [HibernationController::class, 'showEnvironment'])
        ->middleware('throttle:120,1')
        ->name('hibernation.environments.show');
    Route::patch('p/{project}/{environment}/-/hibernation', [HibernationController::class, 'updateEnvironment'])
        ->middleware('throttle:30,1')
        ->name('hibernation.environments.update');
    Route::post('p/{project}/{environment}/-/hibernation/wake', [HibernationController::class, 'wakeEnvironment'])
        ->middleware('throttle:30,1')
        ->name('hibernation.environments.wake');
    Route::post('p/{project}/{environment}/-/hibernation/hibernate', [HibernationController::class, 'hibernateEnvironment'])
        ->middleware('throttle:30,1')
        ->name('hibernation.environments.hibernate');
});
