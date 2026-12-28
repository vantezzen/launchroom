<?php

declare(strict_types=1);

use App\Actions\Alerts\EvaluateAlertConditions;
use App\Data\Protocol\V1\ServerTestDisk;
use App\Data\Storage\StorageSpeedData;
use App\Data\Storage\StorageSuggestionData;
use App\Enums\HostingProvider;
use App\Enums\ServerStatus;
use App\Enums\Storage\StorageSuggestionKind;
use App\Enums\Storage\StorageUnavailable;
use App\Enums\TeamRole;
use App\Models\Alerts\Alert;
use App\Models\DaemonTask;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageMove;
use App\Models\Storage\StorageSuggestionDismissal;
use App\Models\Team;
use App\Models\Volume;
use App\Queries\Storage\StorageSuggestions;
use App\Services\Backups\DatabaseWorkloads;
use App\Support\Links;
use App\Support\Storage\StorageWords;
use Illuminate\Support\Facades\DB;
use Tests\Support\Backups;
use Tests\Support\Storages;
use Tests\Support\VolumeServices;

/*
| What launchroom suggests for a service that fills up its disk (D170): when,
| in which order, for whom, and when a dismissed one comes back.
*/

/** The server's built-in disk has 1000 GB, $free of it free, and the service takes $data. */
function crowd(mixed $test, int $free = 150, int $data = 400, int $images = 5): void
{
    $test->server->refresh()->forceFill(['host_status' => ['cpus' => 4, 'memoryMb' => 8192, 'diskTotalMb' => 1000 * 1024, 'diskFreeMb' => $free * 1024, 'daemonVersion' => '0.9.0', 'health' => [
        'collectedAt' => now()->toIso8601String(),
        'dockerDisk' => ['totalMb' => 1000 * 1024, 'freeMb' => $free * 1024],
        'docker' => ['imagesMb' => $images * 1024, 'imagesReclaimableMb' => 0, 'containersMb' => 0],
        'disk' => ['measuredAt' => now()->toIso8601String(), 'volumes' => [['id' => $test->volume->public_id, 'sizeMb' => $data * 1024, 'retired' => false]]],
    ]]])->save();
}

/** Two days in which the built-in disk grew by $perDay GB a day, up to $used. */
function growth(mixed $test, int $used, float $perDay): void
{
    DB::table('server_metric_samples')->insert(array_map(static fn (int $i): array => [
        'server_id' => $test->server->id, 'resolution' => 10, 'at' => now()->startOfHour()->subMinutes(10 * $i)->toIso8601String(),
        'disk_used_mb' => (int) (1024 * ($used - $perDay * $i / 144)), 'disk_total_mb' => 1000 * 1024,
    ], range(0, 300)));
}

/** @return array{speed: StorageSpeedData} */
function measuredSpeed(int $iops = 60_000, float $fsync = 0.5): array
{
    return ['speed' => new StorageSpeedData('srv_x', ServerTestDisk::from(['writeMbps' => 400, 'readMbps' => 400, 'randomReadIops' => $iops, 'randomWriteIops' => $iops, 'fsyncP99Ms' => $fsync]))];
}

function place(mixed $test, string $name, int $total, int $free, array $attributes = []): Storage
{
    return Storages::ready($test->server, $name, $total * 1024, $free * 1024, $attributes);
}

/** A measurement of the database's tables, $reclaimable of 400 GB unused. */
function measuredTables(mixed $test, int $reclaimable, int $needs = 100, int $daysAgo = 0): void
{
    $placement = DatabaseWorkloads::servingPlacement($test->db);
    $gb = 1024 ** 3;
    $task = new DaemonTask;
    $task->forceFill([
        'team_id' => $test->team->id, 'server_id' => $test->server->id, 'type' => 'db_maintenance', 'status' => 'succeeded', 'attempt' => 1,
        'spec' => ['workload' => $placement->workload_id], 'result' => ['dbMaintenance' => [
            'action' => 'inspect', 'measuredAt' => now()->subDays($daysAgo)->toIso8601String(), 'serverVersion' => 170004, 'databaseBytes' => 400 * $gb, 'freeBytes' => 150 * $gb, 'diskBytes' => 1000 * $gb, 'tableCount' => 1, 'durationMs' => 10,
            'tables' => [['schema' => 'public', 'name' => 'event', 'totalBytes' => 390 * $gb, 'indexBytes' => $gb, 'liveRows' => 1, 'deadRows' => 0, 'reclaimableBytes' => $reclaimable * $gb, 'fullNeedsBytes' => $needs * $gb]],
        ]],
    ])->save();
}

