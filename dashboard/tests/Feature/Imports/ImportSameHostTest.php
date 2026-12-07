<?php

declare(strict_types=1);

use App\Actions\Deployments\SweepDeployments;
use App\Actions\Imports\AdvanceImportRuns;
use App\Actions\Transfers\AdvanceImports;
use App\Data\Imports\PlannedDataItem;
use App\Data\Imports\SourceImage;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceVolume;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\SourceVolumeKind;
use App\Exceptions\DomainRuleViolation;
use App\Models\AuditEvent;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Imports\ImportSource;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\Transfers\DataImportRun;
use App\Models\User;
use App\Queries\Imports\ImportServers;
use App\Services\Imports\ImportDataTasks;
use App\Services\Imports\ImportVault;
use App\Services\Imports\SameHostServers;
use App\Support\Imports\SealedValues;
use Illuminate\Contracts\Database\Query\Builder;
use Tests\Support\Backups;
use Tests\Support\ImportInventories;
use Tests\Support\ImportRuns;
use Tests\Support\Projects;
use Tests\Support\VolumeServices;

/*
| Same-server data (D142, docs/25 §4.7): when the old platform runs on one
| of the team's servers, its databases are copied there through
| launchroomd's import relay (db_import source same_host: a container name
| and port, never an address) and its volumes, once the user typed the
| volume's name, read-only while its containers are stopped.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
});

const ISH_IP = '203.0.113.9';

/** @param  list<DaemonFeature>  $features */
function ishServer(Server $server, array $features): Server
{
    $server->forceFill(['public_ipv4' => ISH_IP, 'daemon_features' => [...$server->daemon_features ?? [], ...array_map(static fn (DaemonFeature $f): string => $f->value, $features)]])->save();

    return $server->refresh();
}

test('a Dokploy panel on one of the team’s servers is that server', function (): void {
    [$team, $server, , $owner] = ImportRuns::team();
    ishServer($server, []);
    $same = ImportRuns::planning($team, $owner, baseUrl: 'https://'.ISH_IP.':3000');
    $other = ImportRuns::planning($team, $owner);
    $servers = resolve(ImportServers::class)->for($team);

    expect(resolve(SameHostServers::class)->for($same, $servers))->toBe($server->public_id)
        ->and(resolve(SameHostServers::class)->for($other, $servers))->toBeNull();
});

test('a Docker host is its own server, and only the team’s', function (): void {
    [$team, $server, , $owner] = ImportRuns::team();
    $run = ImportRuns::planning($team, $owner);
    $source = ImportSource::query()->findOrFail($run->import_source_id);
    $source->forceFill(['kind' => ImportSourceKind::DockerHost->value])->save();
    resolve(ImportVault::class)->storeToken($source, $server->public_id);
    $source->save();
    $run->forceFill(['source_kind' => ImportSourceKind::DockerHost->value])->save();
    $servers = resolve(ImportServers::class)->for($team);

    expect(resolve(SameHostServers::class)->for($run->refresh(), $servers))->toBe($server->public_id);

    resolve(ImportVault::class)->storeToken($source, 'srv_01J9Z8X7W6V5T4S3R2Q1P0N9ZZ');
    $source->save();
    expect(resolve(SameHostServers::class)->for($run->refresh(), $servers))->toBeNull();
});

test('a database on the old platform’s own server is copied through the import relay', function (): void {
    [$team, $server, $keypair, $owner] = ImportRuns::team();
    ishServer($server, [DaemonFeature::ImportRelay]);
    $run = ImportRuns::planning($team, $owner, baseUrl: 'https://'.ISH_IP);
    $data = $run->plan->data[0];

    expect($data->path)->toBe(DataPath::SameHost)
        ->and([$data->sameHost?->server, $data->sameHost?->name, $data->sameHost?->port])->toBe([$server->public_id, 'shop-db-abc123', 5432])
        ->and(collect($run->plan->questions)->pluck('type')->map->value->all())->not->toContain('reach_database')
        ->and($run->plan->projects[0]->fit->serverId)->toBe($server->public_id);

    $this->actingAs($owner)->post(route('imports.start', $run))->assertSessionHasNoErrors();
    Projects::report($server);
    Projects::report($server);
    resolve(AdvanceImportRuns::class)->handle();

    $reach = ImportRuns::lease($server);
    expect($reach->spec->source->kind)->toBe('same_host')
        ->and([$reach->spec->source->sameHost?->name, $reach->spec->source->sameHost?->port])->toBe(['shop-db-abc123', 5432])
        ->and(Backups::openTaskEnv($reach->spec->source->url->sealed, $keypair)['env'])->toBe(['SOURCE_URL' => ImportRuns::SOURCE_URL])
        ->and(json_encode($reach->spec))->not->toContain('203.0.113.50');

    // The relay reads only on its own machine: a copy on another server is refused.
    $planned = $run->refresh()->plan->data[0];
    $elsewhere = PlannedDataItem::from([...$planned->toArray(), 'sameHost' => ['server' => 'srv_01J9Z8X7W6V5T4S3R2Q1P0N9ZZ', 'name' => 'shop-db-abc123', 'port' => 5432]]);
    $instance = ServiceInstance::query()->whereHas('service', static fn (Builder $query) => $query->where('kind', 'database'))->sole();
    $tasks = resolve(ImportDataTasks::class);
    $placement = $tasks->placement($instance);
    expect($placement)->not->toBeNull();
    expect(fn () => $tasks->copy($team->id, $elsewhere, $placement, new SealedValues))->toThrow(DomainRuleViolation::class, 'the old platform runs on another server');
});

