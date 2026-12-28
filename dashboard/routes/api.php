<?php

declare(strict_types=1);

use App\Enums\ApiAbility;
use App\Http\Controllers\Api\V1\AnalyticsController;
use App\Http\Controllers\Api\V1\AppUpdateController;
use App\Http\Controllers\Api\V1\CliSessionController;
use App\Http\Controllers\Api\V1\CommandController;
use App\Http\Controllers\Api\V1\ConfigController;
use App\Http\Controllers\Api\V1\CronRequestRunController;
use App\Http\Controllers\Api\V1\DatabaseAccessController;
use App\Http\Controllers\Api\V1\DeploymentController;
use App\Http\Controllers\Api\V1\DeploymentFailureController;
use App\Http\Controllers\Api\V1\DomainController;
use App\Http\Controllers\Api\V1\DownloadController;
use App\Http\Controllers\Api\V1\EnvironmentController;
use App\Http\Controllers\Api\V1\ExportController;
use App\Http\Controllers\Api\V1\ImportController;
use App\Http\Controllers\Api\V1\ImportRunController;
use App\Http\Controllers\Api\V1\ImportSourceController;
use App\Http\Controllers\Api\V1\LogController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\OpenApiController;
use App\Http\Controllers\Api\V1\PreviewController;
use App\Http\Controllers\Api\V1\ProjectController;
use App\Http\Controllers\Api\V1\SecurityController;
use App\Http\Controllers\Api\V1\ServerController;
use App\Http\Controllers\Api\V1\ServiceActionController;
use App\Http\Controllers\Api\V1\TraceController;
use App\Http\Controllers\Api\V1\TransferController;
use App\Http\Controllers\Api\V1\VariableController;
use App\Http\Middleware\EnforceTokenScope;
use App\Http\Middleware\IdempotentRequest;
use App\Http\Middleware\RequireTokenAbility;
use App\Support\Transfers\DownloadToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

/*
| Public API v1 (docs/16 §2). Registered under /api/v1 from bootstrap/app.php,
| outside the web group: no session, no cookies, no CSRF. Bearer tokens only
| (Sanctum, team-bound, expiring). Every route declares the ability it needs;
| controllers authorize with the same policies as the dashboard, whose
| permission checks are narrowed by the token (User::hasTeamPermission).
*/

$ability = static fn (ApiAbility $ability): string => RequireTokenAbility::class.':'.$ability->value;