beforeEach(function (): void {
    [$this->team, $this->server, , $this->db] = Backups::runningPostgres();
    Storages::enable($this->server);
    $this->db->service->forceFill(['name' => 'umami-db'])->save();
    $this->volume = Volume::query()->where('service_instance_id', $this->db->id)->firstOrFail();
    $this->admin = memberOf($this->team, TeamRole::Admin);
    $this->suggestion = function (): ?StorageSuggestionData {
        $all = resolve(StorageSuggestions::class)->forTeam($this->team->id, $this->admin);
        expect(count($all))->toBeLessThan(2);

        return $all[0] ?? null;
    };
    crowd($this);
});

test('a service on a disk that is filling up can move to a fast one with room', function (): void {
    $fast = place($this, 'fast-disk', 2000, 1800, measuredSpeed());
    $suggestion = ($this->suggestion)();

    expect($suggestion?->kind)->toBe(StorageSuggestionKind::Move)
        ->and($suggestion->title)->toBe('Move umami-db to fast-disk')
        ->and($suggestion->target)->toBe($fast->public_id)
        ->and($suggestion->volumes)->toBeNull()
        ->and($suggestion->guide)->toBeNull()
        ->and($suggestion->text)->toContain("It takes 400 GB of {$this->server->name}’s built-in disk, which is 85% full.")
        ->and($suggestion->text)->toContain('free after the move')
        ->and($suggestion->text)->toContain('umami-db is down for')
        // Moving takes a click; a suggestion starts nothing.
        ->and(StorageMove::query()->count())->toBe(0);
});

test('size alone is no reason', function (int $free, int $data, int $images, bool $appears): void {
    crowd($this, $free, $data, $images);
    expect(($this->suggestion)() instanceof StorageSuggestionData)->toBe($appears);
})->with([
    'a large service on a disk with room' => [201, 700, 5, false],
    'four fifths full' => [200, 700, 5, true],
    'a fifth of what is used' => [200, 160, 5, true],
    'less than a fifth' => [200, 159, 5, false],
    'images take more' => [100, 300, 400, false],
]);

test('growth counts before the disk is nearly full', function (): void {
    crowd($this, 400);
    expect(($this->suggestion)())->toBeNull();

    growth($this, 600, 100);
    expect(($this->suggestion)()?->text)->toContain('will be full in about 4 days');
});

test('a disk has to hold the data and its growth, and not fill up itself', function (): void {
    // 100 GB a day for 30 days is more than either has.
    place($this, 'fast-disk', 2000, 1800, measuredSpeed());
    growth($this, 850, 100);
    expect(($this->suggestion)()?->kind)->toBe(StorageSuggestionKind::AddStorage);

    DB::table('server_metric_samples')->delete();
    expect(($this->suggestion)()?->kind)->toBe(StorageSuggestionKind::Move);

    $storage = Storage::query()->sole();

    foreach (range(0, 12) as $step) {
        DB::table('storage_usage_samples')->insert(['storage_id' => $storage->id, 'at' => now()->subHours($step * 6)->subMinute()->toIso8601String(), 'used_mb' => 1_500_000 - $step * 50_000, 'total_mb' => 2000 * 1024]);
    }

    Storages::seen($storage, $this->server, 'ready', 2000 * 1024, 900 * 1024);
    expect(($this->suggestion)()?->kind)->toBe(StorageSuggestionKind::AddStorage);
});

test('a target that would be too full afterwards is none', function (): void {
    place($this, 'small', 1000, 500, measuredSpeed());
    expect(($this->suggestion)()?->kind)->toBe(StorageSuggestionKind::AddStorage);
});

test('a database goes to the fastest disk, never first to network, slow or untested storage', function (): void {
    place($this, 'slow', 9000, 8900, measuredSpeed(200, 90));
    $slow = ($this->suggestion)();
    expect($slow?->kind)->toBe(StorageSuggestionKind::Unsuitable)
        ->and($slow->targetName)->toBe('slow')
        ->and($slow->title)->toBe('Add a disk for umami-db')
        ->and($slow->text)->toContain('slow has room, but it is slow for databases')
        ->and($slow->sizeBytes)->toBeGreaterThan(500 * 1024 ** 3);

    Storages::network($this->server, 'nas', attributes: measuredSpeed());
    Storages::seen(Storage::query()->where('name', 'nas')->sole(), $this->server, 'ready', 9000 * 1024, 8950 * 1024);
    expect(($this->suggestion)()?->targetName)->toBe('slow');

    place($this, 'fast-disk', 2000, 1800, measuredSpeed());
    expect(($this->suggestion)()?->title)->toBe('Move umami-db to fast-disk');
});

