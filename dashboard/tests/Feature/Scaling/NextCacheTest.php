<?php

declare(strict_types=1);

use App\Actions\Backups\EnsureBackupSchedules;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Environments\CreateEnvironment;
use App\Actions\Services\UpdateServiceSettings;
use App\Data\Audit\AuditActor;
use App\Data\Environments\CreateEnvironmentData;
use App\Data\Services\DatabaseSource;
use App\Data\Services\ScalingSettings;
use App\Data\Services\UpdateServiceSettingsData;
use App\Enums\ChangeEffect;
use App\Enums\ConnectionMode;
use App\Enums\ConnectionStyle;
use App\Enums\DatabaseEngine;
use App\Enums\DatabaseFlavour;
use App\Enums\ServiceKind;
use App\Enums\TeamRole;
use App\Enums\VariableExposure;
use App\Exceptions\DomainRuleViolation;
use App\Models\Backups\BackupSchedule;
use App\Models\Connection;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Variable;
use App\Queries\CurrentEnvironmentSpec;
use App\Queries\StagedChangesView;
use App\Services\Backups\BackupSubjects;
use App\Services\Variables\ReplicaWarnings;
use App\Support\Connections\ConnectionVariables;
use App\Support\NextCache\NextCache;
use Tests\Support\Backups;
use Tests\Support\PreviewFlow;
use Tests\Support\Projects;

/*
| The shared Next.js cache (D155): a Next.js app built with the launchroom
| adapter that goes above one replica gets a Valkey cache node and a
| next-cache connection in the same staged change; never twice; previews
| get the node empty; nothing to back up.
*/

beforeEach(function (): void {
    PreviewFlow::setUp();
});

/** The app's plan preview says Next.js through the launchroom adapter. */
function ncNextPlan(ServiceInstance $instance, string $framework = 'next', bool $adapter = true): void
{
    $instance->forceFill(['plan' => ['status' => 'ready', 'summary' => [
        'builder' => 'railpack', 'builderReason' => 'preset', 'provider' => 'node', 'framework' => $framework, 'port' => 3000,
        'presets' => [['name' => $framework === 'next' ? 'nextjs' : $framework, 'version' => 3, 'decisions' => $adapter ? [['id' => NextCache::ADAPTER_DECISION, 'title' => 'launchroom deployment adapter']] : []]],
        'warnings' => [['code' => 'isr-cache-warning', 'message' => 'With more than one replica, ISR and revalidateTag need a shared cache handler (e.g. Redis).']],
    ]]])->save();
}

function ncInstance(Service $service, Environment $environment): ServiceInstance
{
    return ServiceInstance::query()->current()->where('service_id', $service->id)->where('environment_id', $environment->id)->with('service')->sole();
}

function ncScale(ServiceInstance $instance, int $replicas): ServiceInstance
{
    return resolve(UpdateServiceSettings::class)->handle($instance, new UpdateServiceSettingsData(
        scaling: ScalingSettings::from([...$instance->refresh()->scaling->toArray(), 'replicas' => $replicas]),
    ));
}

/** @return list<Service> */
function ncCaches(Project $project): array
{
    return array_values(Service::query()->where('project_id', $project->id)->where('kind', ServiceKind::Database->value)->get()
        ->filter(static fn (Service $service): bool => $service->source instanceof DatabaseSource && $service->source->isCache())->all());
}

