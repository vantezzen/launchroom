<?php

declare(strict_types=1);

use App\Enums\ProjectSettingsSection;
use App\Enums\ServicePanelTab;
use App\Enums\ServiceSettingsSection;
use App\Http\Controllers\AppUpdates\AppUpdateController;
use App\Http\Controllers\AppUpdates\AppUpdateListController;
use App\Http\Controllers\Buckets\BucketCopyController;
use App\Http\Controllers\Buckets\BucketStorageController;
use App\Http\Controllers\External\ExternalServiceController;
use App\Http\Controllers\External\ExternalSuggestionController;
use App\Http\Controllers\Logs\LogDownloadController;
use App\Http\Controllers\Projects\CanvasController;
use App\Http\Controllers\Projects\ConfigFileController;
use App\Http\Controllers\Projects\ConnectionController;
use App\Http\Controllers\Projects\DomainCertificateController;
use App\Http\Controllers\Projects\DomainController;
use App\Http\Controllers\Projects\EnvironmentProtectionController;
use App\Http\Controllers\Projects\ImageImportController;
use App\Http\Controllers\Projects\ImportController;
use App\Http\Controllers\Projects\LiveMomentController;
use App\Http\Controllers\Projects\LiveStatusController;
use App\Http\Controllers\Projects\LogRetentionController;
use App\Http\Controllers\Projects\MetricsRedirectController;
use App\Http\Controllers\Projects\PlanPreviewController;
use App\Http\Controllers\Projects\ProjectAnalyticsController;
use App\Http\Controllers\Projects\ProjectController;
use App\Http\Controllers\Projects\ProjectIconController;
use App\Http\Controllers\Projects\ProjectLogsController;
use App\Http\Controllers\Projects\ProjectMetricsController;
use App\Http\Controllers\Projects\ProjectSettingsController;
use App\Http\Controllers\Projects\ServiceController;
use App\Http\Controllers\Projects\ServiceSettingsController;
use App\Http\Controllers\Projects\TeamWelcomeController;
use App\Http\Controllers\Projects\VolumeMountController;
use App\Http\Controllers\Scaling\NextCacheController;
use App\Http\Controllers\Scaling\ReplicaHintController;
use Illuminate\Support\Facades\Route;

/*
| Projects, the canvas and the service panel (docs/08 §2). Registered from
| bootstrap/app.php. Ids are constrained to their grammar by
| TeamScopedBindings, so `/p/{project}/settings` or `/p/{project}/deployments`
| never match `{environment}`; controllers additionally check that nested
| resources belong together (RouteScope).
*/

