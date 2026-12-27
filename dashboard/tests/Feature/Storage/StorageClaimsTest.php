<?php

declare(strict_types=1);

use App\Actions\Servers\RenderNodeState;
use App\Actions\Servers\RevokeServer;
use App\Data\Audit\AuditActor;
use App\Data\Protocol\V1\Report;
use App\Enums\DaemonFeature;
use App\Enums\ServerRole;
use App\Enums\WorkloadFailureCode;
use App\Models\Placement;
use App\Models\Server;
use App\Models\Storage\StorageServer;
use App\Models\Volume;
use App\Services\Alerts\Conditions\StorageConflict;
use App\Services\Storage\DeclaredStorages;
use App\Services\Storage\StorageClaims;
use App\Services\Storage\VolumePlaces;
use Carbon\CarbonImmutable;
use Tests\Support\Projects;
use Tests\Support\ProtocolSchemas;
use Tests\Support\Storages;
use Tests\Support\VolumeServices;

/*
| Claims on network storage (D170, contract-2 §1): each server writes which
| volumes it uses, and nothing starts on data another server still claims.
| Only volumes on a shared storage have one, for servers that know claims.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    [$this->team, $this->server, , $this->files] = VolumeServices::runningApp();
    Storages::enable($this->server);
    $this->server->forceFill(['name' => 'hel-1'])->save();
    [$this->other] = Projects::server($this->team, [ServerRole::Runtime], ip: '203.0.113.8');
    Storages::enable($this->other);
    $this->other->forceFill(['name' => 'fsn-2'])->save();
    $this->volume = Volume::query()->where('service_instance_id', $this->files->id)->sole();
    $this->nas = Storages::ready($this->server, 'nas', attributes: ['kind' => 'mount', 'filesystem' => 'nfs4', 'uuid' => null, 'sharing' => 'shared', 'owner_server_id' => null]);
    Storages::seen($this->nas, $this->other);
    StorageServer::query()->where('storage_id', $this->nas->id)->update(['mount_point' => '/mnt/nas']);
    $this->volume->forceFill(['storage_id' => $this->nas->id, 'docker_name' => Volume::freshDockerName()])->save();
});

/** @param list<array{string, int}> $claims server and epoch */
function reportClaims(array $claims, ?string $name = null): void
{
    Storages::report(test()->server, ['storages' => [[
        'id' => test()->nas->public_id, 'state' => 'ready', 'since' => '2026-12-01T10:00:00Z', 'inUse' => true, 'totalMb' => 1_000_000, 'freeMb' => 900_000,
        'claims' => array_map(fn (array $claim): array => ['name' => $name ?? test()->volume->refresh()->dockerName(), 'server' => $claim[0], 'mode' => 'exclusive', 'epoch' => $claim[1]], $claims),
    ]]]);
}

/** @return array<string, mixed> */
function rendered(Server $server): array
{
    resolve(RenderNodeState::class)->handle($server->refresh());
    expect($server->refresh()->render_error)->toBeNull();

    return Projects::nodeState($server);
}

it('claims every volume on a shared storage, and only there', function (): void {
    $document = rendered($this->server);
    expect($document['volumes'][0]['claim'])->toBe(['mode' => 'exclusive', 'epoch' => 1])
        ->and(ProtocolSchemas::errors('node-state', Projects::latestDocument($this->server)))->toBe([]);

    $this->nas->forceFill(['sharing' => 'one_server'])->save();
    expect(rendered($this->server)['volumes'][0])->not->toHaveKey('claim');
});

it('sends nothing new to servers that don’t know claims', function (): void {
    $this->server->refresh()->forceFill(['daemon_features' => array_values(array_diff($this->server->daemon_features ?? [], [DaemonFeature::StorageClaims->value]))])->save();
    $document = rendered($this->server);
    expect($document['volumes'][0])->not->toHaveKey('claim')->and($document)->not->toHaveKey('goneServers');
});

it('raises the epoch on every move to another server, back included', function (): void {
    VolumePlaces::point($this->volume, $this->other->id, $this->nas->id);
    expect($this->volume->refresh()->claim_epoch)->toBe(2);
    VolumePlaces::back($this->volume, $this->server->id, $this->nas->id, Volume::freshDockerName());
    expect($this->volume->refresh()->claim_epoch)->toBe(3);
    $this->volume->forceFill(['size_bytes' => 5])->save();
    expect($this->volume->refresh()->claim_epoch)->toBe(3);
});

it('names a removed server that used the storage, so its claims don’t block anyone', function (): void {
    [$unrelated] = Projects::server($this->team, [ServerRole::Runtime], ip: '203.0.113.9');
    resolve(RevokeServer::class)->handle($unrelated, AuditActor::system());
    expect(rendered($this->server))->not->toHaveKey('goneServers');
    resolve(RevokeServer::class)->handle($this->other, AuditActor::system());
    expect(rendered($this->server)['goneServers'])->toBe([$this->other->public_id]);
});

