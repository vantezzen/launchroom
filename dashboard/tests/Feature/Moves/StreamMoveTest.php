<?php

declare(strict_types=1);

use App\Actions\Moves\AdvanceServerMoves;
use App\Actions\Moves\CancelServerMove;
use App\Actions\Transfers\SweepTransfers;
use App\Data\Audit\AuditActor;
use App\Data\Moves\ServerMoveItemData;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskStatus;
use App\Enums\DaemonTaskType;
use App\Enums\Moves\MoveItemStatus;
use App\Enums\ServerRole;
use App\Enums\ServiceKind;
use App\Enums\TeamRole;
use App\Enums\Transfers\ImportRunStatus;
use App\Enums\Transfers\TransferStatus;
use App\Jobs\Moves\AdvanceServerMovesJob;
use App\Models\DaemonTask;
use App\Models\InstanceSettings;
use App\Models\Moves\ServerMoveItem;
use App\Models\Placement;
use App\Models\Storage\VolumeCopy;
use App\Models\Transfers\DataImportRun;
use App\Models\Transfers\DataTransfer;
use App\Models\Volume;
use App\Services\Moves\MovePlanner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Backups;
use Tests\Support\Projects;
use Tests\Support\Storages;
use Tests\Support\Transfers;
use Tests\Support\VolumeServices;

/*
| Copies straight from one server to the other (D170, contract-2 §2): the
| source sends while the target writes, the dashboard keeps what is on its
| way, and nothing starts on the target before both servers named the same
| data and the target read its own back from the disk.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
    $this->path = Transfers::useTempStore();
    [$this->team, $this->old, , $this->files] = VolumeServices::runningApp();
    [$this->new] = Projects::server($this->team, [ServerRole::Runtime], ip: '203.0.113.8');
    Storages::enable($this->old);
    Storages::enable($this->new);
    $this->old->forceFill(['name' => 'old-box'])->save();
    Projects::inMesh($this->old, '100.64.0.1');
    $this->new->forceFill(['name' => 'new-box'])->save();
    Projects::inMesh($this->new, '100.64.0.2');
    InstanceSettings::current()->forceFill(['mesh_enabled_at' => now()])->save();
    $this->owner = memberOf($this->team, TeamRole::Owner);
    $this->volume = Volume::query()->where('service_instance_id', $this->files->id)->sole();
    $this->volume->forceFill(['size_bytes' => 3 * Transfers::CHUNK])->save();
    $this->before = $this->volume->dockerName();
    $this->source = Transfers::daemon($this->old);
    $this->reader = Transfers::daemon($this->new);
    $this->tar = str_repeat('a', Transfers::CHUNK).str_repeat('b', Transfers::CHUNK).str_repeat('c', 4096);
});

function tick(): void
{
    Projects::loadsImages(test()->new);
    resolve(AdvanceServerMoves::class)->handle();
}

/** Starts the move and stops the service: the item is copying once this returns. */
function copying(): ServerMoveItem
{
    test()->actingAs(test()->owner)->post(route('servers.move.store', test()->old), ['target' => test()->new->public_id, 'confirmation' => 'old-box'])->assertSessionHasNoErrors();
    // It runs until its image is there.
    expect(ServerMoveItem::query()->sole()->loadingImage())->toBeTrue();
    tick();
    expect(ServerMoveItem::query()->sole()->status)->toBe(MoveItemStatus::Stopping)
        ->and(DaemonTask::query()->whereIn('type', ['volume_export', 'volume_import'])->count())->toBe(0);

    return stoppedNow();
}

function stoppedNow(): ServerMoveItem
{
    Projects::report(test()->old, phases: Placement::query()->where('service_instance_id', test()->files->id)->where('server_id', test()->old->id)->pluck('workload_id')->mapWithKeys(fn (string $id): array => [$id => 'exited'])->all());
    tick();
    // The target creates its volumes first.
    Projects::report(test()->new);
    tick();

    return ServerMoveItem::query()->sole();
}