Route::middleware(SubstituteBindings::class)->group(function () use ($ability): void {
    // Public: the OpenAPI document and the CLI sign-in (docs/16 §4).
    Route::get('openapi.json', OpenApiController::class)
        ->middleware('throttle:60,1')
        ->name('api.openapi');
    Route::post('cli/sessions', [CliSessionController::class, 'store'])
        ->middleware('throttle:api-cli-start')
        ->name('api.cli.sessions.store');
    Route::post('cli/sessions/token', [CliSessionController::class, 'token'])
        ->middleware('throttle:api-cli-poll')
        ->name('api.cli.sessions.token');

    // EnforceTokenScope runs after the bindings: scoped tokens stay in their project or service (docs/16 §1.4).
    Route::middleware(['auth:sanctum', 'throttle:api', EnforceTokenScope::class])
        ->name('api.')
        ->group(function () use ($ability): void {
            Route::get('me', MeController::class)->name('me');

            Route::middleware($ability(ApiAbility::Read))->group(function (): void {
                Route::get('projects', [ProjectController::class, 'index'])->name('projects.index');
                Route::get('projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
                Route::get('projects/{project}/environments', [ProjectController::class, 'environments'])->name('projects.environments');
                Route::get('environments/{environment}', [EnvironmentController::class, 'show'])->name('environments.show');
                Route::get('environments/{environment}/services', [EnvironmentController::class, 'services'])->name('services.index');
                Route::get('environments/{environment}/services/{service}', [EnvironmentController::class, 'service'])->name('services.show');
                Route::get('environments/{environment}/deployments', [DeploymentController::class, 'index'])->name('deployments.index');
                Route::get('deployments/{deployment}', [DeploymentController::class, 'show'])->name('deployments.show');
                Route::get('deployments/{deployment}/failure', [DeploymentFailureController::class, 'show'])->name('deployments.failure');
                Route::get('deployments/{deployment}/logs', [LogController::class, 'deployment'])->name('deployments.logs');
                Route::get('deployments/{deployment}/logs/stream', [LogController::class, 'deploymentStream'])->name('deployments.logs.stream');
                Route::get('environments/{environment}/logs', [LogController::class, 'environment'])->name('environments.logs');
                Route::get('environments/{environment}/logs/stream', [LogController::class, 'environmentStream'])->name('environments.logs.stream');
                Route::get('servers', [ServerController::class, 'index'])->name('servers.index');
                Route::get('servers/{server}', [ServerController::class, 'show'])->name('servers.show');
                Route::get('environments/{environment}/services/{service}/domains', [DomainController::class, 'index'])->name('domains.index');
                // Request analytics (docs/15 §5.4).
                Route::get('analytics', [AnalyticsController::class, 'overview'])->name('analytics.team');
                Route::get('environments/{environment}/analytics', [AnalyticsController::class, 'environment'])->name('analytics.environment');
                Route::get('environments/{environment}/services/{service}/analytics', [AnalyticsController::class, 'service'])->name('analytics.service');
                // Security center (docs/22 §11): read-only.
                Route::get('security/findings', [SecurityController::class, 'findings'])->name('security.findings.index');
                Route::get('security/findings/{finding}', [SecurityController::class, 'finding'])->name('security.findings.show');
                Route::get('security/inventory', [SecurityController::class, 'inventory'])->name('security.inventory');
                Route::get('security/waf', [SecurityController::class, 'waf'])->name('security.waf');
                Route::get('environments/{environment}/services/{service}/inventory', [SecurityController::class, 'serviceInventory'])->name('security.service-inventory');
                // launchroom.json (docs/18 §7): checks are dry runs, nothing is stored.
                Route::get('environments/{environment}/config/status', [ConfigController::class, 'status'])->name('config.status');
                Route::post('environments/{environment}/config/validate', [ConfigController::class, 'check'])->middleware('throttle:api-write')->name('config.validate');
                Route::post('environments/{environment}/config/diff', [ConfigController::class, 'diff'])->middleware('throttle:api-write')->name('config.diff');
                // Previews (docs/06 §7) and rays (docs/23 §6), D111.
                Route::get('projects/{project}/previews', [PreviewController::class, 'index'])->name('previews.index');
                Route::post('traces/decode', [TraceController::class, 'decode'])->middleware('throttle:api-write')->name('traces.decode');
                // App updates of image services (D106).
                Route::get('app-updates', [AppUpdateController::class, 'index'])->name('app-updates.index');
            });

            Route::middleware([$ability(ApiAbility::Deploy), 'throttle:api-write', IdempotentRequest::class])->group(function () use ($ability): void {
                Route::post('environments/{environment}/deployments', [DeploymentController::class, 'store'])->name('deployments.store');
                Route::post('environments/{environment}/deploy', [DeploymentController::class, 'deployEnvironment'])->name('environments.deploy');
                Route::post('deployments/{deployment}/redeploy', [DeploymentController::class, 'redeploy'])->name('deployments.redeploy');
                Route::post('deployments/{deployment}/rollback', [DeploymentController::class, 'rollback'])->name('deployments.rollback');
                Route::post('deployments/{deployment}/cancel', [DeploymentController::class, 'cancel'])->name('deployments.cancel');
                // Deploy now on a push waiting for its commit's checks (D111).
                Route::post('deployments/{deployment}/skip-checks', [DeploymentController::class, 'skipChecks'])->name('deployments.skip-checks');
                Route::post('environments/{environment}/auto-deploy/resume', [EnvironmentController::class, 'resumeAutoDeploy'])->name('environments.auto-deploy.resume');
                // A failed deployment's suggested fix (D111): `deploy` and `fix`, since it changes a setting.
                Route::post('deployments/{deployment}/fixes/{code}', [DeploymentFailureController::class, 'fix'])->middleware($ability(ApiAbility::Fix))->name('deployments.fixes.apply');
                // An app update changes the image and deploys (D106): `update` next to `deploy`.
                Route::post('environments/{environment}/services/{service}/update', [AppUpdateController::class, 'apply'])->middleware($ability(ApiAbility::Update))->name('app-updates.apply');
                // Service lifecycle (D68): the service panel header's actions.
                Route::post('environments/{environment}/services/{service}/deploy', [ServiceActionController::class, 'deploy'])->name('services.deploy');
                Route::post('environments/{environment}/services/{service}/restart', [ServiceActionController::class, 'restart'])->name('services.restart');
                Route::post('environments/{environment}/services/{service}/stop', [ServiceActionController::class, 'stop'])->name('services.stop');
                Route::post('environments/{environment}/services/{service}/start', [ServiceActionController::class, 'start'])->name('services.start');
            });

            Route::middleware($ability(ApiAbility::EnvRead))->group(function (): void {
                Route::get('environments/{environment}/services/{service}/variables', [VariableController::class, 'index'])->name('variables.index');
                Route::get('environments/{environment}/variables/{variable}/value', [VariableController::class, 'value'])->name('variables.value');
                Route::get('environments/{environment}/services/{service}/env', [VariableController::class, 'env'])->name('variables.env');
                Route::get('environments/{environment}/config', [ConfigController::class, 'export'])->name('config.export');
            });

            Route::middleware([$ability(ApiAbility::EnvWrite), 'throttle:api-write', IdempotentRequest::class])->group(function (): void {
                Route::post('environments/{environment}/services/{service}/variables', [VariableController::class, 'store'])->name('variables.store');
                Route::patch('environments/{environment}/variables/{variable}', [VariableController::class, 'update'])->name('variables.update');
                Route::delete('environments/{environment}/variables/{variable}', [VariableController::class, 'destroy'])->name('variables.destroy');
            });

            // Data import and export (docs/14 §12.7): the opt-in data:transfer ability.
            Route::middleware([$ability(ApiAbility::DataTransfer)])->group(function (): void {
                Route::get('transfers/{transfer}', [TransferController::class, 'show'])->name('transfers.show');
                Route::put('transfers/{transfer}/chunks/{index}', [TransferController::class, 'chunk'])->whereNumber('index')->middleware('throttle:transfer-chunks')->name('transfers.chunks');
                Route::get('imports/{import}', [ImportController::class, 'show'])->name('imports.show');
                Route::get('exports/{export}', [ExportController::class, 'show'])->name('exports.show');
                Route::get('downloads/{token}', DownloadController::class)->where('token', DownloadToken::ROUTE_PATTERN)->name('downloads.show');

                Route::middleware(['throttle:api-write', IdempotentRequest::class])->group(function (): void {
                    Route::post('environments/{environment}/services/{service}/transfers', [TransferController::class, 'store'])->name('transfers.store');
                    Route::post('transfers/{transfer}/complete', [TransferController::class, 'complete'])->name('transfers.complete');
                    Route::delete('transfers/{transfer}', [TransferController::class, 'destroy'])->name('transfers.destroy');
                    Route::post('environments/{environment}/services/{service}/imports', [ImportController::class, 'store'])->name('imports.store');
                    Route::post('environments/{environment}/services/{service}/exports', [ExportController::class, 'store'])->name('exports.store');
                });

                // Not idempotent: its answer is a one-use bearer link, which is never stored (docs/16 §2.1); a retry makes a new link.
                Route::post('exports/{export}/link', [ExportController::class, 'link'])->middleware('throttle:api-write')->name('exports.link');
            });

            // One-off commands (D105): the opt-in `run` ability.
            Route::middleware([$ability(ApiAbility::Run)])->group(function (): void {
                Route::get('environments/{environment}/services/{service}/commands', [CommandController::class, 'catalogue'])->name('commands.index');
                Route::get('environments/{environment}/services/{service}/command-runs', [CommandController::class, 'index'])->name('command-runs.index');
                Route::get('command-runs/{commandRun}', [CommandController::class, 'show'])->name('command-runs.show');
                Route::get('command-runs/{commandRun}/output', [CommandController::class, 'output'])->name('command-runs.output');
                Route::get('command-runs/{commandRun}/output/stream', [CommandController::class, 'stream'])->name('command-runs.output.stream');

                // Run now of a cron that requests a path (D139).
                Route::get('environments/{environment}/services/{service}/cron-request-runs/{task}', [CronRequestRunController::class, 'show'])
                    ->where('task', '[a-z]{2,4}_[0-7][0-9A-HJKMNP-TV-Z]{25}')
                    ->name('cron-request-runs.show');

                Route::middleware(['throttle:api-write', IdempotentRequest::class])->group(function (): void {
                    Route::post('environments/{environment}/services/{service}/command-runs', [CommandController::class, 'store'])->name('command-runs.store');
                    Route::post('command-runs/{commandRun}/cancel', [CommandController::class, 'cancel'])->name('command-runs.cancel');
                    Route::post('environments/{environment}/services/{service}/cron-request-runs', [CronRequestRunController::class, 'store'])->name('cron-request-runs.store');
                });
            });

            // Imports from other platforms (D134, docs/25 §6.6): the opt-in `projects:import` ability.
            Route::middleware([$ability(ApiAbility::ProjectsImport)])->group(function () use ($ability): void {
                Route::get('import-platforms', [ImportSourceController::class, 'platforms'])->name('import-platforms.index');
                Route::get('import-sources', [ImportSourceController::class, 'index'])->name('import-sources.index');
                Route::get('import-runs', [ImportRunController::class, 'index'])->name('import-runs.index');
                Route::get('import-runs/{importRun}', [ImportRunController::class, 'show'])->name('import-runs.show');
                Route::get('import-runs/{importRun}/inventory', [ImportRunController::class, 'inventory'])->name('import-runs.inventory');
                Route::get('import-runs/{importRun}/plan', [ImportRunController::class, 'plan'])->name('import-runs.plan');
                Route::get('import-runs/{importRun}/cutover', [ImportRunController::class, 'cutover'])->name('import-runs.cutover');

                Route::middleware('throttle:api-write')->group(function () use ($ability): void {
                    Route::middleware(IdempotentRequest::class)->group(function (): void {
                        Route::post('import-sources', [ImportSourceController::class, 'store'])->name('import-sources.store');
                        Route::post('import-sources/{importSource}/runs', [ImportSourceController::class, 'run'])->name('import-sources.runs.store');
                        Route::post('import-runs/{importRun}/start', [ImportRunController::class, 'start'])->name('import-runs.start');
                    });
                    Route::patch('import-sources/{importSource}', [ImportSourceController::class, 'update'])->name('import-sources.update');
                    Route::put('import-sources/{importSource}/token', [ImportSourceController::class, 'reconnect'])->name('import-sources.token');
                    Route::delete('import-sources/{importSource}', [ImportSourceController::class, 'destroy'])->name('import-sources.destroy');
                    Route::put('import-runs/{importRun}/choices', [ImportRunController::class, 'choices'])->name('import-runs.choices');
                    Route::post('import-runs/{importRun}/answers', [ImportRunController::class, 'answer'])->name('import-runs.answers');
                    Route::post('import-runs/{importRun}/discover', [ImportRunController::class, 'discover'])->name('import-runs.discover');
                    Route::post('import-runs/{importRun}/cancel', [ImportRunController::class, 'cancel'])->name('import-runs.cancel');
                    Route::post('import-runs/{importRun}/items/{importItem}/retry', [ImportRunController::class, 'retry'])->name('import-runs.items.retry');
                    Route::post('import-runs/{importRun}/items/{importItem}/skip', [ImportRunController::class, 'skip'])->name('import-runs.items.skip');
                    Route::post('import-runs/{importRun}/items/{importItem}/copy-latest', [ImportRunController::class, 'copyLatest'])->name('import-runs.items.copy-latest');
                    Route::post('import-runs/{importRun}/items/{importItem}/check', [ImportRunController::class, 'check'])->name('import-runs.items.check');
                    // A dump for a database row: the upload itself goes through the transfer endpoints (data:transfer).
                    Route::post('import-runs/{importRun}/items/{importItem}/upload', [ImportRunController::class, 'upload'])
                        ->middleware([$ability(ApiAbility::DataTransfer), IdempotentRequest::class])
                        ->name('import-runs.items.upload');
                });
            });

            // A database for `launchroom run` (D182, docs/09 R39): the opt-in `databases:connect` ability.
            // Not idempotent: its answers hold the password, which is never stored with a response.
            Route::middleware([$ability(ApiAbility::DatabasesConnect)])->group(function (): void {
                Route::post('environments/{environment}/services/{service}/database-accesses', [DatabaseAccessController::class, 'store'])->middleware('throttle:api-write')->name('database-accesses.store');
                Route::get('database-accesses/{remoteAccess}', [DatabaseAccessController::class, 'show'])->name('database-accesses.show');
                Route::delete('database-accesses/{remoteAccess}', [DatabaseAccessController::class, 'destroy'])->name('database-accesses.destroy');
            });

            Route::middleware([$ability(ApiAbility::DomainsWrite), 'throttle:api-write', IdempotentRequest::class])->group(function (): void {
                Route::post('environments/{environment}/services/{service}/domains', [DomainController::class, 'store'])->name('domains.store');
                Route::delete('environments/{environment}/domains/{domain}', [DomainController::class, 'destroy'])->name('domains.destroy');
            });
        });
});