test('network and untested storage are named with what speaks against them', function (string $kind, string $words): void {
    if ($kind === 'network') {
        Storages::seen(Storages::network($this->server, 'nas', attributes: measuredSpeed()), $this->server, 'ready', 9000 * 1024, 8900 * 1024);
    } else {
        place($this, 'new-disk', 9000, 8900);
    }

    $suggestion = ($this->suggestion)();
    expect($suggestion?->kind)->toBe(StorageSuggestionKind::Unsuitable)->and($suggestion->text)->toContain($words);
})->with([['network', 'databases are slower on network storage'], ['untested', 'its speed hasn’t been tested. Test it first']]);

test('files go where the most room is', function (): void {
    [, $server, , $app] = VolumeServices::runningApp($this->team);
    $this->server = $server;
    $this->volume = Volume::query()->where('service_instance_id', $app->id)->firstOrFail();
    Storages::enable($server);
    crowd($this);
    $this->db->volumes()->update(['server_id' => $server->id]);
    place($this, 'fast-disk', 2000, 1500, measuredSpeed());
    place($this, 'big-slow', 9000, 8900, measuredSpeed(200, 90));

    $suggestion = resolve(StorageSuggestions::class)->forService($app->refresh(), $this->admin);
    expect($suggestion?->kind)->toBe(StorageSuggestionKind::Move)->and($suggestion->targetName)->toBe('big-slow');
});

test('storage that is away is no place to go', function (): void {
    $storage = place($this, 'fast-disk', 2000, 1800, measuredSpeed());
    Storages::seen($storage, $this->server, 'missing');
    expect(($this->suggestion)()?->kind)->toBe(StorageSuggestionKind::AddStorage);
});

test('a database with much unused space is cleaned up first', function (int $reclaimable, int $needs, int $daysAgo, StorageSuggestionKind $kind): void {
    place($this, 'fast-disk', 2000, 1800, measuredSpeed());
    measuredTables($this, $reclaimable, $needs, $daysAgo);
    expect(($this->suggestion)()?->kind)->toBe($kind);
})->with([
    'a quarter' => [100, 100, 0, StorageSuggestionKind::CleanUp],
    'less' => [99, 100, 0, StorageSuggestionKind::Move],
    'no room to do it' => [100, 151, 0, StorageSuggestionKind::Move],
    'measured long ago' => [100, 100, 8, StorageSuggestionKind::Move],
]);

test('a Postgres nobody measured lately asks to look for unused space first', function (): void {
    place($this, 'fast-disk', 2000, 1800, measuredSpeed());
    $move = ($this->suggestion)();
    expect($move?->kind)->toBe(StorageSuggestionKind::Move)
        ->and($move->text)->toEndWith('Check for unused space first: a cleanup may be enough.')
        ->and($move->maintenanceHref)->toBe(Links::serviceSettings($this->db, 'maintenance'));

    measuredTables($this, 10, daysAgo: 8);
    expect(($this->suggestion)()?->maintenanceHref)->not->toBeNull();

    measuredTables($this, 10);
    expect(($this->suggestion)())->kind->toBe(StorageSuggestionKind::Move)->maintenanceHref->toBeNull()->text->not->toContain('unused');
});

test('a range names a shared unit once', function (): void {
    expect(StorageWords::aboutRange(60, 360))->toBe('about 1 to 6 minutes')
        ->and(StorageWords::aboutRange(45 * 60, 5400))->toBe('about 45 minutes to 1.5 hours')
        ->and(StorageWords::aboutRange(20, 360))->toBe('less than a minute to 6 minutes')
        ->and(StorageWords::aboutRange(300, 310))->toBe('about 5 minutes');
});

test('the settings of a service on a crowded disk stay within the panel’s queries', function (): void {
    $environment = $this->db->environment;
    $url = route('projects.services.section', [$environment->project, $environment, $this->db->service, 'volumes']);
    $count = function () use ($url): int {
        $this->actingAs($this->admin)->get($url)->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('panel.tab', 'settings'));
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    place($this, 'fast-disk', 2000, 1800, measuredSpeed());
    crowd($this, 900, 50);
    $roomy = $count();
    crowd($this);

    // The suggestion is asked for on its own. The 11 more are the page's built-in disk warnings, which name what takes the space (D169).
    // 116 since the sidebar's Get started progress asks whether alerts arrive (D181).
    expect($count())->toBeLessThanOrEqual($roomy + 11)
        ->and($roomy)->toBeLessThanOrEqual(116)
        ->and(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => str_contains($sql, 'storage_suggestion_dismissals')))->toBe([]);
});

