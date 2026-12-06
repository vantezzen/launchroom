<?php

declare(strict_types=1);

use App\Http\Controllers\Blueprints\CatalogController;
use App\Http\Controllers\Blueprints\TemplateController;
use App\Http\Controllers\Templates\TeamTemplateController;
use Illuminate\Support\Facades\Route;

/*
| A team's own templates (D136, docs/17 §3.6): adding, checking for
| updates and removing them, and using them like launchroom's templates.
| Registered from App\Providers\TemplatesServiceProvider.
*/

Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    Route::post('projects/-/team-templates/check', [TeamTemplateController::class, 'check'])
        ->middleware('throttle:60,1')
        ->name('team-templates.check');
    Route::post('projects/-/team-templates', [TeamTemplateController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('team-templates.store');
    Route::post('projects/-/team-templates/{teamTemplate}/check-update', [TeamTemplateController::class, 'checkUpdate'])
        ->middleware('throttle:20,1')
        ->name('team-templates.check-update');
    Route::put('projects/-/team-templates/{teamTemplate}', [TeamTemplateController::class, 'update'])
        ->middleware('throttle:10,1')
        ->name('team-templates.update');
    Route::delete('projects/-/team-templates/{teamTemplate}', [TeamTemplateController::class, 'destroy'])
        ->middleware('throttle:10,1')
        ->name('team-templates.destroy');

    Route::post('projects/team-templates/{teamTemplate}', [TemplateController::class, 'storeFromTeam'])
        ->middleware('throttle:10,1')
        ->name('projects.team-templates.store');
    Route::post('p/{project}/{environment}/catalog/team/{teamTemplate}', [CatalogController::class, 'storeFromTeam'])
        ->middleware('throttle:10,1')
        ->name('projects.catalog.team.store');
});
