<?php

declare(strict_types=1);

use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceUnsupported;
use App\Data\Imports\SourceVariable;
use App\Data\Protocol\V1\HostInspectionResult;
use App\Data\Protocol\V1\TaskResult;
use App\Data\Servers\ServerRuntimeData;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskStatus;
use App\Enums\DaemonTaskType;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceFailureReason;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\SourceVolumeKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Enums\Servers\DockerMode;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Models\DaemonTask;
use App\Models\Server;
use App\Models\Team;
use App\Services\Imports\Readers\DockerHost\DockerHostReader;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Support\Crypto\PublicKeyFormat;
use App\Support\Imports\DiscoveryResult;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Carbon\CarbonImmutable;
use Tests\Support\Projects;
use Tests\Support\ProtocolSchemas;
use Tests\Support\RecordedSource;

/*
| D143, docs/25 §2.6: a server of the team read as a plain Docker host
| through the host_inspection task. The first read creates the task with a
| key of its own and pauses; once the task succeeded, its sealed values
| open with that key into the inventory. Values never appear in the task
| row in clear.
*/

const DOCKER_HOST_SECRET = 'host-pg-secret-31c9';

const DOCKER_HOST_DB = '5f0c2a9b8e4d3c2b1a0f9e8d7c6b5a4f3e2d1c0b9a8f7e6d5c4b3a2f1e0d9c8b';

const DOCKER_HOST_WEB = '6a1d3b0c9f5e4d3c2b1a0f9e8d7c6b5a4f3e2d1c0b9a8f7e6d5c4b3a2f1e0d9c';

beforeEach(function (): void {
    Projects::useTestKek();
});

/**
 * @return array{Team, Server}
 */
function dockerHostServer(bool $allowed = true): array
{
    $team = Team::factory()->create();
    [$server] = Projects::server($team);
    $server->forceFill([
        'daemon_features' => $allowed ? [DaemonFeature::HostInspection->value] : [],
        'runtime' => new ServerRuntimeData(DockerMode::Rootful, true, [], now()->toIso8601String(), hostInspectionUntil: $allowed ? now()->addDays(7)->toIso8601String() : null),
    ])->save();

    return [$team, $server->refresh()];
}

function dockerHostConnection(Server $server, ?int $teamId = null): SourceConnection
{
    return new SourceConnection(ImportSourceKind::DockerHost, $server->public_id, teamId: $teamId ?? $server->team_id);
}

/**
 * Completes the task like launchroomd would: the fixture result with its
 * values sealed to the task's own key.
 */
function completeHostInspection(DaemonTask $task, ?string $box = null): void
{
    $fixture = json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/task-completion.host-inspection.json'), true);
    $result = $fixture['hostInspection'];
    $key = PublicKeyFormat::parseX25519((string) $task->spec->sealTo);
    $values = [
        DOCKER_HOST_DB => ['env' => ['POSTGRES_DB' => 'shop', 'POSTGRES_USER' => 'shop', 'POSTGRES_PASSWORD' => DOCKER_HOST_SECRET]],
        DOCKER_HOST_WEB => [
            'env' => ['DATABASE_URL' => 'postgresql://shop:'.DOCKER_HOST_SECRET.'@db:5432/shop', 'SESSION_SECRET' => 'sess-'.DOCKER_HOST_SECRET],
            'labels' => ['traefik.http.middlewares.auth.basicauth.users' => 'admin:$apr1$x'],
            'cmd' => ['node', 'server.js', '--port', '3000'],
        ],
    ];
    $result['sealed'] = $box ?? base64_encode(sodium_crypto_box_seal((string) json_encode($values), (string) $key));
    $task->forceFill(['status' => DaemonTaskStatus::Succeeded, 'result' => new TaskResult(hostInspection: HostInspectionResult::validateAndCreate($result))])->save();
}

function dockerHostItem(SourceInventory $inventory, string $name): SourceService|SourceDatabase
{
    foreach ($inventory->projects as $project) {
        foreach ($project->environments as $environment) {
            foreach ([...$environment->services, ...$environment->databases] as $item) {
                if ($item->name === $name) {
                    return $item;
                }
            }
        }
    }

    throw new RuntimeException("{$name} isn't in the inventory");
}

