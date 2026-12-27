<?php

declare(strict_types=1);

use App\Data\Protocol\V1\ServerTestDisk;
use App\Data\Storage\StoragePlanItem;
use App\Data\Storage\StoragePlanItemData;
use App\Data\Storage\StoragePlanRequest;
use App\Data\Storage\StorageSpeedData;
use App\Enums\DaemonFeature;
use App\Enums\Storage\StorageItemKind;
use App\Enums\Storage\StoragePlanPurpose;
use App\Enums\Storage\StoragePlanRefusal;
use App\Enums\Storage\StoragePlanWarning;
use App\Enums\Storage\StorageSizeSource;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Services\Storage\StoragePlanner;
use Tests\Support\Projects;
use Tests\Support\Storages;

/*
| Where data goes and whether it fits (D170, contract §10).
*/

beforeEach(function (): void {
    Projects::useTestKek();
    $this->team = Team::factory()->create();
    // 100 GB free of 200 GB.
    [$this->server] = Storages::server($this->team, 200_000, 100_000);
    $this->plan = fn (StoragePlanItem $item, StoragePlanPurpose $purpose = StoragePlanPurpose::Move): StoragePlanItemData => resolve(StoragePlanner::class)->plan(new StoragePlanRequest($this->server->refresh(), $purpose, [$item]))->items[0];
});

function storageGb(int $gb): int
{
    return $gb * 1024 ** 3;
}

function storageSpeed(int $iops, float $fsync): StorageSpeedData
{
    return new StorageSpeedData('srv_x', ServerTestDisk::from(['writeMbps' => 400, 'readMbps' => 400, 'randomReadIops' => $iops, 'randomWriteIops' => $iops, 'fsyncP99Ms' => $fsync]));
}

it('suggests the fastest place for a database and the roomiest for files', function (): void {
    $fast = Storages::ready($this->server, 'fast', 300_000, 200_000, ['speed' => storageSpeed(60_000, 0.5)]);
    $big = Storages::ready($this->server, 'big', 4_000_000, 3_900_000);
    $item = static fn (StorageItemKind $kind): StoragePlanItem => new StoragePlanItem('v', 'data', $kind, storageGb(10), StorageSizeSource::Live);

    expect(($this->plan)($item(StorageItemKind::Database))->suggested)->toBe($fast->public_id)
        ->and(($this->plan)($item(StorageItemKind::Files))->suggested)->toBe($big->public_id)
        ->and(($this->plan)($item(StorageItemKind::Bucket))->suggested)->toBe($big->public_id);
});

it('doesn’t hold a missing speed test against a disk, and recommends only what was measured', function (): void {
    $targets = function (StorageItemKind $kind, ?string $current = null): array {
        $out = [];

        foreach (resolve(StoragePlanner::class)->targets(new StoragePlanRequest($this->server->refresh(), StoragePlanPurpose::Move, [new StoragePlanItem('v', 'data', $kind, storageGb(1), StorageSizeSource::Live, current: $current)])) as $target) {
            $out[$target->place->key] = [$target->suggested, $target->recommended];
        }

        return $out;
    };

    $disk = Storages::ready($this->server, 'disk', 300_000, 150_000);
    expect($targets(StorageItemKind::Database)[$disk->public_id])->toBe([true, false])
        // It lives on the untested one: the built-in disk is the only other place, but nothing speaks for it.
        ->and($targets(StorageItemKind::Database, $disk->public_id)['own'])->toBe([true, false])
        ->and($targets(StorageItemKind::Files, $disk->public_id)['own'])->toBe([true, false])
        ->and($targets(StorageItemKind::Files, 'own')[$disk->public_id])->toBe([true, true]);

    $faster = Storages::ready($this->server, 'faster', 300_000, 120_000, ['speed' => storageSpeed(60_000, 0.5)]);
    $slow = Storages::ready($this->server, 'slow', 300_000, 150_000, ['speed' => storageSpeed(200, 90)]);
    expect($targets(StorageItemKind::Database, $slow->public_id)[$faster->public_id])->toBe([true, true]);
});

it('suggests where it was before', function (): void {
    $small = Storages::ready($this->server, 'small', 100_000, 50_000);
    Storages::ready($this->server, 'big', 4_000_000, 3_900_000);

    expect(($this->plan)(new StoragePlanItem('v', 'data', StorageItemKind::Files, storageGb(1), StorageSizeSource::Live, usedBefore: $small->public_id))->suggested)->toBe($small->public_id);
});