test('scaling a Next.js app above one replica stages a cache node and its connection, with the reason', function (): void {
    [, , , $project, $production, , $web] = PreviewFlow::project();
    $app = ncInstance($web, $production);
    ncNextPlan($app);

    ncScale($app, 2);

    $caches = ncCaches($project);
    expect($caches)->toHaveCount(1);
    $cache = $caches[0];
    $source = $cache->source;
    expect($cache->name)->toBe('web cache')
        ->and($cache->slug)->toBe('web-cache')
        ->and($source)->toBeInstanceOf(DatabaseSource::class)
        ->and($source->engine)->toBe(DatabaseEngine::Valkey)
        ->and($source->flavour)->toBe(DatabaseFlavour::Cache);

    $node = ncInstance($cache, $production);
    $command = implode(' ', $node->deploy->startCommand ?? []);
    expect($command)->toContain('--maxmemory 64mb')
        ->and($command)->toContain('--maxmemory-policy allkeys-lru')
        ->and($command)->toContain("--save ''")
        ->and($command)->toContain('--appendonly no')
        ->and($command)->toContain('requirepass $REDIS_PASSWORD')
        ->and($node->scaling->memoryMb)->toBe(NextCache::CONTAINER_MEMORY_MB);

    $connection = Connection::query()->where('from_service_id', $web->id)->where('to_service_id', $cache->id)->sole();
    expect($connection->style)->toBe(ConnectionStyle::NextCache)
        ->and($connection->mode)->toBe(ConnectionMode::Private)
        ->and($connection->injected)->toBe([NextCache::BUILD_VARIABLE, NextCache::URL_VARIABLE]);

    $spec = resolve(CurrentEnvironmentSpec::class)->get($production);
    $variables = collect($spec->connectionVariablesOf($spec->service($web->public_id)))->keyBy('key');
    expect(VariableExposure::classify(NextCache::BUILD_VARIABLE))->toBe(VariableExposure::Both)
        ->and(VariableExposure::classify(NextCache::URL_VARIABLE))->toBe(VariableExposure::Runtime)
        ->and($variables->keys()->sort()->values()->all())->toContain(NextCache::BUILD_VARIABLE, NextCache::URL_VARIABLE);

    $staged = resolve(StagedChangesView::class)->get($production->refresh());
    $groups = collect($staged->groups)->keyBy('serviceId');
    expect($groups[$cache->public_id]->effect)->toBe(ChangeEffect::New)
        ->and($groups[$cache->public_id]->note)->toBe(NextCache::reason('web'))
        ->and($groups[$web->public_id]->effect)->toBe(ChangeEffect::Rebuild)
        ->and($groups[$web->public_id]->note)->toBe(NextCache::rebuildReason('web cache'));
});

test('repeated replica changes never add a second cache, and going back to one keeps it', function (): void {
    [, , , $project, $production, , $web] = PreviewFlow::project();
    $app = ncInstance($web, $production);
    ncNextPlan($app);

    ncScale($app, 2);
    ncScale($app, 3);
    ncScale($app, 1);
    expect(ncCaches($project))->toHaveCount(1);

    ncScale($app, 2);
    expect(ncCaches($project))->toHaveCount(1)
        ->and(Connection::query()->where('from_service_id', $web->id)->where('style', ConnectionStyle::NextCache->value)->count())->toBe(1);
});

test('no cache for apps that aren’t Next.js through the adapter, bring their own handler, or stay at one replica', function (string $case): void {
    [, , , $project, $production, , $web] = PreviewFlow::project();
    $app = ncInstance($web, $production);

    match ($case) {
        'laravel' => ncNextPlan($app, 'laravel'),
        'next without the adapter' => ncNextPlan($app, adapter: false),
        'own handler' => (function () use ($app): void {
            ncNextPlan($app);
            $deployment = Deployment::query()->where('service_instance_id', $app->id)->whereNotNull('plan')->latest('id')->firstOrFail();
            $plan = $deployment->plan?->toArray() ?? [];
            $plan['summary']['next'] = ['adapterVersion' => '0.3.0', 'nextVersion' => '16.4.2', 'middleware' => false, 'imageOptimization' => true, 'sharp' => true,
                'cacheHandler' => true, 'cacheHandlerSource' => 'own', 'routes' => ['appPages' => 1, 'appRoutes' => 0, 'pages' => 0, 'pagesApi' => 0, 'staticFiles' => 0, 'prerendered' => 0, 'isr' => 0, 'edge' => 0]];
            $deployment->forceFill(['plan' => $plan])->save();
        })(),
        'no plan yet' => null,
    };

    ncScale($app, 2);

    expect(ncCaches($project))->toBe([]);
})->with(['laravel', 'next without the adapter', 'own handler', 'no plan yet']);

test('the cache of another environment is added where the app scales up', function (): void {
    [, , , $project, $production, , $web] = PreviewFlow::project();
    // Staging copied from production before the cache existed.
    $staging = resolve(CreateEnvironment::class)->handle($project, new CreateEnvironmentData(name: 'staging', baseEnvironmentId: $production->public_id), null, AuditActor::system());
    ncNextPlan(ncInstance($web, $production));
    ncScale(ncInstance($web, $production), 2);
    $cache = ncCaches($project)[0];
    expect(ServiceInstance::query()->current()->where('service_id', $cache->id)->where('environment_id', $staging->id)->exists())->toBeFalse();

    $stagingApp = ncInstance($web, $staging);
    ncNextPlan($stagingApp);
    ncScale($stagingApp, 2);

    expect(ncCaches($project))->toHaveCount(1)
        ->and(ServiceInstance::query()->current()->where('service_id', $cache->id)->where('environment_id', $staging->id)->exists())->toBeTrue()
        ->and(Connection::query()->where('from_service_id', $web->id)->count())->toBe(2);
});

