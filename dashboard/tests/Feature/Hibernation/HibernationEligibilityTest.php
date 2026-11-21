<?php

declare(strict_types=1);

use App\Actions\Connections\CreateConnection;
use App\Data\Audit\AuditActor;
use App\Enums\ConnectionMode;
use App\Enums\ConnectionStyle;
use App\Enums\EnvironmentKind;
use App\Enums\Hibernation\HibernationBlocker;
use App\Enums\Hibernation\HibernationMode;
use App\Enums\Hibernation\StartSampleSource;
use App\Enums\ServerRole;
use App\Models\Hibernation\WorkloadStartSample;
use App\Models\Placement;
use App\Models\Volume;
use App\Services\Hibernation\HibernationEligibility;
use Illuminate\Support\Facades\DB;
use Tests\Support\Hibernation;
use Tests\Support\Projects;

/*
| docs/24 §3: where hibernation may be turned on, every blocking reason with
| its words, the start-time limits per mode, the scheduler confirmation and
| the warnings that never block.
*/

beforeEach(fn () => Projects::useTestKek());

function eligibility(): HibernationEligibility
{
    return resolve(HibernationEligibility::class);
}

/**
 * @param  list<int>  $readyMs  newest last
 */
function startSamples(int $instanceId, array $readyMs): void
{
    foreach ($readyMs as $i => $ms) {
        WorkloadStartSample::query()->create([
            'service_instance_id' => $instanceId,
            'workload_id' => 'wl_'.str_pad((string) $i, 26, '0', STR_PAD_LEFT),
            'started_at' => now()->subMinutes(100 - $i),
            'ready_ms' => $ms,
            'source' => StartSampleSource::Deploy,
        ]);
    }
}

test('a deployed web service with a domain on its one edge may hibernate in both modes', function (): void {
    $world = Hibernation::world();
    $check = eligibility()->forInstance(Hibernation::instance($world));

    expect($check->offered)->toBeTrue()
        ->and($check->general)->toBeNull()
        ->and($check->allows(HibernationMode::Hold))->toBeTrue()
        ->and($check->allows(HibernationMode::WakeScreen))->toBeTrue()
        ->and($check->allows(HibernationMode::Off))->toBeFalse()
        ->and($check->startMs)->toBeNull()
        ->and($check->monitorHint)->toBe('An uptime monitor on / keeps web awake. Point it at a health path such as /up.');
});

test('databases and previews are not offered the setting', function (): void {
    $world = Hibernation::world();

    expect(eligibility()->forInstance(Hibernation::instance($world, $world->postgres))->offered)->toBeFalse();

    $world->production->forceFill(['kind' => EnvironmentKind::Preview])->save();
    expect(eligibility()->forInstance(Hibernation::instance($world)->refresh())->offered)->toBeFalse();
});

test('no_domain: a service without a domain', function (): void {
    $world = Hibernation::world();
    $instance = Hibernation::instance($world);
    $instance->domains()->delete();
    $world->deploy();

    $reason = eligibility()->forInstance($instance->refresh())->general;

    expect($reason?->code)->toBe(HibernationBlocker::NoDomain)
        ->and($reason?->text)->toBe('Hibernation wakes web when a request arrives at its domain. Add a domain to use it.');
});

test('server_unsupported: its server runs an older launchroom', function (): void {
    $world = Hibernation::world();
    Hibernation::supports($world->server, hibernation: false);
    $world->server->forceFill(['name' => 'fra-1'])->save();

    $reason = eligibility()->forInstance(Hibernation::instance($world))->general;

    expect($reason?->code)->toBe(HibernationBlocker::ServerUnsupported)
        ->and($reason?->text)->toBe('fra-1 runs an older launchroom. Update it to use hibernation.');
});

test('other_server: a replica runs on a server that is not its edge', function (): void {
    $world = Hibernation::world();
    $world->server->forceFill(['name' => 'fra-1'])->save();
    [$runtime] = Projects::server($world->team, [ServerRole::Runtime], ip: '203.0.113.8');
    $runtime->forceFill(['name' => 'fra-2'])->save();
    Hibernation::supports($runtime);
    $instance = Hibernation::instance($world);
    Placement::query()->where('service_instance_id', $instance->id)->update(['server_id' => $runtime->id]);

    $reason = eligibility()->forInstance($instance)->general;

    expect($reason?->code)->toBe(HibernationBlocker::OtherServer)
        ->and($reason?->text)->toBe('web runs on fra-2, but its requests arrive at fra-1. Hibernation needs both on the same server.');
});

test('several_edges: its domains are served by two servers', function (): void {
    $world = Hibernation::world();
    [$edge] = Projects::server($world->team, [ServerRole::Edge], ip: '203.0.113.9');
    Hibernation::supports($edge);

    $reason = eligibility()->forInstance(Hibernation::instance($world))->general;

    expect($reason?->code)->toBe(HibernationBlocker::SeveralEdges)
        ->and($reason?->text)->toBe('web’s domains are served by 2 servers. Hibernation works when one server serves them.');
});

test('private_consumers: a canvas connection to it', function (): void {
    $world = Hibernation::world();
    $api = Projects::image($world->project, 'api');
    resolve(CreateConnection::class)->handle($api, $world->web, ConnectionMode::Private, ConnectionStyle::Url, null, AuditActor::system());
    $world->deploy();

    $reason = eligibility()->forInstance(Hibernation::instance($world))->general;

    expect($reason?->code)->toBe(HibernationBlocker::PrivateConsumers)
        ->and($reason?->text)->toStartWith('api connects to web over the private network')
        ->and($reason?->text)->toEndWith('That traffic doesn’t pass the domain, so it couldn’t wake web.');
});

