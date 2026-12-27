<?php

declare(strict_types=1);

use App\Data\Protocol\V1\NodeState;
use App\Data\Protocol\V1\Report;
use App\Data\Protocol\V1\StorageSpec;
use App\Data\Protocol\V1\SystemContainer;
use App\Data\Protocol\V1\SystemSpec;
use App\Data\Protocol\V1\TailscaleSpec;
use App\Data\Protocol\V1\TaskCompletion;
use App\Data\Protocol\V1\TaskHeartbeat;
use App\Data\Protocol\V1\VolumeDeletion;
use App\Data\Protocol\V1\VolumeSpec;
use App\Enums\FeatureDowngrade;
use App\Enums\NodeStateField;
use App\Enums\Storage\StorageBlock;
use App\Enums\Storage\StorageSetupRefusal;
use App\Enums\Storage\StorageState;
use App\Enums\Storage\StorageUnavailable;
use App\Enums\Storage\VolumeCopyRefusal;
use App\Enums\WorkloadFailureCode;
use App\Models\Server;
use App\Services\NodeStates\FeatureGate;
use App\Services\NodeStates\NodeStateValidator;
use App\Support\Protocol\StorageMounts;
use Carbon\CarbonImmutable;
use Tests\Support\ProtocolSchemas;

/*
| Storage (D170): the Go fixtures survive the PHP mirror, and a volume
| without a storage is written exactly as before.
*/

function storageFixture(string $name): string
{
    return (string) file_get_contents(ProtocolSchemas::root()."/fixtures/v1/{$name}.json");
}

function storageNodeState(): NodeState
{
    $wire = json_decode(storageFixture('node-state.storages'), false);
    $off = new SystemContainer(false);
    $base = new NodeState('srv_01J9Z8X7W6V5T4S3R2Q1P0N9MK', 1, CarbonImmutable::now(), new SystemSpec($off, $off, new TailscaleSpec(false)));
    $base->storages = array_map(StorageSpec::fromProtocol(...), $wire->storages);
    $base->volumes = array_map(VolumeSpec::fromProtocol(...), $wire->volumes);
    $base->deleteVolumes = array_map(static fn (object $d): VolumeDeletion => new VolumeDeletion($d->id, $d->name, $d->service, $d->environment, CarbonImmutable::parse($d->requestedAt), $d->storage ?? null, $d->copy ?? false), $wire->deleteVolumes);

    return $base;
}

test('storages, volumes on them and old copies round-trip and pass the validator', function (): void {
    $fixture = storageFixture('node-state.storages');
    $document = json_decode($fixture, true);
    $state = storageNodeState();

    expect(array_map(static fn (StorageSpec $s): array => $s->toProtocol(), $state->storages))->toEqual($document['storages'])
        ->and(array_map(static fn (VolumeSpec $v): array => $v->toProtocol(), $state->volumes))->toEqual($document['volumes'])
        ->and(array_map(static fn (VolumeDeletion $d): array => $d->toProtocol(), $state->deleteVolumes))->toEqual($document['deleteVolumes'])
        ->and(resolve(NodeStateValidator::class)->problems($fixture))->toBe([]);
});

test('a volume without a storage is written exactly as before', function (): void {
    expect(json_encode(new VolumeSpec('vol_a', 'lr-v_a')->toProtocol()))->toBe('{"id":"vol_a","name":"lr-v_a"}')
        ->and(json_encode(new VolumeSpec('vol_a', 'lr-v_a', 'svc_a')->toProtocol()))->toBe('{"id":"vol_a","name":"lr-v_a","service":"svc_a"}');
});

test('nothing on a storage is deleted by a server without the feature', function (): void {
    $state = FeatureGate::downgrade(storageNodeState(), new Server);

    // The renderer leaves volumes on a storage out itself, with their workloads.
    expect($state->deleteVolumes)->toBe([])
        ->and($state->storages)->toBe([])
        ->and(NodeStateField::VolumeStorage->downgrade())->toBe(FeatureDowngrade::RenderWithout);
});

test('a report\'s storages, disks and waiting services are read', function (): void {
    $report = Report::validateAndCreate(json_decode(storageFixture('report.storage'), true));
    $unavailable = Report::validateAndCreate(json_decode(storageFixture('report.storage-unavailable'), true));

    expect($report->storage->storages[0]->state)->toBe(StorageState::Missing)
        ->and($report->storage->storages[0]->folders[0]->sizeMb)->toBe(10300)
        ->and($report->storage->storages[1]->marker?->volumes[0]->name)->toBe('lr-v_c4d5e6f708192a3b')
        ->and($report->storage->found[1]->source)->toBe('192.168.1.20:/vol2')
        ->and($report->storage->found[2]->blocked)->toBe(StorageBlock::Temporary)
        ->and($report->workloads[0]->failure->code)->toBe(WorkloadFailureCode::StorageMissing)
        ->and($unavailable->storage->unavailable)->toBe(StorageUnavailable::DockerVersion);
});

test('storage task results and copy progress are read', function (): void {
    $read = static fn (string $name): TaskCompletion => TaskCompletion::validateAndCreate(json_decode(storageFixture($name), true));

    expect($read('task-completion.storage-setup')->results->storageSetup?->totalMb)->toBe(100214)
        ->and($read('task-completion.storage-setup-refused')->results->storageSetup?->refusal)->toBe(StorageSetupRefusal::NotBlank)
        ->and($read('task-completion.volume-copy')->results->volumeCopy?->verified)->toBeTrue()
        ->and($read('task-completion.volume-copy-refused')->results->volumeCopy?->refusal)->toBe(VolumeCopyRefusal::NoSpace)
        ->and(TaskHeartbeat::validateAndCreate(json_decode(storageFixture('task-heartbeat.volume-copy'), true))->copy->doneBytes)->toBe(2147483648);
});

test('mount points are refused like launchroomd refuses them', function (string $path, bool $allowed): void {
    expect(StorageMounts::allowed($path))->toBe($allowed);
})->with([
    ['/mnt/ssd', true], ['/data', true], ['/variety', true], ['/homes', true],
    ['', false], ['/', false], ['mnt', false], ['/mnt/', false], ['/mnt/../etc', false], ['/mnt/a b', false], ['/mnt/a,exec', false], ["/mnt/a\n", false],
    ['/var', false], ['/var/lib/docker', false], ['/home/me', false], ['/dev/shm', false], ['/'.str_repeat('a', 255), false],
]);
