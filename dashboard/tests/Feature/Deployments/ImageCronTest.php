<?php

declare(strict_types=1);

use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Deployments\DeployLatest;
use App\Actions\Services\ChangeServiceImage;
use App\Actions\Services\CreateService;
use App\Actions\Services\UpdateServiceSettings;
use App\Data\Audit\AuditActor;
use App\Data\Services\ChangeImageData;
use App\Data\Services\CreateServiceData;
use App\Data\Services\UpdateServiceSettingsData;
use App\Enums\DeploymentStatus;
use App\Enums\ServiceKind;
use App\Enums\TeamRole;
use App\Exceptions\DomainRuleViolation;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use Illuminate\Database\Eloquent\Builder;
use Tests\Support\Projects;

/*
| Crons of image services (D152): the cron runs the image its parent's
| deployment pinned, with its own command, and follows the parent's image
| changes, app updates and redeploys.
*/

const IC_WIKI = 'ghcr.io/acme/wiki@sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

const IC_WIKI_NEXT = 'ghcr.io/acme/wiki@sha256:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

beforeEach(function (): void {
    Projects::useTestKek();
});

/**
 * @return array{Team, Server, Project, Environment, Service, Service}
 */
function icProject(): array
{
    $team = Team::factory()->create();
    [$server] = Projects::server($team);
    $server->forceFill(['daemon_features' => ['cronSchedule']])->save();
    $project = Projects::create($team, 'wiki');
    $production = $project->production()->sole();
    $wiki = resolve(CreateService::class)->handle($project, CreateServiceData::from(['name' => 'wiki', 'kind' => ServiceKind::Image, 'source' => ['type' => 'image', 'reference' => IC_WIKI], 'port' => 3000]), null, AuditActor::system());
    $cron = resolve(CreateService::class)->handle($project, CreateServiceData::from(['name' => 'cleanup', 'kind' => ServiceKind::Cron, 'parentServiceId' => $wiki->public_id, 'startCommand' => ['node', 'jobs/cleanup.js']]), null, AuditActor::system());
    $instance = ServiceInstance::query()->where('environment_id', $production->id)->where('service_id', $cron->id)->sole();
    resolve(UpdateServiceSettings::class)->handle($instance, UpdateServiceSettingsData::from(['deploy' => [...$instance->deploy->toArray(), 'schedule' => ['cron' => '*/15 * * * *', 'timeZone' => 'UTC']]]));

    return [$team, $server, $project, $production, $wiki, $cron];
}

/**
 * The deployments in flight went live (servers would report them healthy).
 */
function icLive(Environment $environment): void
{
    foreach (Deployment::query()->where('environment_id', $environment->id)->whereNotIn('status', [DeploymentStatus::Active->value, DeploymentStatus::Superseded->value, DeploymentStatus::Failed->value])->get() as $deployment) {
        $deployment->forceFill(['status' => DeploymentStatus::Active])->save();
        ServiceInstance::query()->whereKey($deployment->service_instance_id)->update(['active_deployment_id' => $deployment->id]);
    }
}

function icLatest(Service $service): Deployment
{
    return Deployment::query()->whereHas('serviceInstance', static fn (Builder $query) => $query->where('service_id', $service->id))->latest('id')->firstOrFail();
}

test('a cron of an image service runs the image its parent pinned, with its own command and schedule', function (): void {
    [, $server, , $production, $wiki, $cron] = icProject();

    expect($cron->parent_service_id)->toBe($wiki->id)
        ->and($cron->source->reference ?? null)->toBe(IC_WIKI);

    resolve(DeployEnvironment::class)->handle($production, null, AuditActor::system());

    $deployment = icLatest($cron);
    expect($deployment->image)->not->toBeNull()
        ->and($deployment->image)->toBe(icLatest($wiki)->image)
        ->and($deployment->status)->toBe(DeploymentStatus::RollingOut);

    $workload = collect(Projects::nodeState($server)['workloads'])->firstWhere('deployment', $deployment->public_id);
    expect($workload['image'])->toBe(icLatest($wiki)->image)
        ->and($workload['args'] ?? $workload['command'])->toBe(['node', 'jobs/cleanup.js'])
        ->and($workload['schedule'])->toBe(['cron' => '*/15 * * * *', 'timeZone' => 'UTC'])
        ->and($workload)->not->toHaveKey('port');
});

test('changing the image changes its crons too, so they deploy together and run the new image', function (): void {
    [, , , $production, $wiki, $cron] = icProject();
    resolve(DeployEnvironment::class)->handle($production, null, AuditActor::system());
    icLive($production);

    resolve(ChangeServiceImage::class)->handle($wiki, new ChangeImageData(IC_WIKI_NEXT), AuditActor::system());

    $deployed = icLatest($cron)->id;
    expect($cron->refresh()->source->reference ?? null)->toBe(IC_WIKI_NEXT);

    resolve(DeployEnvironment::class)->handle($production, null, AuditActor::system());

    expect(icLatest($wiki)->image)->toContain('sha256:bbbb')
        ->and(icLatest($cron)->id)->not->toBe($deployed)
        ->and(icLatest($cron)->image)->toBe(icLatest($wiki)->image);
});

test('Deploy of the image redeploys its running crons; a worker can\'t run an image', function (): void {
    [$team, , $project, $production, $wiki, $cron] = icProject();
    resolve(DeployEnvironment::class)->handle($production, null, AuditActor::system());
    icLive($production);
    $before = icLatest($cron)->id;

    resolve(DeployLatest::class)->handle(ServiceInstance::query()->where('service_id', $wiki->id)->sole(), memberOf($team, TeamRole::Owner), AuditActor::system());

    expect(icLatest($cron)->id)->not->toBe($before)
        ->and(icLatest($cron)->image)->toBe(icLatest($wiki)->image);

    expect(fn () => resolve(CreateService::class)->handle($project, CreateServiceData::from(['name' => 'queue', 'kind' => ServiceKind::Worker, 'parentServiceId' => $wiki->public_id, 'startCommand' => ['node', 'worker.js']]), null, AuditActor::system()))
        ->toThrow(DomainRuleViolation::class, 'Workers run the image of an app service');
});

test('a cron of a database is refused', function (): void {
    $team = Team::factory()->create();
    $project = Projects::create($team, 'shop');
    $postgres = Projects::postgres($project);

    expect(fn () => resolve(CreateService::class)->handle($project, CreateServiceData::from(['name' => 'nightly', 'kind' => ServiceKind::Cron, 'parentServiceId' => $postgres->public_id, 'startCommand' => ['true']]), null, AuditActor::system()))
        ->toThrow(DomainRuleViolation::class, 'A cron runs the image of an app or image service');
});
