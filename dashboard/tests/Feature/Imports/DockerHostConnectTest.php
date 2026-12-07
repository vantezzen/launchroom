<?php

declare(strict_types=1);

use App\Data\Servers\ServerRuntimeData;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Servers\DockerMode;
use App\Enums\TeamRole;
use App\Models\DaemonTask;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Models\Server;
use App\Models\Team;
use App\Services\Imports\ImportVault;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Projects;

/*
| D143, docs/25 §2.6: "A Docker host" reads one of the team's own servers,
| only while the server's own switch allows it. The source keeps the
| server's id, never a credential; the run starts discovering at once.
*/

beforeEach(function (): void {
    Projects::useTestKek();
});

/**
 * @return array{Team, Server}
 */
function connectableHost(bool $allowed = true): array
{
    $team = Team::factory()->create();
    [$server] = Projects::server($team);
    $server->forceFill([
        'daemon_features' => $allowed ? [DaemonFeature::HostInspection->value] : [],
        'runtime' => new ServerRuntimeData(DockerMode::Rootful, true, [], now()->toIso8601String(), hostInspectionUntil: $allowed ? now()->addDays(3)->toIso8601String() : null),
    ])->save();

    return [$team, $server->refresh()];
}

test('an owner starts reading an allowed server', function (): void {
    [$team, $server] = connectableHost();
    $owner = memberOf($team, TeamRole::Owner);

    $this->actingAs($owner)->post(route('imports.docker-hosts.store'), ['server' => $server->public_id])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $source = ImportSource::query()->sole();
    $run = ImportRun::query()->sole();
    $task = DaemonTask::query()->sole();

    expect($source->kind)->toBe(ImportSourceKind::DockerHost)
        ->and($source->label)->toBe("Docker on {$server->name}")
        ->and($source->keep)->toBeFalse()
        ->and(resolve(ImportVault::class)->connection($source)->token)->toBe($server->public_id)
        ->and($run->status)->toBe(ImportRunStatus::Discovering)
        ->and($run->resume_at?->isFuture())->toBeTrue()
        ->and($task->type)->toBe(DaemonTaskType::HostInspection)
        ->and($task->server_id)->toBe($server->id);
});

test('a server whose switch is off is an error on the server field', function (): void {
    [$team, $server] = connectableHost(allowed: false);

    $this->actingAs(memberOf($team, TeamRole::Owner))->post(route('imports.docker-hosts.store'), ['server' => $server->public_id])
        ->assertSessionHasErrors('server');

    expect(ImportSource::query()->count())->toBe(0)
        ->and(DaemonTask::query()->count())->toBe(0);
});

test('another team’s server is never read', function (): void {
    [$team] = connectableHost();
    [, $foreign] = connectableHost();

    $this->actingAs(memberOf($team, TeamRole::Owner))->post(route('imports.docker-hosts.store'), ['server' => $foreign->public_id])
        ->assertSessionHasErrors(['server' => 'Pick one of the team’s servers.']);

    expect(DaemonTask::query()->count())->toBe(0);
});

test('members who can’t import can’t read a server', function (): void {
    [$team, $server] = connectableHost();

    $this->actingAs(memberOf($team, TeamRole::Viewer))->post(route('imports.docker-hosts.store'), ['server' => $server->public_id])
        ->assertForbidden();

    expect(DaemonTask::query()->count())->toBe(0);
});

test('the Docker host step lists the team’s servers with their switch and command', function (): void {
    [$team, $server] = connectableHost(allowed: false);
    $server->forceFill(['is_control_plane' => true])->save();

    $this->actingAs(memberOf($team, TeamRole::Owner))->get(route('imports.create', ['source' => 'docker_host']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
            ->component('imports/new')
            ->where('dockerHosts.0.id', $server->public_id)
            ->where('dockerHosts.0.allowedUntil', null)
            ->where('dockerHosts.0.command', 'sudo ./launchroom host-inspection on'));
});