it('keeps the desired state of a server that lost its claims', function (): void {
    reportClaims([[$this->server->public_id, 1]]);
    expect(resolve(DeclaredStorages::class)->blocked($this->server->refresh()))->toBeNull();
    $this->server->forceFill(['daemon_features' => array_values(array_diff($this->server->daemon_features ?? [], [DaemonFeature::StorageClaims->value]))])->save();
    // An older launchroomd reports no claims: what it wrote stays known.
    Storages::report($this->server, ['storages' => [['id' => $this->nas->public_id, 'state' => 'ready', 'since' => '2026-12-01T10:00:00Z', 'inUse' => true]]]);
    expect(resolve(DeclaredStorages::class)->blocked($this->server->refresh()))->toContain('older launchroom version');
});

it('says which server a service waits for, by its name', function (?string $id, string $says): void {
    $workload = Placement::query()->where('service_instance_id', $this->files->id)->sole()->workload_id;
    $id = $id === 'other' ? $this->other->public_id : $id;
    $failure = ['code' => 'storage_claimed', 'message' => "waiting: another server still uses this data ({$this->other->public_id})", 'at' => '2026-12-26T12:00:40Z'];
    // The event comes first and never names the server.
    Projects::report($this->server, phases: [$workload => 'pending'], fields: [$workload => ['failure' => $failure]]);
    Projects::report($this->server, phases: [$workload => 'pending'], fields: [$workload => ['failure' => [...$failure, ...($id === null ? [] : ['claimedBy' => $id])]]]);
    $placement = Placement::query()->where('workload_id', $workload)->sole();
    expect($placement->last_exit?->failure)->toBe(WorkloadFailureCode::StorageClaimed)
        ->and($placement->last_exit?->message)->toBe($says);
})->with([
    ['other', 'Waiting: fsn-2 still uses this data.'],
    ['srv_01J9Z8X7W6V5T4S3R2Q1P0N9MQ', 'Waiting: another server still uses this data.'],
    [null, 'Waiting: this data can’t be used on this server yet.'],
]);

it('finds data two servers claim, and leaves one that lets go alone', function (): void {
    reportClaims([[$this->server->public_id, 1]]);
    expect(StorageClaims::conflicts())->toBe([])->and(resolve(StorageConflict::class)->failing([], [], CarbonImmutable::now()))->toBe([]);

    // An older epoch is a server that lets go: the service waits, nothing is wrong.
    $this->volume->forceFill(['claim_epoch' => 3])->save();
    reportClaims([[$this->server->public_id, 3], [$this->other->public_id, 2]]);
    expect(StorageClaims::conflicts())->toBe([]);

    reportClaims([[$this->server->public_id, 3], [$this->other->public_id, 3]]);
    expect(StorageClaims::conflicts())->toBe([$this->nas->id => ['hel-1', 'fsn-2']]);
    $signals = resolve(StorageConflict::class)->failing([], [], CarbonImmutable::now());
    expect(array_values($signals)[0]()->title)->toBe('Two servers use the same data on nas');

    // Data of a volume this server doesn't own says nothing about it.
    reportClaims([[$this->other->public_id, 9]], Volume::freshDockerName());
    expect(StorageClaims::conflicts())->toBe([]);
});

it('reads the report with claims', function (): void {
    $fixture = json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/report.claims.json'), true, 32, JSON_THROW_ON_ERROR);
    $claims = Report::validateAndCreate($fixture)->storage->storages[0]->claims ?? [];
    expect($claims)->toHaveCount(3)->and($claims[1]->epoch)->toBe(3);
    reportClaims([[$this->server->public_id, 1], [$this->other->public_id, 1]]);
    expect(StorageServer::query()->where('server_id', $this->server->id)->where('storage_id', $this->nas->id)->sole()->claims?->items())->toHaveCount(2);
});

it('takes a missing claim as given back only while the storage can be read', function (): void {
    $row = fn (): int => count(StorageServer::query()->where('server_id', $this->server->id)->where('storage_id', $this->nas->id)->sole()->claims?->items() ?? []);
    $report = fn (string $state, array $extra = []) => Storages::report($this->server, ['storages' => [['id' => $this->nas->public_id, 'state' => $state, 'since' => '2026-12-01T10:00:00Z', 'inUse' => true, ...$extra]]]);
    reportClaims([[$this->server->public_id, 1], [$this->other->public_id, 1]]);
    $report('missing', ['claims' => []]);
    expect($row())->toBe(2);
    $report('ready');
    expect($row())->toBe(0);
});
