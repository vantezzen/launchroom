<?php

declare(strict_types=1);

use App\Actions\Deployments\DeployEnvironment;
use App\Data\Audit\AuditActor;
use App\Data\Domains\DnsCheckData;
use App\Data\LiveMoment\FirstDeploymentData;
use App\Enums\DeploymentFailureClass;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentStepName;
use App\Enums\DeploymentStepStatus;
use App\Enums\DomainKind;
use App\Enums\Domains\DnsCheckStatus;
use App\Enums\TeamRole;
use App\Events\Broadcasts\DeploymentUpdated;
use App\Events\DeploymentStatusChanged;
use App\Listeners\BroadcastDeploymentStatus;
use App\Models\DeploymentStep;
use App\Models\Service;
use App\Models\Team;
use App\Queries\FirstDeployment;
use App\Queries\LiveMoment;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Support\Facades\Queue;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

beforeEach(fn () => Projects::useTestKek());

/*
 * "First deployment" on the canvas (D185): the same first deployments as
 * "Site is live", while they run and after they failed.
 */

function firstDeploymentOf(DeploymentUi $world): ?FirstDeploymentData
{
    return resolve(FirstDeployment::class)->for($world->production->fresh());
}

/** Everything of the shop deploys and nothing reported yet. */
function startFirstDeployment(DeploymentUi $world): void
{
    resolve(DeployEnvironment::class)->handle($world->production, null, AuditActor::system());
}

function failFirst(DeploymentUi $world, Service $service): void
{
    $deployment = $world->latest($service);
    DeploymentStep::query()->updateOrCreate(['deployment_id' => $deployment->id, 'name' => DeploymentStepName::Rollout], [
        'status' => DeploymentStepStatus::Failed,
        'started_at' => now()->subMinute(),
        'finished_at' => now(),
    ]);
    $deployment->fail(DeploymentFailureClass::RuntimeError, 'The container keeps crashing: it exited with code 1.');
}

test('the card leads with the app while its database starts, then gives way to "Site is live"', function (): void {
    $world = DeploymentUi::make(deploy: false);
    startFirstDeployment($world);
    $host = $world->web->instances()->sole()->domains()->firstOrFail()->hostname;

    $this->actingAs($world->member(TeamRole::Viewer))->get(route('projects.canvas', [$world->project, $world->production]))
        ->assertInertia(fn ($page) => $page
            ->where('liveMoment', null)
            ->where('firstDeployment.state', 'deploying')
            ->where('firstDeployment.serviceName', 'web')
            ->where('firstDeployment.host', $host)
            ->where('firstDeployment.failure', null)
            ->where('firstDeployment.canCancel', false)
            ->where('firstDeployment.services.0.name', 'postgres')
            ->where('firstDeployment.services.0.state', 'deploying'));

    for ($i = 0; $i < 4; $i++) {
        Projects::report($world->server);
    }

    expect(firstDeploymentOf($world))->toBeNull()
        ->and(resolve(LiveMoment::class)->for($world->production->fresh()))->not->toBeNull();
});

test('a rollout that waits for another service says which one', function (): void {
    $world = DeploymentUi::make(deploy: false);
    startFirstDeployment($world);
    DeploymentStep::query()->updateOrCreate(['deployment_id' => $world->latest($world->web)->id, 'name' => DeploymentStepName::Rollout], [
        'status' => DeploymentStepStatus::Running,
        'started_at' => now(),
        'meta' => ['waitingFor' => 'api'],
    ]);

    expect(firstDeploymentOf($world)?->lastLine)->toBe('Waiting for api to start');
});

test('with several apps it stays until the last one finished, and lists the others', function (): void {
    $world = DeploymentUi::make(deploy: false);
    $api = Projects::image($world->project, 'api');
    startFirstDeployment($world);

    $card = firstDeploymentOf($world);
    expect($card?->serviceName)->toBe('web')
        ->and(array_map(fn ($service) => $service->name, $card->services ?? []))->toEqualCanonicalizing(['postgres', 'api']);

    // web went live, api still starts: the card is about api now.
    $this->travel(5)->seconds();
    $web = $world->latest($world->web);
    $web->forceFill(['status' => DeploymentStatus::Active, 'went_live_at' => now(), 'finished_at' => now()])->save();

    $card = firstDeploymentOf($world);
    expect($card?->serviceId)->toBe($api->public_id)
        ->and(collect($card->services ?? [])->firstWhere('name', 'web')?->state)->toBe('live');
});

