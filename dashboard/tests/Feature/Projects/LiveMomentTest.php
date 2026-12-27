<?php

declare(strict_types=1);

use App\Actions\LiveMoment\DismissLiveMoment;
use App\Data\Blueprints\BlueprintOrigin;
use App\Enums\DeploymentStatus;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\TeamRole;
use App\Events\Broadcasts\DeploymentUpdated;
use App\Events\DeploymentStatusChanged;
use App\Listeners\BroadcastDeploymentStatus;
use App\Models\Deployment;
use App\Models\Team;
use App\Queries\LiveMoment;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Support\Facades\Queue;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

beforeEach(fn () => Projects::useTestKek());

/**
 * "Site is live" (D166): the first site of each project, a template's and
 * an import's first go-live. Every other go-live gets the toast.
 */
function liveMomentOf(DeploymentUi $world): ?string
{
    return resolve(LiveMoment::class)->for($world->production->fresh())?->reason;
}

test('a project\'s first site going live is a live moment on its canvas, for anyone who can see it', function (): void {
    $world = DeploymentUi::make();
    $deployment = $world->latest($world->web);
    $host = $world->web->instances()->sole()->domains()->firstOrFail()->hostname;
    $viewer = $world->member(TeamRole::Viewer);

    $this->actingAs($viewer)->get(route('projects.canvas', [$world->project, $world->production]))
        ->assertInertia(fn ($page) => $page
            ->where('liveMoment.reason', 'project')
            ->where('liveMoment.deploymentId', $deployment->public_id)
            ->where('liveMoment.serviceName', 'web')
            ->where('liveMoment.host', $host)
            ->where('liveMoment.hasCustomDomain', false)
            ->where('liveMoment.preview.host', $host)
            ->where('liveMoment.alsoLive', []));

    // Closing it closes it for the team.
    $this->actingAs($viewer)->post(route('projects.live-moment.dismiss', [$world->project, $world->production]))->assertRedirect();

    expect($deployment->fresh()?->live_moment_dismissed_at)->not->toBeNull()
        ->and(liveMomentOf($world))->toBeNull();
});

test('the moment lasts an hour and never comes back for a redeploy', function (): void {
    $world = DeploymentUi::make();

    expect(liveMomentOf($world))->toBe('project');

    $this->travel(LiveMoment::WINDOW_MINUTES + 1)->minutes();
    expect(liveMomentOf($world))->toBeNull();

    // The second go-live of the same site: the toast, not the moment.
    $world->variable('GREETING', 'hello');
    $world->deploy('Second');
    $second = $world->latest($world->web);

    expect($second->status)->toBe(DeploymentStatus::Active)
        ->and(liveMomentOf($world))->toBeNull()
        ->and(resolve(LiveMoment::class)->isMoment($second))->toBeFalse();
});

test('a later site in the same project gets the toast, unless a template or an import brought it', function (): void {
    $world = DeploymentUi::make();
    resolve(DismissLiveMoment::class)->handle($world->production);

    $api = Projects::image($world->project, 'api');
    $world->deploy();
    $apiLive = $world->latest($api);

    expect($apiLive->went_live_at)->not->toBeNull()
        ->and(liveMomentOf($world))->toBeNull();

    $api->forceFill(['from_template' => 'umami'])->save();
    expect(liveMomentOf($world))->toBe('template')
        ->and(resolve(LiveMoment::class)->isMoment($apiLive))->toBeTrue();

    $api->forceFill(['from_template' => null, 'imported_from' => new BlueprintOrigin(ImportSourceKind::Dokploy, 'prj-shop', 'app-api', 'https://panel.example.com')])->save();
    expect(liveMomentOf($world))->toBe('import');
});

test('a service without a public address is no live moment', function (): void {
    $world = DeploymentUi::make(deploy: false);
    $world->web->instances()->sole()->domains()->delete();
    $world->deploy();

    expect(liveMomentOf($world))->toBeNull()
        ->and(resolve(LiveMoment::class)->isMoment($world->latest($world->web)))->toBeFalse();
});

test('services of a template that went live together show as one moment', function (): void {
    $world = DeploymentUi::make(deploy: false);
    $api = Projects::image($world->project, 'api');
    $world->web->forceFill(['from_template' => 'umami'])->save();
    $api->forceFill(['from_template' => 'umami'])->save();
    $world->deploy();

    $moment = resolve(LiveMoment::class)->for($world->production->fresh());

    expect($moment?->reason)->toBe('template')
        ->and(collect([$moment?->serviceName, ...($moment->alsoLive ?? [])])->sort()->values()->all())->toBe(['api', 'web']);

    resolve(DismissLiveMoment::class)->handle($world->production);
    expect(Deployment::query()->whereNotNull('live_moment_dismissed_at')->count())->toBeGreaterThanOrEqual(2)
        ->and(liveMomentOf($world))->toBeNull();
});

test('going live broadcasts the address for Visit and whether the canvas shows the moment', function (): void {
    $world = DeploymentUi::make();
    $deployment = $world->latest($world->web);
    $host = $world->web->instances()->sole()->domains()->firstOrFail()->hostname;
    Queue::fake();

    resolve(BroadcastDeploymentStatus::class)->handle(new DeploymentStatusChanged($deployment->id, DeploymentStatus::Routing, DeploymentStatus::Active));

    Queue::assertPushed(BroadcastEvent::class, fn (BroadcastEvent $job): bool => $job->event instanceof DeploymentUpdated
        && $job->event->deploymentId === $deployment->public_id
        && $job->event->url === 'https://'.$host
        && $job->event->liveMoment
        && $job->event->broadcastWith()['url'] === 'https://'.$host
        && $job->event->broadcastWith()['liveMoment'] === true);

    // Other status changes carry neither.
    resolve(BroadcastDeploymentStatus::class)->handle(new DeploymentStatusChanged($deployment->id, DeploymentStatus::Queued, DeploymentStatus::Building));
    Queue::assertPushed(BroadcastEvent::class, fn (BroadcastEvent $job): bool => $job->event instanceof DeploymentUpdated
        && $job->event->status === 'building'
        && $job->event->url === null
        && ! $job->event->liveMoment);
});

test('only members can close another team\'s moment', function (): void {
    $world = DeploymentUi::make();
    $stranger = memberOf(Team::factory()->create(), TeamRole::Owner);

    $this->actingAs($stranger)->post(route('projects.live-moment.dismiss', [$world->project, $world->production]))->assertNotFound();

    expect(liveMomentOf($world))->toBe('project');
});
