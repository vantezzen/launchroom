<?php

declare(strict_types=1);

use App\Actions\Alerts\EvaluateAlertConditions;
use App\Actions\Services\AddServiceVolume;
use App\Actions\Services\CreateService;
use App\Data\Audit\AuditActor;
use App\Data\Servers\Host\DiskBreakdownData;
use App\Data\Servers\Host\DiskUsageData;
use App\Data\Servers\Host\HostHealthData;
use App\Data\Servers\Host\HostStatusData;
use App\Data\Servers\Host\VolumeUsageData;
use App\Data\Services\AddVolumeData;
use App\Data\Services\CreateServiceData;
use App\Enums\ServiceKind;
use App\Enums\TeamRole;
use App\Enums\VolumeRetirementStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\Alerts\Alert;
use App\Models\InstanceSettings;
use App\Models\ServiceInstance;
use App\Models\Storage\VolumeCopy;
use App\Models\Team;
use App\Models\Volume;
use App\Models\VolumeRetirement;
use App\Queries\DiskForecasts;
use App\Queries\ServerDisk;
use App\Queries\Storage\StoragePages;
use App\Queries\Storage\StorageUsage;
use App\Services\Storage\UnusableStorage;
use App\Services\Volumes\VolumeRetirements;
use Illuminate\Support\Facades\DB;
use Tests\Support\Projects;
use Tests\Support\Storages;