test('a failure shows why with its log, a retry deploys again, and closing it closes it for the team', function (): void {
    $world = DeploymentUi::make(deploy: false);
    startFirstDeployment($world);
    $world->logs($world->latest($world->web), ['Starting', 'Error: DATABASE_URL is not set'], step: 'rollout');
    failFirst($world, $world->web);
    $failed = $world->latest($world->web);
    $developer = $world->member(TeamRole::Developer);

    $this->actingAs($developer)->get(route('projects.canvas', [$world->project, $world->production]))
        ->assertInertia(fn ($page) => $page
            ->where('firstDeployment.state', 'failed')
            ->where('firstDeployment.deploymentId', $failed->public_id)
            ->where('firstDeployment.failure.deployment.id', $failed->public_id)
            ->where('firstDeployment.failureLogs.lines.1.text', 'Error: DATABASE_URL is not set'));

    // Only people who may deploy can retry.
    $this->actingAs($world->member(TeamRole::Viewer))->post(route('projects.first-deployment.retry', [$world->project, $world->production]))->assertForbidden();
    $this->actingAs($developer)->post(route('projects.first-deployment.retry', [$world->project, $world->production]))->assertRedirect();

    expect($world->latest($world->web)->id)->not->toBe($failed->id)
        ->and(firstDeploymentOf($world)?->state)->toBe('deploying');

    failFirst($world, $world->web);
    $this->actingAs($developer)->post(route('projects.live-moment.dismiss', [$world->project, $world->production]))->assertRedirect();
    expect(firstDeploymentOf($world)?->state)->not->toBe('failed');
});

test('a failure leaves the canvas after a day', function (): void {
    $world = DeploymentUi::make(deploy: false);
    startFirstDeployment($world);
    failFirst($world, $world->web);
    failFirst($world, $world->postgres);

    // The database failed first: it is the reason to read.
    expect(firstDeploymentOf($world)?->serviceName)->toBe('postgres');

    $this->travel(FirstDeployment::FAILED_HOURS + 1)->hours();
    expect(firstDeploymentOf($world))->toBeNull();
});

test('Cancel stops what can still be stopped, for people who may deploy', function (): void {
    $world = DeploymentUi::make(deploy: false);
    startFirstDeployment($world);
    $world->latest($world->web)->forceFill(['status' => DeploymentStatus::Building])->save();
    $route = route('projects.first-deployment.cancel', [$world->project, $world->production]);

    $this->actingAs($world->member(TeamRole::Viewer))->post($route)->assertForbidden();
    $this->actingAs(memberOf(Team::factory()->create(), TeamRole::Owner))->post($route)->assertNotFound();
    $this->actingAs($world->member(TeamRole::Developer))->post($route)->assertRedirect();

    expect($world->latest($world->web)->status)->toBe(DeploymentStatus::Cancelled)
        ->and(firstDeploymentOf($world))->toBeNull();
});

test('a service added to a live project has no card', function (): void {
    $world = DeploymentUi::make();
    Projects::image($world->project, 'api');
    startFirstDeployment($world);

    expect(firstDeploymentOf($world))->toBeNull();
});

test('its broadcasts say the canvas shows it, so its toasts stay quiet there', function (): void {
    $world = DeploymentUi::make(deploy: false);
    startFirstDeployment($world);
    failFirst($world, $world->web);
    Queue::fake();

    resolve(BroadcastDeploymentStatus::class)->handle(new DeploymentStatusChanged($world->latest($world->web)->id, DeploymentStatus::RollingOut, DeploymentStatus::Failed));

    Queue::assertPushed(BroadcastEvent::class, fn (BroadcastEvent $job): bool => $job->event instanceof DeploymentUpdated
        && $job->event->status === 'failed'
        && $job->event->liveMoment);
});

test('Visit uses the free address until a custom domain has its DNS record', function (): void {
    $world = DeploymentUi::make();
    $instance = $world->web->instances()->sole();
    $generated = $instance->domains()->where('kind', DomainKind::Generated)->firstOrFail();
    $custom = $generated->replicate(['public_id']);
    $custom->forceFill(['kind' => DomainKind::Custom, 'hostname' => 'shop.example.com', 'verification' => null])->save();
    $check = fn (DnsCheckStatus $status) => $custom->forceFill(['verification' => new DnsCheckData($status, 'shop.example.com', [], [], null, '', now()->toIso8601String())])->save();

    expect(LiveMoment::address($instance))->toBe($generated->hostname);

    $check(DnsCheckStatus::Missing);
    expect(LiveMoment::address($instance))->toBe($generated->hostname);

    $check(DnsCheckStatus::Ok);
    expect(LiveMoment::address($instance))->toBe('shop.example.com');

    // Nothing else to visit: the moment names the domain without Visit.
    $check(DnsCheckStatus::Missing);
    $generated->delete();
    expect(LiveMoment::address($instance))->toBe('shop.example.com')
        ->and(LiveMoment::address($instance, reachable: true))->toBeNull()
        ->and(resolve(LiveMoment::class)->for($world->production->fresh())?->reachable)->toBeFalse();
});

test('a template\'s first step comes with "Site is live"', function (): void {
    $world = DeploymentUi::make(deploy: false);
    $world->web->forceFill(['from_template' => 'pocketbase'])->save();
    $world->deploy();

    expect(resolve(LiveMoment::class)->for($world->production->fresh())?->firstStep?->title)->not->toBeNull();
});