test('private_consumers: a reference to its private URL', function (): void {
    $world = Hibernation::world();
    $api = Projects::image($world->project, 'api');
    $world->variable('WEB_URL', '${{web.PRIVATE_URL}}', service: $api);
    $world->deploy();

    $reason = eligibility()->forInstance(Hibernation::instance($world))->general;

    expect($reason?->code)->toBe(HibernationBlocker::PrivateConsumers)
        ->and($reason?->text)->toBe('api connects to web over the private network (WEB_URL). That traffic doesn’t pass the domain, so it couldn’t wake web.');
});

test('a reference to its public URL is not a private consumer', function (): void {
    $world = Hibernation::world();
    $api = Projects::image($world->project, 'api');
    $world->variable('WEB_URL', '${{web.PUBLIC_URL}}', service: $api);
    $world->deploy();

    expect(eligibility()->forInstance(Hibernation::instance($world))->general)->toBeNull();
});

test('slow_start: requests wait up to 5 s fine, 20 s with a note, beyond is blocked', function (int $ms, bool $available, ?string $note, ?string $reason): void {
    $world = Hibernation::world();
    $instance = Hibernation::instance($world);
    startSamples($instance->id, [$ms]);

    $check = eligibility()->forInstance($instance);
    $hold = collect($check->modes)->firstWhere('mode', HibernationMode::Hold);

    expect($hold->available)->toBe($available)
        ->and($hold->note)->toBe($note)
        ->and($hold->reason)->toBe($reason)
        ->and($check->startMs)->toBe($ms)
        ->and($check->blocker(HibernationMode::Hold)?->code)->toBe($available ? null : HibernationBlocker::SlowStart);
})->with([
    'fine' => [5000, true, null, null],
    'note' => [5001, true, 'Visitors wait about 5 s for the first page after hibernation. The wake screen tells them what’s happening.', null],
    'note at 20 s' => [20000, true, 'Visitors wait about 20 s for the first page after hibernation. The wake screen tells them what’s happening.', null],
    'blocked' => [34000, false, null, 'web took 34 s to pass its health check after a recent start. Requests can wait 30 s at most. Use the wake screen, or make it start faster.'],
]);

test('slow_start: the wake screen is fine up to 20 s, notes up to 90 s, beyond is blocked', function (int $ms, bool $available, ?string $note): void {
    $world = Hibernation::world();
    $instance = Hibernation::instance($world);
    startSamples($instance->id, [$ms]);

    $screen = collect(eligibility()->forInstance($instance)->modes)->firstWhere('mode', HibernationMode::WakeScreen);

    expect($screen->available)->toBe($available)->and($screen->note)->toBe($note);
})->with([
    'fine' => [20000, true, null],
    'note' => [40000, true, 'Visitors see the wake screen for about 40 s.'],
    'note at 90 s' => [90000, true, 'Visitors see the wake screen for about 90 s.'],
    'blocked' => [90001, false, null],
]);

test('the slowest of the last five starts counts; older ones do not', function (): void {
    $world = Hibernation::world();
    $instance = Hibernation::instance($world);
    startSamples($instance->id, [60000, 400, 900, 2500, 700, 600]);

    expect(eligibility()->forInstance($instance)->startMs)->toBe(2500);
});

test('scheduler: blocks until confirmed, and asks again for a new library', function (): void {
    $world = Hibernation::world();
    $instance = Hibernation::instance($world);
    Hibernation::schedulers($instance, [['library' => 'node-cron', 'source' => 'package.json']]);

    $check = eligibility()->forInstance($instance->refresh());

    expect($check->scheduler?->acknowledged)->toBeFalse()
        ->and($check->scheduler?->text)->toBe('web runs scheduled jobs in its own process (node-cron in package.json). They don’t run while it hibernates.')
        ->and($check->blocker(HibernationMode::WakeScreen)?->code)->toBe(HibernationBlocker::Scheduler);

    $instance->forceFill(['hibernation_scheduler_ack_at' => now(), 'hibernation_scheduler_ack' => ['node-cron']])->save();
    expect(eligibility()->forInstance($instance->refresh())->allows(HibernationMode::WakeScreen))->toBeTrue();

    Hibernation::schedulers($instance, [['library' => 'node-cron', 'source' => 'package.json'], ['library' => 'agenda', 'source' => 'package.json']]);
    $check = eligibility()->forInstance($instance->refresh());

    expect($check->scheduler?->acknowledged)->toBeFalse()
        ->and($check->blocker(HibernationMode::WakeScreen)?->code)->toBe(HibernationBlocker::Scheduler);
});

test('warnings: long-lived connections and an image volume never block', function (): void {
    $world = Hibernation::world();
    $instance = Hibernation::instance($world);
    DB::table('request_metric_samples')->insert([
        'server_id' => $world->server->id, 'route_id' => 'rt_'.str_repeat('A', 26), 'resolution' => 10, 'at' => now()->subDay()->startOfHour(),
        'service_instance_id' => $instance->id, 'project_id' => $world->project->id,
        'requests' => 40, 'status_2xx' => 5, 'status_3xx' => 1,
    ]);
    Volume::query()->create(['team_id' => $world->team->id, 'service_instance_id' => $instance->id, 'mount_path' => '/uploads']);

    $check = eligibility()->forInstance($instance);

    expect($check->warnings)->toBe([
        'web had 34 long-lived connections (WebSockets or event streams) in the last 7 days. An open connection keeps web awake, and connections close when it hibernates.',
        'web keeps its files in a volume. They stay while it hibernates.',
    ])->and($check->general)->toBeNull();
});
