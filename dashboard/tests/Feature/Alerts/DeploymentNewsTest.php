<?php

declare(strict_types=1);

use App\Actions\Alerts\QueueDeploymentNews;
use App\Enums\Alerts\AlertChannelKind;
use App\Enums\Alerts\AlertDeliveryEvent;
use App\Enums\Alerts\AlertDeliveryStatus;
use App\Enums\Alerts\AlertKind;
use App\Enums\Alerts\AlertRule;
use App\Enums\DeploymentStatus;
use App\Enums\TeamRole;
use App\Events\DeploymentStatusChanged;
use App\Listeners\Alerts\RaiseDeployFailedAlerts;
use App\Models\Alerts\Alert;
use App\Models\Alerts\AlertChannel;
use App\Models\Alerts\AlertDelivery;
use App\Queries\OpenAlerts;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\Alerts;
use Tests\Support\DeploymentUi;
use Tests\Support\Projects;

/*
 * Deploy news (U62, D124, docs/15 §3.5): a channel can also hear when a
 * deploy goes live, is rolled back, or a preview is ready, through the
 * same deliveries as alerts. Nothing is sent without the subscription.
 */

beforeEach(function (): void {
    Projects::useTestKek();
    Alerts::fakeDns();
    config(['app.url' => 'https://dash.example.com']);
    Http::fake([
        'hooks.slack.com/*' => Http::response('ok'),
        'hooks.example.com/*' => Http::response(['ok' => true]),
    ]);
});

function subscribe(AlertChannel $channel, AlertDeliveryEvent ...$events): void
{
    $channel->forceFill(['events' => array_map(static fn (AlertDeliveryEvent $event): string => $event->value, $events)])->save();
}

test('a Slack channel that subscribed hears "web is live" when a deploy goes live', function (): void {
    $world = DeploymentUi::make(false);
    $admin = $world->member(TeamRole::Admin);
    $slack = Alerts::channel($world->team, $admin);
    subscribe($slack, AlertDeliveryEvent::Live);
    $quiet = Alerts::channel($world->team, $admin, AlertChannelKind::Webhook);

    $world->deploy();

    $deliveries = AlertDelivery::query()->where('channel_id', $slack->id)->get();
    expect($deliveries)->not->toBeEmpty()
        ->and($deliveries->every(static fn (AlertDelivery $delivery): bool => $delivery->event === AlertDeliveryEvent::Live && $delivery->status === AlertDeliveryStatus::Sent && $delivery->alert_id === null && $delivery->deployment_id !== null))->toBeTrue()
        ->and(AlertDelivery::query()->where('channel_id', $quiet->id)->count())->toBe(0);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'hooks.slack.com')
        && str_contains($request->body(), 'web is live in production')
        && str_contains($request->body(), ':rocket:'));
});

test('a webhook gets the deployment.live event, signed like every other event', function (): void {
    $world = DeploymentUi::make(false);
    $hook = Alerts::channel($world->team, $world->member(TeamRole::Owner), AlertChannelKind::Webhook);
    subscribe($hook, AlertDeliveryEvent::Live, AlertDeliveryEvent::RolledBack);

    $world->deploy();

    Http::assertSent(function (Request $request) use ($world): bool {
        $body = json_decode($request->body(), true);

        return $request->hasHeader('X-Launchroom-Signature')
            && $request->header('X-Launchroom-Event')[0] === 'deployment.live'
            && $body['type'] === 'deployment.live'
            && $body['project']['name'] === $world->project->name
            && $body['rule'] === null;
    });
});

test('a launchroom rollback is its own event and its alert says "Rolled back"', function (): void {
    $world = DeploymentUi::make();
    $owner = $world->member(TeamRole::Owner);
    $slack = Alerts::channel($world->team, $owner);
    subscribe($slack, AlertDeliveryEvent::RolledBack);

    $deployment = $world->latest($world->web);
    $deployment->forceFill(['rollback_reason' => 'The new version kept crashing.'])->save();

    expect(resolve(QueueDeploymentNews::class)->handle($deployment))->toBe(1)
        ->and(AlertDelivery::query()->where('channel_id', $slack->id)->sole()->event)->toBe(AlertDeliveryEvent::RolledBack);
    Http::assertSent(fn (Request $request): bool => str_contains($request->body(), 'web was rolled back in production'));

    resolve(RaiseDeployFailedAlerts::class)->handle(new DeploymentStatusChanged($deployment->id, DeploymentStatus::RollingOut, DeploymentStatus::Active));

    $alert = Alert::query()->where('rule', AlertRule::DeployFailed->value)->sole();
    expect($alert->kind)->toBe(AlertKind::RolledBack)
        ->and(resolve(OpenAlerts::class)->forEnvironment($world->team->id, $world->production->id)[$deployment->service_instance_id][0]->label)->toBe('Rolled back');
});

test('admins choose a channel\'s deploy news; unknown events are refused', function (): void {
    $world = DeploymentUi::make(false);
    $admin = $world->member(TeamRole::Admin);
    $channel = Alerts::channel($world->team, $admin);

    $this->actingAs($admin)
        ->patch(route('notifications.channels.update', $channel), ['events' => ['live', 'preview_ready']])
        ->assertSessionHasNoErrors();
    expect($channel->refresh()->events)->toBe(['live', 'preview_ready']);

    $this->actingAs($admin)
        ->patch(route('notifications.channels.update', $channel), ['events' => ['fired']])
        ->assertSessionHasErrors('events.0');

    $this->actingAs($world->member(TeamRole::Developer))
        ->patch(route('notifications.channels.update', $channel), ['events' => []])
        ->assertForbidden();
    expect($channel->refresh()->events)->toBe(['live', 'preview_ready']);
});