test('the reader is registered for docker hosts', function (): void {
    expect(resolve(SourceReaderRegistry::class)->supports(ImportSourceKind::DockerHost))->toBeTrue();
});

test('the first read creates a pinned host_inspection task with a key of its own and pauses', function (): void {
    [, $server] = dockerHostServer();
    $values = new SealedValues;

    $result = resolve(DockerHostReader::class)->discover(dockerHostConnection($server), $values, RecordedSource::progress());
    $task = DaemonTask::query()->sole();
    $keypair = base64_decode((string) $values->reveal($result->checkpoint?->state['key'] ?? null), true);

    expect($result->isComplete())->toBeFalse()
        ->and($result->checkpoint?->state['task'])->toBe($task->public_id)
        ->and($result->resumeAt?->isFuture())->toBeTrue()
        ->and($task->type)->toBe(DaemonTaskType::HostInspection)
        ->and($task->server_id)->toBe($server->id)
        ->and($task->pinned_to_server)->toBeTrue()
        ->and($task->max_attempts)->toBe(1)
        ->and($task->required_features)->toBe(['hostInspection'])
        ->and($keypair)->toBeString()
        ->and(PublicKeyFormat::formatX25519(sodium_crypto_box_publickey((string) $keypair)))->toBe($task->spec->sealTo);

    // Still running: it pauses again on the same task.
    $again = resolve(DockerHostReader::class)->discover(dockerHostConnection($server), $values, RecordedSource::progress(), $result->checkpoint);

    expect($again->isComplete())->toBeFalse()
        ->and(DaemonTask::query()->count())->toBe(1);
});

test('a finished inspection becomes the inventory, values opened with the task key', function (): void {
    // The exited watchtower stopped less than 30 days before.
    $this->travelTo(CarbonImmutable::parse('2026-10-20T12:00:00Z'));
    [, $server] = dockerHostServer();
    $values = new SealedValues;
    $reader = resolve(DockerHostReader::class);
    $first = $reader->discover(dockerHostConnection($server), $values, RecordedSource::progress());
    $task = DaemonTask::query()->sole();
    completeHostInspection($task);

    $result = $reader->discover(dockerHostConnection($server), $values, RecordedSource::progress(), $first->checkpoint);
    $inventory = $result->inventory;

    expect($result->isComplete())->toBeTrue()
        ->and($inventory)->toBeInstanceOf(SourceInventory::class)
        ->and($inventory?->source)->toBe(ImportSourceKind::DockerHost)
        ->and($inventory?->account)->toBe($server->name)
        ->and(array_map(static fn (SourceProject $project): string => $project->name, $inventory->projects ?? []))->toBe(['shop', 'watchtower']);

    $db = dockerHostItem($inventory, 'shop-db-1');
    $web = dockerHostItem($inventory, 'shop-web-1');
    $tool = dockerHostItem($inventory, 'watchtower');

    expect($db)->toBeInstanceOf(SourceDatabase::class)
        ->and($db->engine)->toBe(SourceDatabaseEngine::Postgres)
        ->and($db->access->public)->toBeFalse()
        ->and($db->access->unlock)->toBe(DataUnlock::DockerHostDump)
        ->and($values->reveal($db->users[0]->password))->toBe(DOCKER_HOST_SECRET)
        ->and($db->hostnames)->toContain('db');

    expect($web)->toBeInstanceOf(SourceService::class)
        ->and($web->kind)->toBe(SourceServiceKind::Image)
        ->and($web->image?->reference)->toBe('ghcr.io/acme/shop:1.4.2')
        ->and($web->start)->toBe('node server.js --port 3000')
        ->and($web->port)->toBe(3000)
        ->and(array_map(static fn (SourceDomain $domain): string => $domain->hostname, $web->domains))->toBe(['shop.example.com'])
        ->and($web->volumes[0]->kind)->toBe(SourceVolumeKind::Bind)
        ->and($web->volumes[0]->name)->toBe('/srv/shop/uploads')
        ->and(array_map(static fn (SourceVariable $variable): string => $variable->key, $web->variables))->toBe(['DATABASE_URL', 'SESSION_SECRET'])
        ->and($values->reveal($web->variables[1]->value))->toBe('sess-'.DOCKER_HOST_SECRET)
        ->and(array_map(static fn (SourceUnsupported $note): UnsupportedFeature => $note->kind, $web->unsupported))->toContain(UnsupportedFeature::BasicAuth);

    expect($tool)->toBeInstanceOf(SourceService::class)
        ->and(array_map(static fn (SourceUnsupported $note): UnsupportedFeature => $note->kind, $tool->unsupported))->toContain(UnsupportedFeature::PlatformService, UnsupportedFeature::DockerSocket);

    // The task row holds ciphertext only.
    expect(json_encode(DaemonTask::query()->sole()->getAttributes()))->not->toContain(DOCKER_HOST_SECRET)
        ->and(json_encode($inventory))->not->toContain(DOCKER_HOST_SECRET);
});

