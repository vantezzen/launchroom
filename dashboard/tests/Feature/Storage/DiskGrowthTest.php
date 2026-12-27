<?php

declare(strict_types=1);

use App\Actions\Alerts\EvaluateAlertConditions;
use App\Actions\Servers\RecordReport;
use App\Actions\Storage\RecordVolumeUsage;
use App\Data\Protocol\V1\Report;
use App\Enums\Alerts\AlertRule;
use App\Enums\TeamRole;
use App\Models\Alerts\Alert;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Team;
use App\Models\Volume;
use App\Queries\Storage\DiskGrowth;
use App\Support\Links;
use Illuminate\Support\Facades\DB;
use Tests\Support\Backups;
use Tests\Support\Storages;

/*
| D172: the size of each volume over time, the service that makes a disk fill
| up, and the numbers behind the graph.
*/

beforeEach(function (): void {
    [$this->team, $this->server, , $this->db] = Backups::runningPostgres();
    $this->db->service->forceFill(['name' => 'umami-db'])->save();
    $this->db->environment->project->forceFill(['name' => 'Analytics'])->save();
    $this->volume = Volume::query()->where('service_instance_id', $this->db->id)->firstOrFail();
    $this->where = 'Analytics / '.$this->db->environment->name;
    $this->status = function (int $freeGb, int $volumeGb, ?string $measuredAt = null): void {
        $this->server->forceFill(['host_status' => ['cpus' => 4, 'memoryMb' => 8192, 'diskTotalMb' => 200 * 1024, 'diskFreeMb' => $freeGb * 1024, 'daemonVersion' => '0.2.0', 'health' => [
            'collectedAt' => now()->toIso8601String(),
            'dockerDisk' => ['totalMb' => 200 * 1024, 'freeMb' => $freeGb * 1024],
            'docker' => ['imagesMb' => 80 * 1024, 'imagesReclaimableMb' => 0, 'containersMb' => 0],
            'disk' => ['measuredAt' => $measuredAt ?? now()->toIso8601String(), 'volumes' => [['id' => $this->volume->public_id, 'sizeMb' => $volumeGb * 1024, 'retired' => false]]],
        ]]])->save();
        $this->server->refresh();
    };
    // Two days of samples that end at $usedGb.
    $this->disk = fn (float $usedGb, float $perDayGb): bool => DB::table('server_metric_samples')->insert(array_map(fn (int $i): array => [
        'server_id' => $this->server->id, 'resolution' => 10, 'at' => now()->startOfHour()->subMinutes(10 * $i)->toIso8601String(),
        'disk_used_mb' => (int) (1024 * ($usedGb - $perDayGb * $i / 144)), 'disk_total_mb' => 200 * 1024,
    ], range(0, 300)));
    $this->sizes = fn (float $gb, float $perDayGb, ?Server $server = null, ?Storage $storage = null): bool => DB::table('volume_usage_samples')->insert(array_map(fn (int $i): array => [
        'volume_id' => $this->volume->id, 'at' => now()->startOfHour()->subMinutes(30 * $i)->toIso8601String(),
        'used_mb' => (int) (1024 * ($gb - $perDayGb * $i / 48)), 'server_id' => ($server ?? $this->server)->id, 'storage_id' => $storage?->id,
    ], range(0, 100)));
    $this->alert = function (): Alert {
        resolve(EvaluateAlertConditions::class)->handle();

        return Alert::query()->where('rule', AlertRule::DiskFilling->value)->sole();
    };
});

it('records a volume’s size once per measurement', function (): void {
    ($this->status)(100, 40, '2026-01-01T00:00:00Z');
    $record = resolve(RecordVolumeUsage::class);
    $record->handle($this->server, null);
    $record->handle($this->server, '2026-01-01T00:00:00Z');
    expect(DB::table('volume_usage_samples')->get(['volume_id', 'used_mb', 'server_id', 'storage_id'])->all())
        ->toEqual([(object) ['volume_id' => $this->volume->id, 'used_mb' => 40 * 1024, 'server_id' => $this->server->id, 'storage_id' => null]]);
});

it('takes the sizes from a server’s report, and only from a new measurement', function (): void {
    $report = function (int $seq, int $sizeMb, string $measuredAt): void {
        resolve(RecordReport::class)->handle($this->server->refresh(), Report::validateAndCreate([
            'apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'Report', 'serverId' => $this->server->public_id,
            'observedAt' => now()->utc()->format('Y-m-d\TH:i:s\Z'), 'seq' => (int) (microtime(true) * 1_000_000) + $seq, 'full' => false,
            'appliedVersion' => $this->server->desired_version, 'workloads' => [],
            'host' => ['cpus' => 4, 'memoryMb' => 8192, 'diskTotalMb' => 200_000, 'diskFreeMb' => 100_000, 'daemonVersion' => '0.2.0', 'health' => [
                'collectedAt' => $measuredAt, 'disk' => ['measuredAt' => $measuredAt, 'volumes' => [['id' => $this->volume->public_id, 'sizeMb' => $sizeMb]]],
            ]],
        ]));
    };
    $report(1, 1000, '2026-01-01T00:00:00Z');
    $this->travel(5)->minutes();
    $report(2, 1000, '2026-01-01T00:00:00Z');
    $this->travel(30)->minutes();
    $report(3, 1500, '2026-01-01T00:30:00Z');
    expect(DB::table('volume_usage_samples')->orderBy('at')->pluck('used_mb')->all())->toBe([1000, 1500]);
});