Route::middleware(['web', 'auth', 'verified'])
    ->group(function (): void {
        Route::get('projects', [ProjectController::class, 'index'])->name('projects.index');
        Route::post('projects', [ProjectController::class, 'store'])->name('projects.store');
        // The one-time "Welcome to <team>" card (U26).
        Route::delete('projects/-/welcome', [TeamWelcomeController::class, 'destroy'])->name('projects.welcome.dismiss');

        // "Import a repository", the guided new-project flow.
        Route::get('projects/new', [ImportController::class, 'create'])->name('projects.import');
        Route::get('projects/-/inspect', [ImportController::class, 'inspect'])
            ->middleware('throttle:30,1')
            ->name('projects.import.inspect');
        Route::get('projects/-/plan-preview', [ImportController::class, 'planPreview'])
            ->middleware('throttle:60,1')
            ->name('projects.import.plan-preview');
        // The free addresses New project shows before anything exists.
        Route::get('projects/-/address', [ImportController::class, 'address'])
            ->middleware('throttle:60,1')
            ->name('projects.import.address');
        Route::post('projects/import', [ImportController::class, 'store'])->name('projects.import.store');
        // "Paste a Git URL": check a public repository, then continue with it (docs/19 §4.3).
        Route::get('projects/-/public-repository', [ImportController::class, 'checkUrl'])
            ->middleware('throttle:30,1')
            ->name('projects.import.check-url');
        Route::post('projects/-/public-repository', [ImportController::class, 'addUrl'])
            ->middleware('throttle:10,1')
            ->name('projects.import.add-url');
        // "Deploy an image" (U04): read the image's ports, then create and deploy.
        Route::get('projects/-/image', [ImageImportController::class, 'inspect'])
            ->middleware('throttle:30,1')
            ->name('projects.import.image');
        Route::post('projects/image', [ImageImportController::class, 'store'])->name('projects.import.image.store');
        Route::get('p/{project}', [ProjectController::class, 'show'])->name('projects.show');
        // Per-service usage metrics JSON (canvas nodes, Analytics → Resources).
        Route::get('p/{project}/-/metrics', ProjectMetricsController::class)->name('projects.metrics');
        // Request analytics JSON (docs/15 §5.4).
        Route::get('p/{project}/-/analytics', [ProjectAnalyticsController::class, 'data'])
            ->middleware('throttle:120,1')
            ->name('projects.analytics');

        Route::get('p/{project}/settings/{section?}', [ProjectSettingsController::class, 'show'])
            ->whereIn('section', ProjectSettingsSection::cases())
            ->name('projects.settings');
        Route::patch('p/{project}/settings', [ProjectSettingsController::class, 'update'])->name('projects.settings.update');
        Route::delete('p/{project}', [ProjectSettingsController::class, 'destroy'])
            ->middleware('throttle:20,1')
            ->name('projects.destroy');
        Route::post('p/{project}/environments', [ProjectSettingsController::class, 'storeEnvironment'])->name('projects.environments.store');
        // "Only team members" and its webhook exceptions (D128).
        Route::patch('p/{project}/settings/environments/{environment}/protection', [EnvironmentProtectionController::class, 'update'])->name('projects.environments.protection');

        // Config as code (docs/18): where launchroom.json is read from, "Check now", download.
        Route::patch('p/{project}/settings/config-file', [ConfigFileController::class, 'update'])->name('projects.config.update');
        Route::post('p/{project}/{environment}/-/config/sync', [ConfigFileController::class, 'sync'])
            ->middleware('throttle:10,1')
            ->name('projects.config.sync');
        Route::get('p/{project}/{environment}/-/config', [ConfigFileController::class, 'download'])
            ->middleware('throttle:30,1')
            ->name('projects.config.download');

        // Project icons (docs/08 §13): the stored file for members, upload and reset.
        Route::get('p/{project}/icon', [ProjectIconController::class, 'show'])->name('projects.icon');
        Route::post('p/{project}/icon', [ProjectIconController::class, 'store'])
            ->middleware('throttle:20,1')
            ->name('projects.icon.store');
        Route::delete('p/{project}/icon', [ProjectIconController::class, 'destroy'])
            ->middleware('throttle:20,1')
            ->name('projects.icon.destroy');

        Route::get('p/{project}/plan-preview', PlanPreviewController::class)
            ->middleware('throttle:30,1')
            ->name('projects.plan-preview');

        // Search across every environment of the project (JSON).
        Route::get('p/{project}/-/logs', [ProjectLogsController::class, 'projectEntries'])
            ->middleware('throttle:60,1')
            ->name('projects.logs.search');
        Route::get('p/{project}/-/logs/download', [LogDownloadController::class, 'project'])
            ->middleware('throttle:10,1')
            ->name('projects.logs.project-download');

        Route::get('p/{project}/{environment}', [CanvasController::class, 'show'])->name('projects.canvas');
        Route::get('p/{project}/{environment}/logs', [ProjectLogsController::class, 'show'])->name('projects.logs');
        // The project Analytics tab (D75): Traffic (docs/15 §5.4, numbers from
        // projects.analytics) and Resources (docs/15 §2.3, from projects.metrics).
        Route::get('p/{project}/{environment}/analytics', [ProjectAnalyticsController::class, 'show'])->name('projects.analytics-page');
        Route::get('p/{project}/{environment}/analytics/resources', [ProjectAnalyticsController::class, 'resources'])->name('projects.resources-page');
        // The former Metrics tab: redirects to Resources with its query.
        Route::get('p/{project}/{environment}/metrics', [MetricsRedirectController::class, 'project'])->name('projects.metrics-page');
        // Every service status of the environment (JSON, D108): the live-status store.
        Route::get('p/{project}/{environment}/-/status', LiveStatusController::class)
            ->middleware('throttle:240,1')
            ->name('projects.live-status');
        // The log explorer's lines and live runtime tails (JSON).
        Route::get('p/{project}/{environment}/-/logs', [ProjectLogsController::class, 'entries'])
            ->middleware('throttle:120,1')
            ->name('projects.logs.entries');
        Route::get('p/{project}/{environment}/-/logs/download', [LogDownloadController::class, 'environment'])
            ->middleware('throttle:10,1')
            ->name('projects.logs.download');
        Route::post('p/{project}/{environment}/-/logs/tail', [ProjectLogsController::class, 'startTail'])
            ->middleware('throttle:20,1')
            ->name('projects.logs.tail');
        Route::delete('p/{project}/{environment}/-/logs/tail', [ProjectLogsController::class, 'stopTail'])
            ->middleware('throttle:20,1')
            ->name('projects.logs.tail.stop');
        // Runtime log retention of an environment (opt-in).
        Route::patch('p/{project}/{environment}/log-retention', LogRetentionController::class)
            ->name('projects.log-retention');
        Route::put('p/{project}/{environment}/layout', [CanvasController::class, 'layout'])
            ->middleware('throttle:120,1')
            ->name('projects.layout');
        // Closes "Site is live" on this canvas (D166).
        Route::post('p/{project}/{environment}/-/live-moment/dismiss', [LiveMomentController::class, 'dismiss'])
            ->middleware('throttle:60,1')
            ->name('projects.live-moment.dismiss');
        // Cancels what the first deployment's card shows (D185).
        Route::post('p/{project}/{environment}/-/first-deployment/cancel', [LiveMomentController::class, 'cancel'])
            ->middleware('throttle:60,1')
            ->name('projects.first-deployment.cancel');
        Route::post('p/{project}/{environment}/-/first-deployment/retry', [LiveMomentController::class, 'retry'])
            ->middleware('throttle:20,1')
            ->name('projects.first-deployment.retry');

        Route::post('p/{project}/{environment}/services', [ServiceController::class, 'store'])->name('projects.services.store');
        Route::get('p/{project}/{environment}/s/{service}/{tab}', [CanvasController::class, 'movedTab'])
            ->whereIn('tab', ServiceSettingsSection::formerTabs())
            ->name('projects.services.moved');
        // The former Metrics tab of the panel: the service's Analytics view (D75).
        Route::get('p/{project}/{environment}/s/{service}/metrics', [MetricsRedirectController::class, 'service'])
            ->name('projects.services.metrics');
        Route::get('p/{project}/{environment}/s/{service}/{tab?}', [CanvasController::class, 'service'])
            ->whereIn('tab', ServicePanelTab::cases())
            ->name('projects.services.show');
        Route::get('p/{project}/{environment}/s/{service}/settings/{section}', [CanvasController::class, 'settingsSection'])
            ->whereIn('section', ServiceSettingsSection::cases())
            ->name('projects.services.section');
        Route::patch('p/{project}/{environment}/s/{service}/settings', [ServiceSettingsController::class, 'update'])->name('projects.services.settings');
        // The CPU-bound insight (D153): stage one more replica, or dismiss it.
        Route::post('p/{project}/{environment}/s/{service}/replica-hint', [ReplicaHintController::class, 'stage'])
            ->middleware('throttle:30,1')
            ->name('projects.services.replica-hint.stage');
        Route::post('p/{project}/{environment}/s/{service}/replica-hint/dismiss', [ReplicaHintController::class, 'dismiss'])
            ->middleware('throttle:30,1')
            ->name('projects.services.replica-hint.dismiss');
        // The shared Next.js cache (D155) for an app already above one replica.
        Route::post('p/{project}/{environment}/s/{service}/next-cache', [NextCacheController::class, 'stage'])
            ->middleware('throttle:30,1')
            ->name('projects.services.next-cache.stage');
        Route::post('p/{project}/{environment}/s/{service}/scaling/preview', [ServiceSettingsController::class, 'previewScaling'])
            ->middleware('throttle:120,1')
            ->name('projects.services.scaling-preview');
        Route::patch('p/{project}/{environment}/s/{service}/name', [ServiceSettingsController::class, 'rename'])->name('projects.services.rename');
        Route::post('p/{project}/{environment}/s/{service}/volumes', [ServiceSettingsController::class, 'addVolume'])->name('projects.services.volumes.store');
        Route::patch('p/{project}/{environment}/s/{service}/volumes/{volume}', [ServiceSettingsController::class, 'updateVolume'])
            ->name('projects.services.volumes.update');
        Route::delete('p/{project}/{environment}/s/{service}/volumes/{volume}', [ServiceSettingsController::class, 'removeVolume'])
            ->name('projects.services.volumes.destroy');
        // Shared volumes (D73): {service} mounts a volume of another service of the environment.
        Route::get('p/{project}/{environment}/s/{service}/volumes/{volume}/mount', [VolumeMountController::class, 'preview'])
            ->name('projects.services.volume-mounts.preview');
        Route::post('p/{project}/{environment}/s/{service}/volumes/{volume}/mount', [VolumeMountController::class, 'store'])
            ->name('projects.services.volume-mounts.store');
        Route::delete('p/{project}/{environment}/s/{service}/volumes/{volume}/mount', [VolumeMountController::class, 'destroy'])
            ->name('projects.services.volume-mounts.destroy');
        Route::patch('p/{project}/{environment}/s/{service}/image', [ServiceSettingsController::class, 'changeImage'])->name('projects.services.image');
        Route::patch('p/{project}/{environment}/s/{service}/buckets', [ServiceSettingsController::class, 'changeBuckets'])->name('projects.services.buckets');
        // Where a Bucket service's files live, per environment (D150).
        Route::post('p/{project}/{environment}/s/{service}/storage', [BucketStorageController::class, 'store'])
            ->middleware('throttle:20,1')
            ->name('projects.services.storage.store');
        Route::patch('p/{project}/{environment}/s/{service}/storage', [BucketStorageController::class, 'update'])
            ->middleware('throttle:20,1')
            ->name('projects.services.storage.update');
        Route::delete('p/{project}/{environment}/s/{service}/storage', [BucketStorageController::class, 'destroy'])->name('projects.services.storage.destroy');
        Route::post('p/{project}/{environment}/s/{service}/storage/retry', [BucketStorageController::class, 'retry'])->name('projects.services.storage.retry');
        Route::post('p/{project}/{environment}/s/{service}/storage/cancel', [BucketStorageController::class, 'cancel'])->name('projects.services.storage.cancel');
        // A Bucket service's standby copy on another server (D160).
        Route::post('p/{project}/{environment}/s/{service}/copy', [BucketCopyController::class, 'store'])
            ->middleware('throttle:20,1')
            ->name('projects.services.copy.store');
        Route::delete('p/{project}/{environment}/s/{service}/copy', [BucketCopyController::class, 'destroy'])->name('projects.services.copy.destroy');
        Route::post('p/{project}/{environment}/s/{service}/copy/deletes', [BucketCopyController::class, 'approveDeletes'])->name('projects.services.copy.deletes');
        Route::post('p/{project}/{environment}/s/{service}/copy/use', [BucketCopyController::class, 'failover'])->name('projects.services.copy.use');
        // An external service's values per environment, its check and previews choice (D159).
        Route::put('p/{project}/{environment}/s/{service}/external', [ExternalServiceController::class, 'update'])
            ->middleware('throttle:20,1')
            ->name('projects.services.external.update');
        Route::post('p/{project}/{environment}/s/{service}/external/check', [ExternalServiceController::class, 'check'])
            ->middleware('throttle:20,1')
            ->name('projects.services.external.check');
        Route::patch('p/{project}/{environment}/s/{service}/external/previews', [ExternalServiceController::class, 'previews'])->name('projects.services.external.previews');
        // Outside services found in the apps' variables (D162): put one on the canvas, or dismiss it.
        Route::post('p/{project}/{environment}/external-suggestions/move', [ExternalSuggestionController::class, 'move'])
            ->middleware('throttle:20,1')
            ->name('projects.external-suggestions.move');
        Route::post('p/{project}/{environment}/external-suggestions/dismiss', [ExternalSuggestionController::class, 'dismiss'])->name('projects.external-suggestions.dismiss');
        // App updates (D106, docs/04 §14): the team's list on Projects, then one service's.
        Route::get('-/app-updates', [AppUpdateListController::class, 'index'])
            ->middleware('throttle:120,1')
            ->name('app-updates.index');
        Route::post('p/{project}/{environment}/s/{service}/update', [AppUpdateController::class, 'store'])
            ->middleware('throttle:20,1')
            ->name('projects.services.update.store');
        Route::post('p/{project}/{environment}/s/{service}/update/cancel', [AppUpdateController::class, 'cancel'])->name('projects.services.update.cancel');
        Route::post('p/{project}/{environment}/s/{service}/update/check', [AppUpdateController::class, 'check'])
            ->middleware('throttle:10,1')
            ->name('projects.services.update.check');
        Route::put('p/{project}/{environment}/s/{service}/update/auto', [AppUpdateController::class, 'auto'])->name('projects.services.update.auto');
        Route::post('p/{project}/{environment}/s/{service}/plan', [ServiceSettingsController::class, 'replan'])
            ->middleware('throttle:10,1')
            ->name('projects.services.replan');
        Route::delete('p/{project}/{environment}/s/{service}', [ServiceController::class, 'destroy'])->name('projects.services.destroy');

        Route::post('p/{project}/{environment}/s/{service}/domains', [DomainController::class, 'store'])->name('projects.domains.store');
        Route::patch('p/{project}/{environment}/s/{service}/domains/{domain}', [DomainController::class, 'update'])->name('projects.domains.update');
        Route::put('p/{project}/{environment}/s/{service}/domains/{domain}/routing', [DomainController::class, 'routing'])->name('projects.domains.routing');
        Route::post('p/{project}/{environment}/s/{service}/domains/{domain}/verify', [DomainController::class, 'verify'])
            ->middleware('throttle:20,1')
            ->name('projects.domains.verify');
        Route::delete('p/{project}/{environment}/s/{service}/domains/{domain}', [DomainController::class, 'destroy'])->name('projects.domains.destroy');
        // "Retry now" for a failed certificate (one cert_retry task per edge, G16).
        Route::post('p/{project}/{environment}/s/{service}/domains/{domain}/certificate/retry', [DomainCertificateController::class, 'retry'])
            ->middleware('throttle:6,1')
            ->name('projects.domains.certificate.retry');

        Route::get('p/{project}/{environment}/connections/preview', [ConnectionController::class, 'preview'])
            ->middleware('throttle:120,1')
            ->name('projects.connections.preview');
        Route::post('p/{project}/{environment}/connections', [ConnectionController::class, 'store'])->name('projects.connections.store');
        Route::delete('p/{project}/{environment}/connections/{connection}', [ConnectionController::class, 'destroy'])->name('projects.connections.destroy');
    });