test('a box sealed to another key fails the read', function (): void {
    [, $server] = dockerHostServer();
    $values = new SealedValues;
    $reader = resolve(DockerHostReader::class);
    $first = $reader->discover(dockerHostConnection($server), $values, RecordedSource::progress());
    completeHostInspection(DaemonTask::query()->sole(), base64_encode(sodium_crypto_box_seal('{}', sodium_crypto_box_publickey(sodium_crypto_box_keypair()))));

    $reader->discover(dockerHostConnection($server), $values, RecordedSource::progress(), $first->checkpoint);
})->throws(SourceReaderFailed::class, 'couldn’t be opened');

test('a failed task stops the read with the server’s reason', function (): void {
    [, $server] = dockerHostServer();
    $values = new SealedValues;
    $reader = resolve(DockerHostReader::class);
    $first = $reader->discover(dockerHostConnection($server), $values, RecordedSource::progress());
    DaemonTask::query()->sole()->forceFill(['status' => DaemonTaskStatus::Failed, 'error' => 'reading this server’s other containers isn’t allowed on the server itself (LR_HOST_INSPECTION)'])->save();

    expect(fn (): DiscoveryResult => $reader->discover(dockerHostConnection($server), $values, RecordedSource::progress(), $first->checkpoint))
        ->toThrow(SourceReaderFailed::class, 'isn’t allowed on the server anymore');
});

test('a server whose switch is off is refused before any task', function (): void {
    [, $server] = dockerHostServer(allowed: false);

    try {
        resolve(DockerHostReader::class)->discover(dockerHostConnection($server), new SealedValues, RecordedSource::progress());
        $this->fail('expected a refusal');
    } catch (SourceReaderFailed $e) {
        expect($e->reason)->toBe(SourceFailureReason::ApiDisabled)
            ->and($e->getMessage())->toContain('LR_HOST_INSPECTION=on');
    }

    expect(DaemonTask::query()->count())->toBe(0);
});

test('an expired switch counts as off', function (): void {
    [, $server] = dockerHostServer();
    $server->forceFill(['runtime' => new ServerRuntimeData(DockerMode::Rootful, true, [], now()->toIso8601String(), hostInspectionUntil: now()->subMinute()->toIso8601String())])->save();

    expect(DockerHostReader::allowedUntil($server->refresh()))->toBeNull();
});

test('a server of another team is never read', function (): void {
    [, $server] = dockerHostServer();
    $other = Team::factory()->create();

    resolve(DockerHostReader::class)->discover(dockerHostConnection($server, $other->id), new SealedValues, RecordedSource::progress());
})->throws(SourceReaderFailed::class, 'isn’t one of the team’s servers');

test('containers that stopped long ago and one-off containers are left out', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-07T12:00:00Z'));
    [, $server] = dockerHostServer();
    $values = new SealedValues;
    $reader = resolve(DockerHostReader::class);
    $first = $reader->discover(dockerHostConnection($server), $values, RecordedSource::progress());
    completeHostInspection(DaemonTask::query()->sole());

    $inventory = $reader->discover(dockerHostConnection($server), $values, RecordedSource::progress(), $first->checkpoint)->inventory;

    expect(array_map(static fn (SourceProject $project): string => $project->name, $inventory->projects ?? []))->toBe(['shop'])
        ->and($inventory?->warnings)->toContain('watchtower stopped more than 30 days ago and isn’t imported.');
});