it('never records another team’s volume', function (): void {
    ($this->status)(100, 40);
    $this->volume->forceFill(['team_id' => Team::factory()->create()->id])->save();
    resolve(RecordVolumeUsage::class)->handle($this->server, null);
    expect(DB::table('volume_usage_samples')->count())->toBe(0);
});

it('names the database that grows, though images take more', function (): void {
    ($this->status)(60, 50);
    ($this->disk)(140, 20);
    ($this->sizes)(50, 18);
    $alert = ($this->alert)();
    expect($alert->title)->toBe("umami-db will fill the disk of {$this->server->name} in about 3 days")
        ->and($alert->summary)->toStartWith("The disk grew by about 20 GB a day recently and has 60 GB left. umami-db ({$this->where}) grows by about 18 GB a day.")
        ->and($alert->href)->toBe(Links::builtInDisk($this->server));
});

it('names the disk when no service makes up most of the growth', function (): void {
    ($this->status)(60, 50);
    ($this->disk)(140, 20);
    ($this->sizes)(50, 5);
    expect(($this->alert)()->title)->toBe("The disk of {$this->server->name} will be full in about 3 days");
});

it('draws the disk with the growing service in it', function (): void {
    ($this->disk)(140, 20);
    ($this->sizes)(50, 18);
    $growth = resolve(DiskGrowth::class)->of($this->server);
    $last = $growth?->points[count($growth->points) - 1];
    expect($growth?->totalMb)->toBe(200 * 1024)
        ->and($growth?->perDayMb)->toBeGreaterThan(19 * 1024)->toBeLessThan(21 * 1024)
        ->and($growth?->service)->toBe('umami-db')
        ->and($growth?->serviceGrows)->toBeTrue()
        ->and(count($growth->points ?? []))->toBeGreaterThan(48)->toBeLessThan(53)
        ->and($last?->usedMb)->toBe(140 * 1024)
        ->and($last?->serviceMb)->toBe(50 * 1024);
});

it('draws the largest service when none makes the disk grow, and nothing without history', function (): void {
    expect(resolve(DiskGrowth::class)->of($this->server))->toBeNull();
    ($this->disk)(140, 20);
    expect(resolve(DiskGrowth::class)->of($this->server)?->service)->toBeNull();
    ($this->sizes)(50, 1);
    $growth = resolve(DiskGrowth::class)->of($this->server);
    expect($growth?->service)->toBe('umami-db')->and($growth?->serviceGrows)->toBeFalse();
});

it('leaves out what a service had on another disk', function (): void {
    $storage = Storages::ready($this->server, 'fast-disk');
    DB::table('storage_usage_samples')->insert(array_map(static fn (int $i): array => ['storage_id' => $storage->id, 'at' => now()->subHours($i)->toIso8601String(), 'used_mb' => 10_000, 'total_mb' => 100_000], range(0, 30)));
    ($this->sizes)(50, 1);
    $this->volume->forceFill(['storage_id' => $storage->id])->save();
    $growth = resolve(DiskGrowth::class)->forService($this->db);
    expect($growth?->disk)->toBe('fast-disk')->and($growth?->service)->toBeNull()->and($growth?->perDayMb)->toBe(0);
});

it('gives the graph to the team’s members only', function (): void {
    ($this->disk)(140, 20);
    ($this->sizes)(50, 18);
    $viewer = memberOf($this->team, TeamRole::Viewer);
    $this->actingAs($viewer)->getJson(route('services.disk-growth', $this->db->public_id))->assertOk()->assertJsonPath('growth.service', 'umami-db');
    $this->actingAs($viewer)->get(route('storage.servers.show', $this->server->public_id))->assertOk()
        ->assertInertia(fn ($page) => $page->missing('growth')->loadDeferredProps('growth', fn ($late) => $late->where('growth.totalMb', 200 * 1024)));
    $this->actingAs(memberOf(Team::factory()->create(), TeamRole::Admin))->getJson(route('services.disk-growth', $this->db->public_id))->assertNotFound();
});

it('forgets samples after 30 days', function (): void {
    foreach ([29, 31] as $days) {
        DB::table('volume_usage_samples')->insert(['volume_id' => $this->volume->id, 'at' => now()->subDays($days)->toIso8601String(), 'used_mb' => 1]);
    }
    $this->artisan('launchroom:storage-moves:tick')->assertSuccessful();
    expect(DB::table('volume_usage_samples')->count())->toBe(1);
});