test('it says which disk to get and links the guide of a cloud server only', function (): void {
    $hardware = fn (array $facts) => $this->server->refresh()->forceFill(['facts' => [...$this->server->facts->toArray(), 'hardware' => $facts]])->save();
    $hardware(['dmi' => ['sysVendor' => 'Hetzner', 'productName' => 'vServer'], 'virtualization' => 'kvm']);
    $suggestion = ($this->suggestion)();
    expect($suggestion?->kind)->toBe(StorageSuggestionKind::AddStorage)
        ->and($suggestion->guide)->toBe('servers/storage-hetzner')
        ->and($suggestion->guideProvider)->toBe('Hetzner')
        ->and($suggestion->sizeBytes % (50 * 1024 ** 3))->toBe(0)
        ->and($suggestion->unavailable)->toBeNull();

    $hardware(['dmi' => ['sysVendor' => 'netcup', 'productName' => 'KVM Server'], 'virtualization' => 'kvm']);
    expect(($this->suggestion)())->guide->toBe('servers/storage-other')->guideProvider->toBeNull();
    // A dedicated server of the same provider may not take its cloud disks.
    $hardware(['dmi' => ['sysVendor' => 'Hetzner', 'productName' => 'AX41']]);
    expect(($this->suggestion)())->guide->toBe('servers/storage-other');
});

test('every guide is a page of the docs', function (): void {
    foreach (['storage-other', ...array_filter(array_map(static fn (HostingProvider $provider): ?string => $provider->storageGuide(), HostingProvider::cases()))] as $page) {
        expect(file_exists(base_path("../site/content/docs/servers/{$page}.mdx")))->toBeTrue($page);
    }
})->skip(fn (): bool => ! is_dir(base_path('../site/content')), 'The site isn’t mounted here.');

test('nothing is suggested where nothing can be done', function (Closure $change): void {
    $change($this);
    expect(($this->suggestion)())->toBeNull();
})->with([
    'a server that is offline' => [fn (mixed $test) => $test->server->refresh()->forceFill(['status' => ServerStatus::Offline])->save()],
    'a host that can’t have more disks' => [fn (mixed $test) => $test->server->refresh()->forceFill(['storage_unavailable' => StorageUnavailable::UnsupportedHost, 'daemon_features' => []])->save()],
    'a size nobody measured' => [function (mixed $test): void {
        $status = $test->server->refresh()->host_status->toArray();
        $status['health']['disk'] = null;
        $test->server->forceFill(['host_status' => $status])->save();
        $test->volume->forceFill(['size_bytes' => null])->save();
    }],
]);

test('a dismissed suggestion returns when things are clearly worse', function (int $free, int $data, bool $returns): void {
    $this->actingAs($this->admin)->post(route('services.storage-suggestion.dismiss', $this->db))->assertRedirect();
    expect(($this->suggestion)())->toBeNull()
        ->and(StorageSuggestionDismissal::query()->sole())->data_bytes->toBe(400 * 1024 ** 3)->dismissed_by->toBe($this->admin->id);

    crowd($this, $free, $data);
    expect(($this->suggestion)() instanceof StorageSuggestionData)->toBe($returns);
})->with([
    'the same' => [150, 400, false],
    'a little more' => [76, 499, false],
    'a quarter more data' => [100, 500, true],
    'half of the free space gone' => [75, 450, true],
]);

test('dismissing holds for that disk only, and can be repeated', function (): void {
    $dismiss = fn () => $this->actingAs($this->admin)->post(route('services.storage-suggestion.dismiss', $this->db))->assertRedirect();
    $dismiss();
    crowd($this, 70, 480);
    expect(($this->suggestion)())->not->toBeNull();
    $dismiss();
    expect(($this->suggestion)())->toBeNull()->and(StorageSuggestionDismissal::query()->count())->toBe(1);

    // On another disk it is another situation.
    $storage = place($this, 'data', 1000, 70, measuredSpeed());
    $this->volume->forceFill(['storage_id' => $storage->id])->save();
    expect(($this->suggestion)())->not->toBeNull();
});

test('dismissing stores nothing when there is no suggestion', function (): void {
    crowd($this, 900, 50);
    $this->actingAs($this->admin)->post(route('services.storage-suggestion.dismiss', $this->db))->assertRedirect();
    expect(StorageSuggestionDismissal::query()->count())->toBe(0);
});

