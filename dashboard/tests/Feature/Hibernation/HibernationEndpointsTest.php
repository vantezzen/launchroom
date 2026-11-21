<?php

declare(strict_types=1);

use App\Enums\AuditAction;
use App\Enums\DaemonTaskType;
use App\Enums\Hibernation\HibernationEventKind;
use App\Enums\Hibernation\HibernationHold;
use App\Enums\Hibernation\HibernationMode;
use App\Enums\Hibernation\HibernationState;
use App\Enums\Hibernation\HibernationTrigger;
use App\Enums\TeamRole;
use App\Events\NodeStateInvalidated;
use App\Models\AuditEvent;
use App\Models\DaemonTask;
use App\Models\Environment;
use App\Models\Hibernation\HibernationEvent;
use App\Models\Previews\Preview;
use App\Models\Previews\PreviewSettings;
use App\Models\Team;
use Illuminate\Support\Facades\Event;
use Tests\Support\DeploymentUi;
use Tests\Support\Hibernation;
use Tests\Support\PreviewFlow;
use Tests\Support\Projects;

/*
| docs/24 §2.3, §2.4, §11: Settings → Hibernation (update on the instance,
| applied at once, audited), the recommendation's dismissal, a preview's
| opt-out, and Wake now / Hibernate now (the Start/Stop ability: a pinned
| `hibernation` task, audited). Other teams get 404, guests 401.
*/

beforeEach(fn () => Projects::useTestKek());

/**
 * @return array{project: string, environment: string, service: string}
 */
function hibServiceArgs(DeploymentUi $world): array
{
    return $world->serviceArgs();
}

test('the policy matrix of a service\'s hibernation', function (): void {
    $world = Hibernation::world();
    $viewer = $world->member(TeamRole::Viewer);
    $developer = $world->member(TeamRole::Developer);
    $stranger = memberOf(Team::factory()->create(), TeamRole::Owner);
    $args = hibServiceArgs($world);
    Hibernation::group($world->server, Hibernation::instance($world), HibernationState::Awake);

    $this->getJson(route('hibernation.services.show', $args))->assertUnauthorized();
    $this->actingAs($stranger)->getJson(route('hibernation.services.show', $args))->assertNotFound();
    $this->actingAs($stranger)->patchJson(route('hibernation.services.update', $args), ['mode' => 'hold'])->assertNotFound();
    $this->actingAs($stranger)->postJson(route('hibernation.services.wake', $args))->assertNotFound();

    $shown = $this->actingAs($viewer)->getJson(route('hibernation.services.show', $args))->assertOk();
    expect($shown->json('mode'))->toBe('off')
        ->and($shown->json('canManage'))->toBeFalse()
        ->and($shown->json('canOperate'))->toBeFalse()
        ->and($shown->json('eligibility.offered'))->toBeTrue()
        ->and($shown->json('status.state'))->toBe('awake')
        ->and($shown->json('idleOptions'))->toBe([5, 15, 30, 60, 180, 720, 1440]);

    $this->actingAs($viewer)->patchJson(route('hibernation.services.update', $args), ['mode' => 'hold'])->assertForbidden();
    $this->actingAs($viewer)->postJson(route('hibernation.services.dismiss', $args))->assertForbidden();
    $this->actingAs($viewer)->postJson(route('hibernation.services.wake', $args))->assertForbidden();
    $this->actingAs($viewer)->postJson(route('hibernation.services.hibernate', $args))->assertForbidden();

    $this->actingAs($developer)->getJson(route('hibernation.services.show', $args))->assertOk()->assertJson(['canManage' => true, 'canOperate' => true]);
    $this->actingAs($developer)->postJson(route('hibernation.services.dismiss', $args))->assertNoContent();
    expect(Hibernation::instance($world)->hibernation_recommendation_dismissed_at)->not->toBeNull();
});

test('turning it on applies at once, re-renders its server and is audited', function (): void {
    $world = Hibernation::world();
    $developer = $world->member(TeamRole::Developer);
    Event::fake([NodeStateInvalidated::class]);

    $this->actingAs($developer)->patchJson(route('hibernation.services.update', hibServiceArgs($world)), ['mode' => 'wake_screen', 'idleMinutes' => 60])
        ->assertOk()
        ->assertJson(['mode' => 'wake_screen', 'idleMinutes' => 60]);

    $instance = Hibernation::instance($world);
    expect($instance->hibernation_mode)->toBe(HibernationMode::WakeScreen)
        ->and($instance->hibernation_idle_minutes)->toBe(60);
    Event::assertDispatched(NodeStateInvalidated::class, static fn (NodeStateInvalidated $event): bool => in_array($world->server->id, $event->serverIds, true));

    $audit = AuditEvent::query()->where('action', AuditAction::ServiceHibernationChanged)->sole();
    expect($audit->meta)->toMatchArray(['from' => 'off', 'to' => 'wake_screen', 'idleMinutes' => '60', 'instance' => $instance->public_id]);

    $this->actingAs($developer)->patchJson(route('hibernation.services.update', hibServiceArgs($world)), ['mode' => 'off'])->assertOk();
    expect(Hibernation::instance($world)->hibernation_mode)->toBeNull();

    $this->actingAs($developer)->patchJson(route('hibernation.services.update', hibServiceArgs($world)), ['mode' => 'hold', 'idleMinutes' => 7])->assertUnprocessable();
});