function stream(): DataTransfer
{
    return DataTransfer::query()->latest('id')->firstOrFail();
}

function put(int $n, string $body)
{
    return test()->source->send(test()->target, 'PUT', '/daemon/v1/transfers/'.stream()->public_id.'/chunks/'.$n, $body, ['Content-Type' => 'application/octet-stream']);
}

function ack(int $next, int $attempt = 1)
{
    return test()->reader->send(test()->target, 'POST', '/daemon/v1/transfers/'.stream()->public_id.'/ack', ['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TransferAck', 'next' => $next, 'attempt' => $attempt]);
}

/** @return array{DaemonTask, DaemonTask} the import and the export, both leased */
function bothLeased(): array
{
    $import = VolumeServices::lease(test()->new, DaemonTaskType::VolumeImport);
    tick();

    return [$import, VolumeServices::lease(test()->old, DaemonTaskType::VolumeExport)];
}

/** @return array<string, mixed> */
function sent(array $extra = []): array
{
    $tar = test()->tar;

    return ['dataExport' => array_filter(['format' => 'tar', 'sizeBytes' => strlen((string) $tar), 'chunks' => 3, 'sha256' => Transfers::digest($tar), 'files' => 12, 'contentBytes' => 2_000_000, 'durationMs' => 10, ...$extra], static fn (mixed $value): bool => $value !== null)];
}

/** @return array<string, mixed> */
function written(array $extra = []): array
{
    $tar = test()->tar;

    return ['dataImport' => array_filter(['mode' => 'import', 'format' => 'tar', 'sizeBytes' => strlen((string) $tar), 'readBytes' => strlen((string) $tar), 'chunks' => 3, 'sha256' => Transfers::digest($tar), 'files' => 12, 'contentBytes' => 2_000_000, 'empty' => false, 'verified' => true, 'durationMs' => 10, ...$extra], static fn (mixed $value): bool => $value !== null)];
}

function sendAll(): void
{
    foreach (str_split((string) test()->tar, Transfers::CHUNK) as $n => $chunk) {
        put($n, $chunk)->assertNoContent();
    }
}

function settle(): ServerMoveItem
{
    foreach (range(1, 4) as $ignored) {
        Projects::report(test()->new);
        Projects::report(test()->old);
        tick();
    }

    return ServerMoveItem::query()->sole();
}

function expectBack(ServerMoveItem $item): void
{
    $volume = test()->volume->refresh();
    expect($item->status)->toBe(MoveItemStatus::Failed)
        ->and($volume->server_id)->toBe(test()->old->id)->and($volume->dockerName())->toBe(test()->before)
        ->and(File::exists(test()->path.'/'.stream()->public_id))->toBeFalse()
        ->and(DB::table('transfer_chunk_digests')->count())->toBe(0);
}