test('only people who can move data see and dismiss it', function (TeamRole $role, bool $allowed): void {
    $user = memberOf($this->team, $role);
    $suggestions = resolve(StorageSuggestions::class);
    $this->actingAs($user)->getJson(route('services.storage-suggestion.show', $this->db))->assertStatus($allowed ? 200 : 403);
    $this->post(route('services.storage-suggestion.dismiss', $this->db))->assertStatus($allowed ? 302 : 403);
    StorageSuggestionDismissal::query()->delete();

    expect($suggestions->forTeam($this->team->id, $user))->toHaveCount($allowed ? 1 : 0)
        ->and($suggestions->forServer($this->server->refresh(), $user))->toHaveCount($allowed ? 1 : 0)
        ->and($suggestions->forService($this->db->refresh(), $user) instanceof StorageSuggestionData)->toBe($allowed);
})->with([[TeamRole::Owner, true], [TeamRole::Admin, true], [TeamRole::Developer, false], [TeamRole::Viewer, false]]);

test('another team neither sees nor dismisses it', function (): void {
    $stranger = memberOf(Team::factory()->create(), TeamRole::Owner);
    $this->actingAs($stranger)->post(route('services.storage-suggestion.dismiss', $this->db))->assertNotFound();
    $this->getJson(route('services.storage-suggestion.show', $this->db))->assertNotFound();
    expect(StorageSuggestionDismissal::query()->count())->toBe(0)
        ->and(resolve(StorageSuggestions::class)->forTeam((int) $stranger->current_team_id, $stranger))->toBe([]);
});

test('the storage page, the server and the service show the same suggestion', function (): void {
    place($this, 'fast-disk', 2000, 1800, measuredSpeed());
    $this->actingAs($this->admin);
    $this->get(route('storage.index'))->assertInertia(fn ($page) => $page->missing('suggestions')->loadDeferredProps('suggestions', fn ($late) => $late->has('suggestions', 1)->where('suggestions.0.title', 'Move umami-db to fast-disk')));
    $this->get(route('servers.show', $this->server))->assertInertia(fn ($page) => $page->missing('storageSuggestions')->loadDeferredProps('suggestions', fn ($late) => $late->has('storageSuggestions', 1)->where('storageSuggestions.0.title', 'Move umami-db to fast-disk')));
    $this->getJson(route('services.storage-suggestion.show', $this->db))->assertOk()->assertJsonPath('suggestion.title', 'Move umami-db to fast-disk');
    crowd($this, 900, 50);
    $this->getJson(route('services.storage-suggestion.show', $this->db))->assertOk()->assertExactJson(['suggestion' => null]);
});

test('the alert about a full disk ends with the suggestion until it is dismissed', function (): void {
    place($this, 'fast-disk', 2000, 1800, measuredSpeed());
    crowd($this, 50);
    DB::table('server_metric_samples')->insert(['server_id' => $this->server->id, 'resolution' => 1, 'at' => now()->startOfMinute()->toIso8601String(), 'disk_used_mb' => 950 * 1024, 'disk_total_mb' => 1000 * 1024]);
    resolve(EvaluateAlertConditions::class)->handle();
    expect(Alert::query()->sole()->summary)->toContain('You can move umami-db to fast-disk, which then still has');

    $this->actingAs($this->admin)->post(route('services.storage-suggestion.dismiss', $this->db));
    expect(resolve(StorageSuggestions::class)->line($this->server->refresh()))->toBe('');
});

test('the storage page stays within its queries, also with a suggestion', function (): void {
    $queries = function (Closure $run): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $run();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $page = fn () => $this->actingAs($this->admin)->get(route('storage.index'))->assertOk();
    $suggest = fn () => resolve(StorageSuggestions::class)->forTeam($this->team->id, $this->admin);
    crowd($this, 900, 50);
    $page();
    // Disks with room cost two queries; each one that is filling up is planned.
    expect($queries($suggest))->toBe(2)->and($queries($page))->toBeLessThanOrEqual(38);

    place($this, 'fast-disk', 2000, 1800, measuredSpeed());
    crowd($this);
    $one = $queries($suggest);
    // The page itself doesn't wait for the plan. 56 since the sidebar's Get started progress asks whether alerts arrive (D181: mail settings, channels).
    expect($one)->toBeLessThanOrEqual(56)->and($queries($page))->toBeLessThanOrEqual(56);

    // A place to go costs the two queries of its plan.
    place($this, 'faster', 2000, 1800, measuredSpeed(90_000, 0.2));
    place($this, 'third', 2000, 1800, measuredSpeed());
    expect($queries($suggest))->toBeLessThanOrEqual($one + 4);
});