test('a blocked mode is refused with its reason; the scheduler confirmation unblocks it', function (): void {
    $world = Hibernation::world();
    $developer = $world->member(TeamRole::Developer);
    $instance = Hibernation::instance($world);
    Hibernation::schedulers($instance, [['library' => 'node-cron', 'source' => 'package.json']]);

    $this->actingAs($developer)->patchJson(route('hibernation.services.update', hibServiceArgs($world)), ['mode' => 'wake_screen'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.acknowledgeSchedulers.0', 'web runs scheduled jobs in its own process (node-cron in package.json). They don’t run while it hibernates.');

    $this->actingAs($developer)->patchJson(route('hibernation.services.update', hibServiceArgs($world)), ['mode' => 'wake_screen', 'acknowledgeSchedulers' => true])->assertOk();

    $instance->refresh();
    expect($instance->hibernation_mode)->toBe(HibernationMode::WakeScreen)
        ->and($instance->hibernation_scheduler_ack)->toBe(['node-cron'])
        ->and($instance->hibernation_scheduler_ack_by_id)->toBe($developer->id);

    Hibernation::supports($world->server, hibernation: false);
    $this->actingAs($developer)->patchJson(route('hibernation.services.update', hibServiceArgs($world)), ['mode' => 'hold'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.mode.0', "{$world->server->name} runs an older launchroom. Update it to use hibernation.");
});

test('a database is never offered the setting', function (): void {
    $world = Hibernation::world();

    $this->actingAs($world->member(TeamRole::Developer))->patchJson(route('hibernation.services.update', $world->serviceArgs($world->postgres)), ['mode' => 'hold'])->assertUnprocessable();
});

test('Wake now and Hibernate now are pinned tasks for the group\'s server, audited, reused while open', function (): void {
    $world = Hibernation::world();
    $developer = $world->member(TeamRole::Developer);
    $instance = Hibernation::instance($world);
    $args = hibServiceArgs($world);

    // Not hibernating on its server: nothing to wake.
    $this->actingAs($developer)->postJson(route('hibernation.services.wake', $args))->assertConflict();

    Hibernation::group($world->server, $instance);
    $first = $this->actingAs($developer)->postJson(route('hibernation.services.wake', $args), ['force' => true])->assertAccepted()->json('task');
    $again = $this->actingAs($developer)->postJson(route('hibernation.services.wake', $args))->assertAccepted()->json('task');

    $task = DaemonTask::query()->where('public_id', $first)->sole();
    expect($again)->toBe($first)
        ->and($task->type)->toBe(DaemonTaskType::Hibernation)
        ->and($task->server_id)->toBe($world->server->id)
        ->and($task->pinned_to_server)->toBeTrue()
        ->and($task->required_features)->toBe(['hibernation'])
        ->and((array) $task->spec)->toEqual(['group' => $instance->public_id, 'action' => 'wake', 'force' => true]);

    $hibernate = $this->actingAs($developer)->postJson(route('hibernation.services.hibernate', $args))->assertAccepted()->json('task');
    expect((array) DaemonTask::query()->where('public_id', $hibernate)->sole()->spec)->toEqual(['group' => $instance->public_id, 'action' => 'hibernate']);

    expect(AuditEvent::query()->where('action', AuditAction::ServiceWoken)->count())->toBe(1)
        ->and(AuditEvent::query()->where('action', AuditAction::ServiceHibernated)->sole()->meta)->toMatchArray(['trigger' => 'manual', 'instance' => $instance->public_id]);
});

test('Hibernate now is refused while nothing could wake it again', function (): void {
    $world = Hibernation::world();
    Hibernation::group($world->server, Hibernation::instance($world), HibernationState::Awake, ['hold' => HibernationHold::NoRoute]);

    $this->actingAs($world->member(TeamRole::Developer))->postJson(route('hibernation.services.hibernate', hibServiceArgs($world)))
        ->assertConflict()
        ->assertJsonPath('message', 'No domain on this server reaches web, so nothing could wake it.');

    expect(DaemonTask::query()->where('type', DaemonTaskType::Hibernation->value)->count())->toBe(0);
});

test('a preview: its opt-out, Wake now for the whole environment, and the project setting', function (): void {
    PreviewFlow::setUp();
    [$team, $server, , $project] = PreviewFlow::project();
    Hibernation::supports($server);
    PreviewFlow::event($project);
    PreviewFlow::run($server);
    $environment = Environment::query()->whereKey(Preview::query()->sole()->environment_id)->sole();
    $args = ['project' => $project->public_id, 'environment' => $environment->public_id];
    $viewer = memberOf($team, TeamRole::Viewer);
    $developer = memberOf($team, TeamRole::Developer);
    $stranger = memberOf(Team::factory()->create(), TeamRole::Owner);

    $this->getJson(route('hibernation.environments.show', $args))->assertUnauthorized();
    $this->actingAs($stranger)->getJson(route('hibernation.environments.show', $args))->assertNotFound();
    $this->actingAs($viewer)->getJson(route('hibernation.environments.show', $args))->assertOk()->assertJson(['projectEnabled' => true, 'off' => false, 'idleMinutes' => 30, 'mode' => 'wake_screen', 'canManage' => false]);
    $this->actingAs($viewer)->patchJson(route('hibernation.environments.update', $args), ['off' => true])->assertForbidden();
    $this->actingAs($viewer)->postJson(route('hibernation.environments.wake', $args))->assertForbidden();

    $this->actingAs($developer)->patchJson(route('hibernation.environments.update', $args), ['off' => true])->assertOk()->assertJson(['off' => true]);
    expect($environment->refresh()->hibernation)->toBe('off')
        ->and(AuditEvent::query()->where('action', AuditAction::ServiceHibernationChanged)->sole()->subject_type)->toBe('environment');

    Hibernation::group($server, $environment);
    $task = $this->actingAs($developer)->postJson(route('hibernation.environments.wake', $args))->assertAccepted()->json('task');
    expect(DaemonTask::query()->where('public_id', $task)->sole()->spec->group)->toBe($environment->public_id);
    $this->actingAs($developer)->postJson(route('hibernation.environments.hibernate', $args))->assertAccepted();

    // The project's preview setting (Settings → Previews).
    Event::fake([NodeStateInvalidated::class]);
    $this->actingAs($developer)->put(route('projects.previews.settings', $project), [
        'enabled' => true, 'baseEnvironmentId' => null, 'targetBranches' => '', 'requiredLabel' => '', 'maxConcurrent' => 3, 'expiryDays' => 7,
        'forkPolicy' => 'off', 'protection' => true, 'allowProductionClone' => false,
        'hibernation' => true, 'hibernationIdleMinutes' => 60, 'hibernationMode' => 'hold',
    ])->assertSessionHasNoErrors();

    $settings = PreviewSettings::forProject($project);
    expect($settings->hibernation_idle_minutes)->toBe(60)
        ->and($settings->hibernation_mode)->toBe(HibernationMode::Hold);
    Event::assertDispatched(NodeStateInvalidated::class, static fn (NodeStateInvalidated $event): bool => in_array($server->id, $event->serverIds, true));
});

test('a lasting environment has no environment-wide opt-out', function (): void {
    $world = Hibernation::world();

    $this->actingAs($world->member(TeamRole::Developer))->patchJson(route('hibernation.environments.update', $world->envArgs()), ['off' => true])->assertUnprocessable();
});

test('the status counts today\'s wakes and their average ready time', function (): void {
    $world = Hibernation::world();
    $instance = Hibernation::instance($world);
    $group = Hibernation::group($world->server, $instance, HibernationState::Awake);
    $event = fn (int $seq, HibernationEventKind $kind, ?int $ms, int $minutesAgo): HibernationEvent => HibernationEvent::query()->create([
        'team_id' => $world->team->id, 'server_id' => $world->server->id, 'seq' => $seq, 'key' => $group->key,
        'environment_id' => $instance->environment_id, 'service_instance_id' => $instance->id,
        'kind' => $kind, 'trigger' => HibernationTrigger::Request, 'at' => now()->subMinutes($minutesAgo), 'duration_ms' => $ms,
    ]);
    $event(1, HibernationEventKind::Hibernated, 900, 30);
    $event(2, HibernationEventKind::Woke, 400, 20);
    $event(3, HibernationEventKind::Woke, 800, 5);
    $event(4, HibernationEventKind::Woke, null, 1);

    $shown = $this->actingAs($world->member(TeamRole::Viewer))->getJson(route('hibernation.services.show', hibServiceArgs($world)))->assertOk();

    expect($shown->json('status.wakesToday'))->toBe(3)
        ->and($shown->json('status.averageReadyMs'))->toBe(600);
});