test('a preview gets the cache node empty, with the cache settings at half the size', function (): void {
    [, $server, , $project, $production, , $web] = PreviewFlow::project();
    ncNextPlan(ncInstance($web, $production));
    ncScale(ncInstance($web, $production), 2);
    $cache = ncCaches($project)[0];
    resolve(DeployEnvironment::class)->handle($production, null, AuditActor::system());
    PreviewFlow::run($server);

    $preview = PreviewFlow::event($project)->environment;
    expect($preview)->toBeInstanceOf(Environment::class);

    $node = ncInstance($cache, $preview);
    $spec = resolve(CurrentEnvironmentSpec::class)->get($preview);
    expect($node->preview_strategy?->value)->toBe('new_empty')
        ->and(implode(' ', $node->deploy->startCommand ?? []))->toContain('allkeys-lru')
        ->and(implode(' ', $node->deploy->startCommand ?? []))->toContain('--maxmemory 32mb')
        ->and($node->scaling->memoryMb)->toBe(64)
        ->and(implode(' ', ncInstance($cache, $production)->deploy->startCommand ?? []))->toContain('--maxmemory 64mb')
        ->and(ncInstance($web, $preview)->scaling->replicas)->toBe(1)
        ->and(collect($spec->connections)->contains(static fn ($connection): bool => $connection->style === ConnectionStyle::NextCache))->toBeTrue()
        ->and(ncCaches($project))->toHaveCount(1);
});

test('a cache has nothing to back up', function (): void {
    [$team, , , $project, $production, , $web] = PreviewFlow::project();
    ncNextPlan(ncInstance($web, $production));
    ncScale(ncInstance($web, $production), 2);
    $node = ncInstance(ncCaches($project)[0], $production);

    Backups::fakeEnvironment();
    Backups::destination($team, memberOf($team, TeamRole::Owner), 'Primary', makeDefault: true);
    resolve(EnsureBackupSchedules::class)->handle();

    expect(BackupSubjects::for($node))->toBeNull()
        ->and(BackupSchedule::query()->where('service_instance_id', $node->id)->exists())->toBeFalse();
});

test('the ISR warning goes away once the app has a shared cache', function (): void {
    [, , , $project, $production, , $web] = PreviewFlow::project();
    $app = ncInstance($web, $production);
    ncNextPlan($app);
    $warnings = static function () use ($project, $production, $web, $app): array {
        $spec = resolve(CurrentEnvironmentSpec::class)->get($production->refresh());

        return resolve(ReplicaWarnings::class)->for($project, $spec, $spec->service($web->public_id), $app->refresh()->plan?->summary);
    };

    expect($warnings())->toHaveCount(1);
    ncScale($app, 2);
    expect($warnings())->toBe([]);
});

test('next-cache connects only to Valkey and Redis, and is the default from a Next.js app to a cache', function (): void {
    [, , , $project, $production, $postgres, $web] = PreviewFlow::project();
    ncNextPlan(ncInstance($web, $production));
    ncScale(ncInstance($web, $production), 2);
    $cache = ncCaches($project)[0];
    $redis = Projects::database($project, 'redis', '7');

    expect(ConnectionVariables::styles($postgres))->not->toContain(ConnectionStyle::NextCache)
        ->and(ConnectionVariables::styles($redis))->toContain(ConnectionStyle::NextCache)
        ->and(ConnectionVariables::defaultStyle($web, $cache))->toBe(ConnectionStyle::NextCache)
        ->and(ConnectionVariables::defaultStyle($web, $redis))->toBe(ConnectionStyle::Url)
        ->and(fn () => resolve(ConnectionVariables::class)->for(PreviewFlow::gitApp($project, 'api'), $postgres, ConnectionMode::Private, ConnectionStyle::NextCache))
        ->toThrow(DomainRuleViolation::class);
});

test('"Add a shared cache" stages it for an app already above one replica, with the settings permission', function (): void {
    [$team, , , $project, $production, , $web] = PreviewFlow::project();
    $app = ncInstance($web, $production);
    ncNextPlan($app);
    $app->forceFill(['scaling' => ScalingSettings::from([...$app->scaling->toArray(), 'replicas' => 2])])->save();
    $url = route('projects.services.next-cache.stage', [$project, $production, $web]);

    $this->actingAs(memberOf($team, TeamRole::Viewer))->post($url)->assertForbidden();
    expect(ncCaches($project))->toBe([]);

    $this->actingAs(memberOf($team, TeamRole::Owner))->post($url)->assertRedirect();
    expect(ncCaches($project))->toHaveCount(1);
    expect(Variable::query()->where('service_id', $web->id)->where('key', NextCache::URL_VARIABLE)->exists())->toBeTrue();
});