/*
| Storage where the rest of launchroom meets it (D170): new services, deploys,
| what takes a disk, forecasts and alerts.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    $this->team = Team::factory()->create();
    [$this->server] = Storages::server($this->team);
    $this->storage = Storages::ready($this->server, 'fast-disk');
    $this->project = Projects::create($this->team);
    $this->database = fn (?string $storage) => resolve(CreateService::class)->handle($this->project, CreateServiceData::from([
        'name' => 'postgres', 'kind' => ServiceKind::Database, 'source' => ['type' => 'database', 'engine' => 'postgres', 'version' => '17'], 'storage' => $storage,
    ]), null, AuditActor::system());
});

it('puts a new database on the chosen storage and its server', function (): void {
    ($this->database)($this->storage->public_id);
    $volume = Volume::query()->firstOrFail();
    expect($volume->storage_id)->toBe($this->storage->id)->and($volume->server_id)->toBe($this->server->id);
});

it('leaves a new database without a choice to the first deploy', function (): void {
    ($this->database)(null);
    expect(Volume::query()->firstOrFail()->only(['storage_id', 'server_id']))->toBe(['storage_id' => null, 'server_id' => null]);
});

it('refuses a storage that is gone or another team’s', function (): void {
    Storages::seen($this->storage, $this->server, 'missing');
    expect(fn () => ($this->database)($this->storage->public_id))->toThrow(DomainRuleViolation::class);
    [$foreign] = Storages::server(Team::factory()->create());
    $other = Storages::ready($foreign);
    expect(fn () => ($this->database)($other->public_id))->toThrow(DomainRuleViolation::class)->and(Volume::query()->count())->toBe(0);
});

it('keeps a service’s volumes on one server', function (): void {
    $service = Projects::image($this->project);
    $instance = ServiceInstance::query()->where('service_id', $service->id)->firstOrFail();
    $add = resolve(AddServiceVolume::class);
    $add->handle($instance, new AddVolumeData('/a', $this->storage->public_id), AuditActor::system());
    [$second] = Storages::server($this->team);
    $elsewhere = Storages::ready($second, 'elsewhere');

    expect(fn () => $add->handle($instance->refresh(), new AddVolumeData('/b', $elsewhere->public_id), AuditActor::system()))->toThrow(DomainRuleViolation::class);
});

it('starts nothing new on a storage that can’t be used', function (): void {
    ($this->database)($this->storage->public_id);
    $volumes = Volume::query()->get();
    expect(UnusableStorage::reason($volumes, $this->server->id))->toBeNull();
    // Just set up, not checked yet: the server decides.
    $seen = Storages::seen($this->storage, $this->server);
    $seen->forceFill(['state' => null])->save();
    expect(UnusableStorage::reason($volumes, $this->server->id))->toBeNull();
    Storages::seen($this->storage, $this->server, 'missing');
    expect(UnusableStorage::reason($volumes, $this->server->id))->toContain('fast-disk');
    [$other] = Storages::server($this->team);
    expect(UnusableStorage::reason($volumes, $other->id))->toContain($other->name);
});

it('names only what is on the server’s built-in disk as its cause', function (): void {
    ($this->database)($this->storage->public_id);
    $volume = Volume::query()->firstOrFail();
    $name = Volume::freshDockerName();
    (new VolumeCopy)->forceFill([
        'team_id' => $this->team->id, 'server_id' => $this->server->id, 'volume_id' => $volume->id, 'volume_public_id' => $volume->public_id, 'service_public_id' => 'svc_x', 'environment_public_id' => 'env_x',
        'docker_name' => $name, 'label' => 'postgres in Shop / production', 'reason' => 'moved',
    ])->save();
    $this->server->forceFill(['host_status' => new HostStatusData(4, 8192, 200_000, 20_000, '0.9.0', health: new HostHealthData(
        dockerDisk: new DiskUsageData(200_000, 20_000),
        disk: new DiskBreakdownData(now()->toIso8601String(), [new VolumeUsageData($volume->public_id, 150_000), new VolumeUsageData($volume->public_id, 60_000, name: $name)]),
    ))])->save();

    $disk = resolve(ServerDisk::class)->for($this->server->refresh(), true);
    expect($disk->volumes)->toHaveCount(1)->and($disk->volumes[0]->detail)->toBe('Old copy')
        ->and($disk->cause?->sizeMb)->toBe(60_000)
        ->and($disk->storages)->toHaveCount(1)->and($disk->storages[0]->usedByServicesBytes)->toBe(150_000 * 1024 * 1024);
});

it('says when a storage will be full', function (): void {
    foreach (range(0, 8) as $step) {
        DB::table('storage_usage_samples')->insert(['storage_id' => $this->storage->id, 'at' => now()->subHours($step * 6)->subMinute()->toIso8601String(), 'used_mb' => 900_000 - $step * 10_000, 'total_mb' => 1_000_000]);
    }

    expect(resolve(DiskForecasts::class)->storages([$this->storage->id])[$this->storage->id]->daysLeft)->toBeLessThan(7.0);
    resolve(EvaluateAlertConditions::class)->handle();
    expect(Alert::query()->where('rule', 'disk_filling')->sole()->subject_key)->toBe('storage:'.$this->storage->public_id);
});

it('alerts about storage that is full, gone or on two servers, and stops when it is over', function (): void {
    $firing = fn (): array => Alert::query()->where('status', 'firing')->orderBy('rule')->pluck('rule')->map(fn ($rule) => $rule->value)->all();
    Storages::seen($this->storage, $this->server, 'ready', 1_000_000, 20_000);
    resolve(EvaluateAlertConditions::class)->handle();
    expect($firing())->toBe(['disk_full']);

    Storages::seen($this->storage, $this->server, 'missing');
    resolve(EvaluateAlertConditions::class)->handle();
    expect($firing())->toContain('storage_missing');

    Storages::seen($this->storage, $this->server);
    [$other] = Storages::server($this->team);
    Storages::report($other, ['found' => [Storages::blank(['filesystem' => 'ext4', 'uuid' => $this->storage->uuid, 'marker' => ['version' => 1, 'storage' => $this->storage->public_id, 'installation' => InstanceSettings::instanceId()]])]]);
    resolve(EvaluateAlertConditions::class)->handle();
    expect($firing())->toBe(['storage_conflict']);

    Storages::report($other, ['found' => []]);
    resolve(EvaluateAlertConditions::class)->handle();
    expect($firing())->toBe([]);
});

it('names a database’s storage on the canvas', function (): void {
    ($this->database)($this->storage->public_id);

    $this->actingAs(memberOf($this->team, TeamRole::Viewer))
        ->get(route('projects.canvas', [$this->project, $this->project->environments()->firstOrFail()]))
        ->assertInertia(fn ($page) => $page->where('nodes.0.disk', 'fast-disk'));
});

it('names data a server refuses to delete, and why, until it is gone', function (): void {
    $retired = VolumeRetirement::query()->create([
        'team_id' => $this->team->id, 'server_id' => $this->server->id, 'storage_id' => $this->storage->id,
        'volume_public_id' => 'vol_01MATM69BBFJCGZCFP71B9GDJ5', 'docker_name' => 'lr-v_a6567d949d7d3858', 'service_public_id' => 'svc_01MATM69AB3H48G449P0ZK9CGJ', 'environment_public_id' => 'env_01MATM693RJF6KETPWXPJCSSW5',
        'label' => 'uploads in shop / production', 'reason' => 'project_deleted', 'mount_path' => '/data', 'retain_until' => now()->addDays(3), 'backups_configured' => false,
    ]);
    $user = memberOf($this->team, TeamRole::Admin);
    $page = fn () => resolve(StoragePages::class)->show($this->storage->refresh(), $user);
    $report = fn (string $outcome, ?string $message = null) => resolve(VolumeRetirements::class)->recordOutcomes($this->server, [['id' => $retired->volume_public_id, 'name' => $retired->docker_name, 'outcome' => $outcome, 'message' => $message]]);

    expect($page()->removeBlocked)->toContain('when its retention ends')->and($page()->retired[0]->server)->toBe($this->server->name);

    $retired->forceFill(['requested_at' => now()]);
    $retired->transitionTo(VolumeRetirementStatus::Requested);
    $report('refused', 'it is still in use');
    expect($page()->removeBlocked)->toContain("{$this->server->name} couldn’t delete lr-v_a6567d949d7d3858 (uploads in shop / production): it is still in use")
        ->and($page()->retired[0]->message)->toBe('it is still in use');

    $report('deleted');
    expect($page()->removeBlocked)->toBeNull()->and($page()->retired)->toBe([]);
});

it('shows each service with its logo from the canvas, in the same number of queries', function (): void {
    $create = fn (string $name, ServiceKind $kind, array $source) => resolve(CreateService::class)->handle($this->project, CreateServiceData::from([
        'name' => $name, 'kind' => $kind, 'source' => $source, 'storage' => $this->storage->public_id,
    ]), null, AuditActor::system());
    $usage = function (): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $services = resolve(StorageUsage::class)->of($this->team->id)["storage:{$this->storage->id}"];
        DB::disableQueryLog();

        return [collect($services)->pluck('logo', 'name')->sortKeys()->all(), count(DB::getQueryLog())];
    };
    ($this->database)($this->storage->public_id);
    [$logos, $queries] = $usage();
    expect($logos)->toBe(['postgres' => 'postgres']);

    $create('uploads', ServiceKind::Bucket, ['type' => 'bucket', 'engine' => 'versitygw', 'version' => '1.9', 'buckets' => [['name' => 'uploads']]]);
    $nextcloud = $create('files', ServiceKind::Image, ['type' => 'image', 'reference' => 'nextcloud:31']);
    resolve(AddServiceVolume::class)->handle($nextcloud->instances()->sole(), new AddVolumeData('/var/www/html', $this->storage->public_id), AuditActor::system());

    expect($usage())->toBe([['files' => 'nextcloud', 'postgres' => 'postgres', 'uploads' => 's3'], $queries]);
});