test('the files go straight to the other server and the service starts there once they were compared', function (): void {
    $item = copying();
    expect($item->status)->toBe(MoveItemStatus::Importing)->and($item->stream)->toBeTrue()
        // The target reads first; the source sends nothing for a server that isn't there.
        ->and(DaemonTask::query()->where('type', 'volume_export')->count())->toBe(0);

    // Both servers know the volume while it is copied.
    expect(array_column(Projects::nodeState($this->old)['volumes'], 'id'))->toContain($this->volume->public_id)
        ->and(array_column(Projects::nodeState($this->new)['volumes'], 'id'))->toContain($this->volume->public_id);

    [$import, $export] = bothLeased();
    $spec = json_decode(json_encode($import->spec, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
    expect($spec['stream'])->toMatchArray(['id' => stream()->public_id, 'chunkBytes' => Transfers::CHUNK, 'expectBytes' => 3 * Transfers::CHUNK])
        ->and($import->max_attempts)->toBe(3)
        ->and(json_decode(json_encode($export->spec, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR)['transfer']['stream'])->toBeTrue();

    ack(0)->assertNoContent();
    $this->reader->send($this, 'GET', '/daemon/v1/transfers/'.stream()->public_id.'/chunks/0')->assertStatus(425)->assertHeader('Retry-After');
    sendAll();
    $this->reader->send($this, 'GET', '/daemon/v1/transfers/'.stream()->public_id.'/chunks/1')->assertOk()->assertContent(str_repeat('b', Transfers::CHUNK));
    ack(1)->assertNoContent();
    expect(ServerMoveItemData::fromItem($item->refresh()->load('serviceInstance.service', 'serviceInstance.environment.project'), true)->copiedBytes)->toBe(Transfers::CHUNK);
    $this->reader->send($this, 'GET', '/daemon/v1/transfers/'.stream()->public_id.'/chunks/0')->assertStatus(410);
    $this->reader->send($this, 'GET', '/daemon/v1/transfers/'.stream()->public_id.'/stream')->assertOk()->assertJson(['state' => 'open', 'next' => 3, 'acked' => 1])->assertJsonMissingPath('chunks');

    VolumeServices::finish($this->old, $export, 'succeeded', sent());
    $this->reader->send($this, 'GET', '/daemon/v1/transfers/'.stream()->public_id.'/stream')->assertOk()->assertJson(['state' => 'complete', 'chunks' => 3, 'sizeBytes' => strlen((string) $this->tar), 'sha256' => Transfers::digest($this->tar)]);
    tick();
    expect(ServerMoveItem::query()->sole()->status)->toBe(MoveItemStatus::Importing);

    VolumeServices::finish($this->new, $import, 'succeeded', written());
    expect(settle()->status)->toBe(MoveItemStatus::Done)
        ->and($this->volume->refresh()->server_id)->toBe($this->new->id)
        ->and(File::exists($this->path.'/'.stream()->public_id))->toBeFalse();
});

test('a copy the target didn’t read back never counts', function (array $result, string $says): void {
    copying();
    [$import, $export] = bothLeased();
    ack(0)->assertNoContent();
    sendAll();
    VolumeServices::finish($this->old, $export, 'succeeded', sent());
    VolumeServices::finish($this->new, $import, 'succeeded', written($result));
    tick();
    $item = settle();
    expectBack($item);
    expect($item->message)->toContain($says)->toContain('old-box');
})->with([
    'not verified' => [['verified' => false], 'couldn’t be confirmed'],
    'other files' => [['files' => 11], 'isn’t what was sent'],
    'other content' => [['contentBytes' => 1_999_999], 'isn’t what was sent'],
    'no files named' => [['files' => null, 'contentBytes' => null], 'isn’t what was sent'],
    'other digest' => [['sha256' => str_repeat('0', 64)], 'isn’t what was sent'],
]);

test('an empty volume moves too', function (): void {
    copying();
    [$import, $export] = bothLeased();
    ack(0)->assertNoContent();
    sendAll();
    // launchroomd leaves out what is zero.
    VolumeServices::finish($this->old, $export, 'succeeded', sent(['files' => null, 'contentBytes' => null]));
    VolumeServices::finish($this->new, $import, 'succeeded', written(['files' => null, 'contentBytes' => null, 'empty' => true]));
    tick();
    expect(settle()->status)->toBe(MoveItemStatus::Done);
});

test('a Bucket whose content types didn’t all arrive goes back', function (): void {
    copying();
    [$import, $export] = bothLeased();
    ack(0)->assertNoContent();
    sendAll();
    $this->files->service->forceFill(['kind' => ServiceKind::Bucket->value])->saveQuietly();
    VolumeServices::finish($this->old, $export, 'succeeded', sent(['fileDetails' => ['files' => 12]]));
    VolumeServices::finish($this->new, $import, 'succeeded', written(['fileDetails' => ['files' => 11, 'skipped' => 1]]));
    $this->files->service->forceFill(['kind' => ServiceKind::Image->value])->saveQuietly();
    tick();
    expectBack(settle());
});

test('each refusal puts the service back and says what to do', function (string $refusal, string $says): void {
    copying();
    [$import] = bothLeased();
    VolumeServices::finish($this->new, $import, 'failed', ['error' => 'raw words', 'streamRefusal' => $refusal]);
    tick();
    $item = settle();
    expectBack($item);
    expect($item->message)->toContain($says)->not->toContain('raw words')
        ->and(VolumeCopy::query()->where('server_id', $this->new->id)->sole()->status->value)->toBe('requested')
        ->and(DaemonTask::query()->where('type', 'volume_export')->sole()->cancel_requested_at)->not->toBeNull();
})->with([
    ['no_space', 'doesn’t fit on new-box'],
    ['target_differs', 'Check the disk of new-box'],
    ['source_in_use', 'still used its data'],
]);

test('a stream that differs starts over, three attempts in all', function (): void {
    copying();

    foreach ([1, 2, 3] as $attempt) {
        $import = VolumeServices::lease($this->new, DaemonTaskType::VolumeImport);
        expect(DataImportRun::query()->count())->toBe($attempt)->and($import->max_attempts)->toBe(4 - $attempt);
        VolumeServices::finish($this->new, $import, 'failed', ['error' => 'differs', 'streamRefusal' => 'stream_differs']);
        tick();
        tick();
    }

    $item = settle();
    expectBack($item);
    expect($item->message)->toContain('after 3 attempts')->and(DataImportRun::query()->count())->toBe(3);
});

test('chunks come in order, never change and wait for the target', function (): void {
    config(['launchroom.transfers.stream_window' => 2]);
    copying();
    bothLeased();
    $a = str_repeat('a', Transfers::CHUNK);
    put(1, $a)->assertStatus(409)->assertJson(['next' => 0]);
    put(0, $a)->assertNoContent();
    put(0, $a)->assertNoContent();
    put(0, str_repeat('x', Transfers::CHUNK))->assertStatus(422);
    $check = fn (int $n, string $sum) => $this->source->send($this, 'PUT', '/daemon/v1/transfers/'.stream()->public_id."/chunks/{$n}?sha256={$sum}", '', ['Content-Type' => 'application/octet-stream']);
    $check(0, hash('sha256', $a))->assertNoContent();
    $check(0, str_repeat('0', 64))->assertStatus(422);
    $check(1, hash('sha256', $a))->assertStatus(409);
    put(1, '')->assertStatus(422);
    put(1, $a)->assertNoContent();
    put(2, $a)->assertStatus(429)->assertHeader('Retry-After');
    ack(3)->assertStatus(409);
    ack(1)->assertNoContent();
    put(2, 'short')->assertNoContent();
    ack(2)->assertNoContent();
    // Only the last chunk is short, so nothing comes after it.
    put(3, $a)->assertStatus(422);
    expect(stream()->refresh()->next_chunk)->toBe(3)->and(stream()->size_bytes)->toBe(2 * Transfers::CHUNK + 5);
});

test('only the two servers of a copy reach it, each its side', function (): void {
    copying();
    $id = stream()->public_id;
    $this->reader->send($this, 'GET', "/daemon/v1/transfers/{$id}/stream")->assertNotFound();
    bothLeased();
    [$other] = Projects::server($this->team, ip: '203.0.113.9');
    $stranger = Transfers::daemon($other);
    $stranger->send($this, 'GET', "/daemon/v1/transfers/{$id}/stream")->assertNotFound();
    $stranger->send($this, 'GET', "/daemon/v1/transfers/{$id}/chunks/0")->assertNotFound();
    $this->reader->send($this, 'PUT', "/daemon/v1/transfers/{$id}/chunks/0", 'x', ['Content-Type' => 'application/octet-stream'])->assertNotFound();
    $this->source->send($this, 'POST', "/daemon/v1/transfers/{$id}/ack", ['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TransferAck', 'next' => 0, 'attempt' => 1])->assertNotFound();
    expect(stream()->status)->toBe(TransferStatus::Receiving);
});

test('a target that restarts reads from the start, from a new export', function (): void {
    copying();
    [$import, $export] = bothLeased();
    ack(0)->assertNoContent();
    sendAll();
    ack(2)->assertNoContent();
    VolumeServices::finish($this->new, $import, 'released');
    $again = VolumeServices::lease($this->new, DaemonTaskType::VolumeImport);
    expect($again->id)->toBe($import->id)->and($again->attempt)->toBe(2);
    ack(0, 1)->assertStatus(409);
    ack(0, 2)->assertNoContent();
    expect(stream()->refresh()->next_chunk)->toBe(0)->and(stream()->size_bytes)->toBe(0)->and(stream()->status)->toBe(TransferStatus::Receiving)
        ->and($export->refresh()->cancel_requested_at)->not->toBeNull()
        ->and(ServerMoveItem::query()->sole()->status)->toBe(MoveItemStatus::Importing);
    // The old export may still try: its chunks count for nobody.
    put(0, str_repeat('a', Transfers::CHUNK))->assertStatus(404);
    VolumeServices::finish($this->old, $export, 'cancelled');
    tick();
    $second = VolumeServices::lease($this->old, DaemonTaskType::VolumeExport);
    expect($second->id)->not->toBe($export->id);
    sendAll();
    VolumeServices::finish($this->old, $second, 'succeeded', sent());
    VolumeServices::finish($this->new, $again, 'succeeded', written());
    expect(settle()->status)->toBe(MoveItemStatus::Done);
});

test('a source that restarts goes on where it was', function (): void {
    copying();
    [, $export] = bothLeased();
    put(0, str_repeat('a', Transfers::CHUNK))->assertNoContent();
    VolumeServices::finish($this->old, $export, 'released');
    expect(VolumeServices::lease($this->old, DaemonTaskType::VolumeExport)->id)->toBe($export->id);
    $this->source->send($this, 'GET', '/daemon/v1/transfers/'.stream()->public_id.'/stream')->assertJson(['state' => 'open', 'next' => 1]);
    put(1, str_repeat('b', Transfers::CHUNK))->assertNoContent();
});

test('nothing is read before the service stopped, and it runs on when it doesn’t stop', function (): void {
    $this->actingAs($this->owner)->post(route('servers.move.store', $this->old), ['target' => $this->new->public_id, 'confirmation' => 'old-box'])->assertSessionHasNoErrors();
    tick();
    $item = ServerMoveItem::query()->sole();
    $item->forceFill(['stopped_at' => now()->subHour()])->save();
    tick();
    expect($item->refresh()->status)->toBe(MoveItemStatus::Failed)->and($item->message)->toContain('didn’t stop')
        ->and($this->volume->refresh()->server_id)->toBe($this->old->id)->and(DataTransfer::query()->count())->toBe(0);
});

test('cancelling ends both sides and brings the service back', function (): void {
    $item = copying();
    [$import, $export] = bothLeased();
    put(0, str_repeat('a', Transfers::CHUNK))->assertNoContent();
    resolve(CancelServerMove::class)->handle($item->move, AuditActor::system());
    tick();
    expect($import->refresh()->cancel_requested_at)->not->toBeNull()->and($export->refresh()->cancel_requested_at)->not->toBeNull()
        ->and($this->volume->refresh()->server_id)->toBe($this->old->id)->and($this->volume->dockerName())->toBe($this->before)
        ->and(stream()->status)->toBe(TransferStatus::Failed)
        ->and(File::exists($this->path.'/'.stream()->public_id))->toBeFalse()
        ->and(DataImportRun::query()->sole()->status)->toBe(ImportRunStatus::Failed);
});

test('a retry waits until the last copy let go of the volume', function (): void {
    copying();
    [$import] = bothLeased();
    VolumeServices::finish($this->new, $import, 'failed', ['error' => 'x', 'streamRefusal' => 'no_space']);
    tick();
    $item = settle();
    $import->refresh()->forceFill(['status' => DaemonTaskStatus::Leased->value])->saveQuietly();
    $this->actingAs($this->owner)->post(route('servers.move.retry', [$this->old, $item->move->public_id, $item->public_id]))->assertRedirect();
    tick();
    expect(stoppedNow()->status)->toBe(MoveItemStatus::Preparing)->and(DataImportRun::query()->count())->toBe(1);
    $import->forceFill(['status' => DaemonTaskStatus::Failed->value])->saveQuietly();
    tick();
    expect(DataImportRun::query()->count())->toBe(2)
        // The same name on the target is written again, not deleted under it.
        ->and(VolumeCopy::query()->where('server_id', $this->new->id)->count())->toBe(0);
});

test('the sweep leaves a running copy alone', function (): void {
    copying();
    bothLeased();
    put(0, str_repeat('a', Transfers::CHUNK))->assertNoContent();
    resolve(SweepTransfers::class)->handle();
    expect(File::exists($this->path.'/'.stream()->public_id))->toBeTrue();
});

test('the plan says how long each copy takes and doesn’t count it on the dashboard’s disk', function (): void {
    $this->volume->forceFill(['size_bytes' => 180_000_000_000])->save();
    Storages::enable($this->new, 1_000_000, 900_000);
    $plan = resolve(MovePlanner::class)->plan($this->old->refresh(), $this->new->refresh());
    $item = $plan->items[0];
    expect($plan->blockers)->toBe([])->and($item->expectedBytes)->toBe(180_000_000_000)
        // 2.5 hours to copy, half an hour to read it back.
        ->and($item->downtimeSeconds)->toBe(45 + 9000 + 1800)->and($item->volumes)->toBe([$this->volume->public_id]);

    $this->volume->forceFill(['size_bytes' => 2 * 1024 ** 4])->save();
    expect(resolve(MovePlanner::class)->plan($this->old, $this->new)->blockers)->toContain('uploads has 2.2 TB of data. The largest copy between servers is 1.1 TB.');
});

test('the page plans without the services someone leaves out', function (): void {
    $this->volume->forceFill(['size_bytes' => 2 * 1024 ** 4])->save();
    $this->actingAs($this->owner)->get(route('servers.move', [$this->old, 'target' => $this->new->public_id, 'later' => [$this->volume->public_id]]))->assertInertia(fn ($page) => $page
        ->where('plan.items', [])
        ->where('plan.blockers', [])
        ->where('plan.leftOut.0.volumes', [$this->volume->public_id]));
    $this->get(route('servers.move', [$this->old, 'target' => $this->new->public_id]))->assertInertia(fn ($page) => $page->has('plan.items', 1)->where('plan.leftOut', [])->has('plan.blockers.0'));
});

test('the staged way stays while one server can’t stream', function (): void {
    $this->old->forceFill(['daemon_features' => array_values(array_diff($this->old->refresh()->daemon_features ?? [], [DaemonFeature::StreamTransfer->value]))])->save();
    $item = copying();
    expect($item->status)->toBe(MoveItemStatus::Exporting)->and($item->stream)->toBeFalse()->and(stream()->isStream())->toBeFalse();
});

test('a report of either server moves the copy on, not only the next minute', function (): void {
    Queue::fake([AdvanceServerMovesJob::class]);
    Projects::report($this->new);
    Queue::assertNotPushed(AdvanceServerMovesJob::class);
    $this->actingAs($this->owner)->post(route('servers.move.store', $this->old), ['target' => $this->new->public_id, 'confirmation' => 'old-box'])->assertSessionHasNoErrors();
    Queue::fake([AdvanceServerMovesJob::class]);
    Projects::report($this->old);
    Queue::assertPushed(AdvanceServerMovesJob::class);
    Queue::fake([AdvanceServerMovesJob::class]);
    Projects::report($this->new);
    Queue::assertPushed(AdvanceServerMovesJob::class);
});
