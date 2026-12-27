<?php

declare(strict_types=1);

use App\Actions\Alerts\EvaluateAlertConditions;
use App\Data\Servers\HealthCheckData;
use App\Enums\Alerts\AlertRule;
use App\Enums\Alerts\AlertStatus;
use App\Enums\HealthCheckState;
use App\Enums\TeamRole;
use App\Models\Alerts\Alert;
use App\Models\Team;
use App\Models\Volume;
use App\Queries\ServerDisk;
use App\Queries\ServerHealth;
use App\Queries\TeamAttention;
use App\Support\Links;
use Illuminate\Support\Facades\DB;
use Tests\Support\Backups;

/*
| A disk that is nearly full, or soon will be, says what fills it and links
| there (D169); and the Overview's first paint doesn't wait for the list of
| services.
*/

beforeEach(function (): void {
    [$this->team, $this->server, , $this->db] = Backups::runningPostgres();
    $this->admin = memberOf($this->team, TeamRole::Admin);
    $this->db->service->forceFill(['name' => 'umami-db'])->save();
    $this->db->environment->project->forceFill(['name' => 'Analytics'])->save();
    $this->volume = Volume::query()->where('service_instance_id', $this->db->id)->firstOrFail();
    $this->where = 'Analytics / '.$this->db->environment->name;
    $this->report = function (int $freeGb, int $volumeGb = 150, int $imagesGb = 5): void {
        $this->server->forceFill(['host_status' => ['cpus' => 4, 'memoryMb' => 8192, 'diskTotalMb' => 200 * 1024, 'diskFreeMb' => $freeGb * 1024, 'daemonVersion' => '0.1.9', 'health' => [
            'collectedAt' => now()->toIso8601String(),
            'dockerDisk' => ['totalMb' => 200 * 1024, 'freeMb' => $freeGb * 1024],
            'docker' => ['imagesMb' => $imagesGb * 1024, 'imagesReclaimableMb' => 0, 'containersMb' => 0],
            'disk' => ['measuredAt' => now()->toIso8601String(), 'volumes' => [['id' => $this->volume->public_id, 'sizeMb' => $volumeGb * 1024, 'retired' => false]]],
        ]]])->save();
        $this->server->refresh();
    };
    // Two days of 10-minute samples ending at $usedGb.
    $this->grow = function (int $usedGb, float $perDayGb): void {
        DB::table('server_metric_samples')->insert(array_map(fn (int $i): array => [
            'server_id' => $this->server->id, 'resolution' => 10, 'at' => now()->startOfHour()->subMinutes(10 * $i)->toIso8601String(),
            'disk_used_mb' => (int) (1024 * ($usedGb - $perDayGb * $i / 144)), 'disk_total_mb' => 200 * 1024,
        ], range(0, 300)));
    };
    $this->disk = fn (): ?HealthCheckData => array_find(resolve(ServerHealth::class)->evaluate($this->server)->checks, fn ($c): bool => $c->key === 'disk');
});

test('a nearly full disk names the service that fills it and links to it', function (): void {
    ($this->report)(freeGb: 15);
    $check = ($this->disk)();
    expect($check->state)->toBe(HealthCheckState::Critical)
        ->and($check->detail)->toContain("umami-db ({$this->where}) takes 150 GB.")
        ->and($check->href)->toBe(Links::service($this->db))
        ->and($check->action)->toBe('Open umami-db');

    $item = array_find(new ReflectionMethod(TeamAttention::class, 'servers')->invoke(resolve(TeamAttention::class), $this->team), fn ($i): bool => str_starts_with($i->key, 'server-disk:'));
    expect($item?->href)->toBe(Links::service($this->db))
        ->and($item?->detail)->toBe("15 GB free of 200 GB (8%). umami-db ({$this->where}) takes 150 GB.");
});

test('images are named when they take the most, and nothing when nothing stands out', function (): void {
    ($this->report)(freeGb: 15, volumeGb: 10, imagesGb: 90);
    expect(resolve(ServerDisk::class)->cause($this->server)?->sentence())->toBe('Images take 90 GB.');

    ($this->report)(freeGb: 15, volumeGb: 10, imagesGb: 9);
    expect(resolve(ServerDisk::class)->cause($this->server))->toBeNull()
        ->and(($this->disk)()->href)->toBeNull();
});

test('a volume that another team owns is never named', function (): void {
    ($this->report)(freeGb: 15);
    $this->volume->forceFill(['team_id' => Team::factory()->create()->id])->save();
    expect(resolve(ServerDisk::class)->cause($this->server)?->sentence())->not->toContain('umami-db');
});

test('a disk that fills up within a week warns before it is nearly full', function (): void {
    ($this->report)(freeGb: 60);
    expect(($this->disk)()->state)->toBe(HealthCheckState::Ok);

    ($this->grow)(140, 20);
    expect(($this->disk)()->state)->toBe(HealthCheckState::Warning)
        ->and(($this->disk)()->summary)->toContain('full in about 3 days');

    DB::table('server_metric_samples')->insert(['server_id' => $this->server->id, 'resolution' => 1, 'at' => now()->startOfMinute()->toIso8601String(), 'disk_used_mb' => 140 * 1024, 'disk_total_mb' => 200 * 1024]);
    resolve(EvaluateAlertConditions::class)->handle();
    $alert = Alert::query()->where('status', AlertStatus::Firing->value)->where('rule', AlertRule::DiskFilling->value)->sole();
    expect($alert->title)->toBe("The disk of {$this->server->name} will be full in about 3 days")
        ->and($alert->summary)->toContain("umami-db ({$this->where}): 150 GB")
        ->and(Alert::query()->where('rule', AlertRule::DiskFull->value)->exists())->toBeFalse();
});

test('the overview loads what runs here after the first paint', function (): void {
    ($this->report)(freeGb: 15);
    $this->actingAs($this->admin)->get(route('servers.show', $this->server->public_id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->missing('placement')->missing('hibernation')
            ->where('disk.cause.label', 'umami-db')
            ->where('disk.volumes.0.href', Links::service($this->db))
            ->loadDeferredProps('details', fn ($late) => $late->has('placement.workloads', 1)));
    $this->actingAs($this->admin)->get(route('servers.tab', ['server' => $this->server->public_id, 'tab' => 'settings']))
        ->assertOk()->assertInertia(fn ($page) => $page->has('placement.workloads', 1));
});