it('refuses with a reason in words', function (StoragePlanRefusal $refusal, Closure $setup): void {
    [$chosen, $extra] = $setup->call($this);
    $item = ($this->plan)(new StoragePlanItem(...['key' => 'v', 'name' => 'data', 'kind' => StorageItemKind::Database, 'bytes' => storageGb(10), 'source' => StorageSizeSource::Live, 'chosen' => $chosen, ...$extra]));

    expect($item->refusal)->toBe($refusal)->and($item->refusalText)->not->toBeEmpty();
})->with([
    'no space' => [StoragePlanRefusal::NoSpace, fn (): array => [Storages::ready($this->server, 'd', 20_000, 5_000)->public_id, []]],
    'missing' => [StoragePlanRefusal::StorageMissing, function (): array {
        $storage = Storages::ready($this->server);
        Storages::seen($storage, $this->server, 'missing');

        return [$storage->public_id, []];
    }],
    'another server’s' => [StoragePlanRefusal::WrongServer, function (): array {
        [$other] = Storages::server($this->team);

        return [Storages::ready($other)->public_id, []];
    }],
    'on two servers' => [StoragePlanRefusal::Conflict, function (): array {
        $storage = Storages::ready($this->server);
        [$other] = Storages::server($this->team);
        Storages::report($other, ['found' => [Storages::blank(['uuid' => $storage->uuid, 'filesystem' => 'ext4', 'marker' => ['version' => 1, 'storage' => $storage->public_id, 'installation' => InstanceSettings::instanceId()]])]]);

        return [$storage->public_id, []];
    }],
    'unsupported server' => [StoragePlanRefusal::UnsupportedServer, function (): array {
        $storage = Storages::ready($this->server);
        $this->server->forceFill(['daemon_features' => array_values(array_diff($this->server->daemon_features, [DaemonFeature::Storage->value]))])->save();

        return [$storage->public_id, []];
    }],
    'same place' => [StoragePlanRefusal::SameStorage, fn (): array => ['own', ['current' => 'own']]],
    'a share that can’t hold a database' => [StoragePlanRefusal::Unsuitable, fn (): array => [Storages::ready($this->server, 'd', attributes: ['kind' => 'mount', 'filesystem' => 'fuse.sshfs', 'uuid' => null, 'source' => 'host:/data'])->public_id, []]],
    'unknown size' => [StoragePlanRefusal::SizeUnknown, fn (): array => [Storages::ready($this->server)->public_id, ['bytes' => null, 'source' => StorageSizeSource::Unknown]]],
]);

it('warns', function (StoragePlanWarning $warning, Closure $setup, bool $confirm): void {
    [$chosen, $extra, $purpose] = [...$setup->call($this), StoragePlanPurpose::Move];
    $request = new StoragePlanRequest($this->server->refresh(), $purpose, [new StoragePlanItem(...['key' => 'v', 'name' => 'data', 'kind' => StorageItemKind::Database, 'bytes' => storageGb(10), 'source' => StorageSizeSource::Live, 'chosen' => $chosen, ...$extra])]);
    $plan = resolve(StoragePlanner::class)->plan($request);

    expect($plan->ok)->toBeTrue()->and($plan->items[0]->warnings)->toContain($warning)->and($plan->needsConfirmation)->toBe($confirm);
})->with([
    'slow' => [StoragePlanWarning::Slow, fn (): array => [Storages::ready($this->server, 'd', attributes: ['speed' => storageSpeed(100, 60)])->public_id, []], false],
    'untested' => [StoragePlanWarning::UnknownSpeed, fn (): array => [Storages::ready($this->server)->public_id, []], false],
    'network' => [StoragePlanWarning::NetworkDatabase, fn (): array => [Storages::ready($this->server, 'd', attributes: ['kind' => 'mount', 'filesystem' => 'nfs4', 'uuid' => null, 'source' => 'nas:/data', 'sharing' => 'shared', 'owner_server_id' => null])->public_id, []], false],
    'tight' => [StoragePlanWarning::Tight, fn (): array => [Storages::ready($this->server, 'd', 200_000, 20_000)->public_id, []], false],
    'an estimate' => [StoragePlanWarning::Estimate, fn (): array => [Storages::ready($this->server)->public_id, ['source' => StorageSizeSource::Snapshot]], false],
    'the estimate is too big' => [StoragePlanWarning::EstimateTooBig, fn (): array => [Storages::ready($this->server, 'd', 200_000, 20_000)->public_id, ['bytes' => storageGb(30), 'atLeastBytes' => storageGb(10), 'source' => StorageSizeSource::Snapshot]], true],
    'fits after emptying' => [StoragePlanWarning::FitsAfterEmptying, function (): array {
        $storage = Storages::ready($this->server, 'd', 200_000, 5_000)->public_id;

        return [$storage, ['replacesBytes' => storageGb(20), 'usedBefore' => $storage]];
    }, true],
    'unknown size for something new' => [StoragePlanWarning::SizeUnknown, fn (): array => [Storages::ready($this->server)->public_id, ['bytes' => null, 'source' => StorageSizeSource::Unknown], StoragePlanPurpose::RestoreAsNew], false],
]);

it('adds up what goes to the same place', function (): void {
    $storage = Storages::ready($this->server, 'd', 200_000, 30_000);
    $item = static fn (string $key): StoragePlanItem => new StoragePlanItem($key, $key, StorageItemKind::Files, storageGb(15), StorageSizeSource::Live, chosen: $storage->public_id);
    $plan = resolve(StoragePlanner::class)->plan(new StoragePlanRequest($this->server->refresh(), StoragePlanPurpose::Import, [$item('a'), $item('b')]));

    expect($plan->items[0]->refusal)->toBeNull()->and($plan->items[1]->refusal)->toBe(StoragePlanRefusal::NoSpace);
});