test('without the relay on the server, or on another server, a database takes the usual way', function (): void {
    [$team, $server, , $owner] = ImportRuns::team();
    ishServer($server, []);
    $off = ImportRuns::planning($team, $owner, baseUrl: 'https://'.ISH_IP);
    expect($off->plan->data[0]->path)->toBe(DataPath::Url)->and($off->plan->data[0]->sameHost)->toBeNull();

    ishServer($server, [DaemonFeature::ImportRelay]);
    $elsewhere = ImportRuns::planning($team, $owner);
    expect($elsewhere->plan->data[0]->path)->toBe(DataPath::Url);
});

/** The data import holds the service, launchroomd's wait passes, the task starts. */
function ishHoldAndStart(Server $server): void
{
    resolve(AdvanceImports::class)->handle();
    Projects::report($server);
    test()->travel(config()->integer('launchroom.backups.restore_hold_wait_seconds') + 1)->seconds();
    resolve(AdvanceImports::class)->handle();
}

function ishVolumeRun(Team $team, User $owner): ImportRun
{
    $project = ImportInventories::project('prj-files', 'Files', services: [
        new SourceService(
            ref: 'svc-web',
            name: 'web',
            kind: SourceServiceKind::Image,
            image: new SourceImage('nginx@'.Projects::DIGEST),
            port: 80,
            volumes: [new SourceVolume('files_uploads', '/data', SourceVolumeKind::Volume)],
        ),
    ]);

    return ImportRuns::planning($team, $owner, [$project], baseUrl: 'https://'.ISH_IP);
}

test('a volume on the same server is copied once its name is typed, read-only and audited', function (): void {
    [$team, $server, , $owner] = ImportRuns::team();
    ishServer($server, [DaemonFeature::ImportRelay, DaemonFeature::ForeignVolumeCopy]);
    $run = ishVolumeRun($team, $owner);
    $question = collect($run->plan->questions)->firstWhere('type.value', 'volume_data');

    expect($question->volume)->toBe('files_uploads')
        ->and($question->choices)->toContain(NeedsYouChoice::CopyFromServer);

    $this->actingAs($owner)->post(route('imports.answers', $run), ['questionId' => $question->id, 'choice' => 'copy_from_server', 'text' => 'files_upload'])
        ->assertSessionHasErrors('text');
    $this->actingAs($owner)->post(route('imports.answers', $run), ['questionId' => $question->id, 'choice' => 'copy_from_server', 'text' => 'files_uploads'])
        ->assertSessionHasNoErrors();
    $run->refresh();
    expect($run->plan->volumes[0]->foreignVolume)->toBe('files_uploads')->and($run->plan->volumes[0]->server)->toBe($server->public_id);

    $this->actingAs($owner)->post(route('imports.start', $run))->assertSessionHasNoErrors();

    for ($i = 0; $i < 4; $i++) {
        Projects::report($server);
        $this->travel(31)->seconds();
        resolve(SweepDeployments::class)->handle();
        resolve(AdvanceImportRuns::class)->handle();
    }

    $item = ImportRunItem::query()->where('import_run_id', $run->id)->where('kind', 'volume')->sole();
    $import = DataImportRun::query()->sole();
    expect($item->status)->toBe(ImportItemStatus::Running)
        ->and($import->source_kind->value)->toBe('same_host')
        ->and($import->source_label)->toBe('files_uploads')
        ->and($import->replace)->toBeTrue()
        ->and(AuditEvent::query()->where('action', 'import.foreign_volume_copied')->sole()->meta['volume'] ?? null)->toBe('files_uploads');

    ishHoldAndStart($server);
    $task = VolumeServices::lease($server, DaemonTaskType::VolumeImport);
    expect($task->spec->foreignVolume)->toBe('files_uploads')
        ->and($task->spec->replace)->toBeTrue()
        ->and(isset($task->spec->file))->toBeFalse();

    // A container of the old platform still runs: the copy fails with launchroomd's reason.
    ImportRuns::fail($server, $task, 'files-web-1 uses files_uploads and is running. Stop it on the platform that runs it, then copy again');
    resolve(AdvanceImports::class)->handle();
    resolve(AdvanceImportRuns::class)->handle();
    expect($item->refresh()->status)->toBe(ImportItemStatus::Failed)
        ->and($item->message)->toContain('files-web-1 uses files_uploads and is running');

    // Retry copies again.
    $this->actingAs($owner)->post(route('imports.items.retry', [$run, $item]))->assertSessionHasNoErrors();
    resolve(AdvanceImportRuns::class)->handle();
    expect(DataImportRun::query()->count())->toBe(2);
    ishHoldAndStart($server);
    $task = VolumeServices::lease($server, DaemonTaskType::VolumeImport);
    VolumeServices::finish($server, $task, 'succeeded', ['dataImport' => ['mode' => 'import', 'empty' => false, 'files' => 3, 'sizeBytes' => 4096, 'durationMs' => 100]]);
    resolve(AdvanceImports::class)->handle();
    resolve(AdvanceImportRuns::class)->handle();

    expect($item->refresh()->status)->toBe(ImportItemStatus::Done)
        ->and($item->message)->toBe('Copied files_uploads from the server.');
});

test('without volume reads on the server, a volume only offers an upload', function (): void {
    [$team, $server, , $owner] = ImportRuns::team();
    ishServer($server, [DaemonFeature::ImportRelay]);
    $run = ishVolumeRun($team, $owner);
    $question = collect($run->plan->questions)->firstWhere('type.value', 'volume_data');

    expect($question->choices)->not->toContain(NeedsYouChoice::CopyFromServer);
    $this->actingAs($owner)->post(route('imports.answers', $run), ['questionId' => $question->id, 'choice' => 'copy_from_server', 'text' => 'files_uploads'])
        ->assertSessionHasErrors('choice');
});
