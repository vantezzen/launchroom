<?php

declare(strict_types=1);

use App\Actions\Daemons\LeaseTasks;
use App\Actions\Deployments\SweepDeployments;
use App\Actions\Domains\AddDomain;
use App\Actions\Imports\AdvanceImportRuns;
use App\Actions\Imports\PurgeImportRuns;
use App\Data\Audit\AuditActor;
use App\Data\Blueprints\BlueprintOrigin;
use App\Data\Domains\DomainHeaderData;
use App\Data\Imports\DataAccess;
use App\Data\Imports\SourceAccount;
use App\Data\Imports\SourceBackupFile;
use App\Data\Imports\SourceBackupStorage;
use App\Data\Imports\SourceCompose;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceEnvironment;
use App\Data\Imports\SourceImage;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceVariable;
use App\Data\Protocol\V1\LeaseRequest;
use App\Enums\DaemonFeature;
use App\Enums\DeploymentStatus;
use App\Enums\EnvironmentKind;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportItemStep;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Imports\PlannedServiceStatus;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\TeamRole;
use App\Models\Alerts\AlertDelivery;
use App\Models\AuditEvent;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\Environment;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Placement;
use App\Models\Project;
use App\Models\Server;
use App\Models\Team;
use App\Models\Transfers\DataTransfer;
use App\Models\User;
use App\Models\Variable;
use App\Services\Holds\Holds;
use App\Services\Holds\LatestCopyHolds;
use App\Services\Variables\VariableStore;
use App\Support\Imports\DiscoveryResult;
use App\Support\Imports\SealedValues;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Alerts;
use Tests\Support\Backups;
use Tests\Support\FakeSourceReader;
use Tests\Support\ImportInventories;
use Tests\Support\ImportRuns;
use Tests\Support\Projects;
use Tests\Support\Transfers;

/*
| The import run engine (D134, docs/25 §6.2) against a fake launchroomd:
| a project is created from its plan without deploying, its database
| starts alone, the copy reaches, copies and verifies through db_import
| tasks, the project deploys, and the run finishes. Retries continue from
| the failed step, ticks never create twice.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
});

function ireTick(int $times = 1): void
{
    for ($i = 0; $i < $times; $i++) {
        resolve(AdvanceImportRuns::class)->handle();
    }
}

/**
 * @return array<string, ImportRunItem> by kind
 */
function ireItems(ImportRun $run): array
{
    return ImportRunItem::query()->where('import_run_id', $run->id)->orderBy('position')->get()->keyBy(static fn (ImportRunItem $item): string => $item->kind->value)->all();
}

function ireStart(TestCase $test, ImportRun $run, User $owner): ImportRun
{
    $test->actingAs($owner)->post(route('imports.start', $run))->assertSessionHasNoErrors()->assertRedirect(route('imports.show', $run));

    return $run->refresh();
}

/** The database runs alone for the copy, then the copy's three tasks succeed. */
function ireCopy(Server $server, string $keypair): void
{
    Projects::report($server);
    Projects::report($server);
    ireTick();

    $reach = ImportRuns::lease($server);
    expect($reach->spec->mode)->toBe('inspect')
        ->and(Backups::openTaskEnv($reach->spec->source->url->sealed, $keypair)['env'])->toBe(['SOURCE_URL' => ImportRuns::SOURCE_URL]);
    ImportRuns::succeed($server, $reach, ['mode' => 'inspect', 'empty' => true, 'sourceBytes' => 9_000_000]);

    $copy = ImportRuns::lease($server);
    expect($copy->spec->mode)->toBe('import')->and($copy->spec->replace)->toBeTrue();
    ImportRuns::succeed($server, $copy, ['mode' => 'import', 'tables' => 12, 'sizeBytes' => 9_500_000]);

    $verify = ImportRuns::lease($server);
    expect($verify->spec->mode)->toBe('inspect')->and(isset($verify->spec->source))->toBeFalse();
    ImportRuns::succeed($server, $verify, ['mode' => 'inspect', 'tables' => 12]);
}

/** Reports until the deploy of the project's environment is live. */
function ireDeploy(TestCase $test, Server $server): void
{
    for ($i = 0; $i < 4; $i++) {
        Projects::report($server);
        $test->travel(31)->seconds();
        resolve(SweepDeployments::class)->handle();
        ireTick();
    }
}

test('a run creates the project, copies its data, deploys it and finishes', function (): void {
    [$team, $server, $keypair, $owner] = ImportRuns::team();
    $run = ireStart($this, ImportRuns::planning($team, $owner), $owner);

    expect($run->status)->toBeIn([ImportRunStatus::Running, ImportRunStatus::NeedsYou])
        ->and(collect(ireItems($run))->map(static fn (ImportRunItem $item): string => $item->kind->value)->values()->all())->toBe(['project', 'database', 'domain']);

    $items = ireItems($run);
    $project = Project::query()->findOrFail($items['project']->project_id);
    expect($project->name)->toBe('Shop')
        ->and($items['project']->step)->toBe(ImportItemStep::Prepare)
        ->and($items['domain']->status)->toBe(ImportItemStatus::Done)
        ->and(Domain::query()->where('hostname', 'shop.example.com')->sole()->id)->toBe($items['domain']->domain_id)
        ->and(AuditEvent::query()->where('action', 'project.imported')->exists())->toBeTrue();

    ireCopy($server, $keypair);
    $items = ireItems($run);
    expect($items['database']->status)->toBe(ImportItemStatus::Done)
        ->and($items['database']->step)->toBe(ImportItemStep::Done)
        ->and($items['database']->copied_bytes)->toBe(9_500_000)
        ->and($items['database']->message)->toContain('12 tables copied');

    ireDeploy($this, $server);
    $run->refresh();
    $items = ireItems($run);

    expect($items['project']->message)->toBeNull()
        ->and($items['project']->status)->toBe(ImportItemStatus::Done)
        ->and($items['project']->step)->toBe(ImportItemStep::Ready)
        ->and($run->status)->toBe(ImportRunStatus::Finished)
        ->and($run->projects_ready)->toBe(1)
        ->and($run->source?->hasToken())->toBeFalse()
        ->and(AuditEvent::query()->where('action', 'import.finished')->exists())->toBeTrue();
});

test('a failed copy waits for the user; Retry continues at the failed step and creates nothing twice', function (): void {
    [$team, $server, $keypair, $owner] = ImportRuns::team();
    $run = ireStart($this, ImportRuns::planning($team, $owner), $owner);
    Projects::report($server);
    Projects::report($server);
    ireTick();

    ImportRuns::succeed($server, ImportRuns::lease($server), ['mode' => 'inspect', 'empty' => true]);
    ImportRuns::fail($server, ImportRuns::lease($server), 'pg_restore failed: relation "orders" already exists');

    $items = ireItems($run);
    expect($items['database']->status)->toBe(ImportItemStatus::Failed)
        ->and($items['database']->failed_step)->toBe('copy')
        ->and($items['database']->daemon_task_id)->toBeNull()
        ->and($items['database']->message)->toContain('relation "orders" already exists')
        ->and($items['project']->message)->toContain('failed: retry or skip it')
        ->and($run->refresh()->status)->toBe(ImportRunStatus::NeedsYou);

    $this->actingAs($owner)->post(route('imports.items.retry', [$run, $items['database']]))->assertSessionHasNoErrors();
    $retried = ImportRunItem::query()->findOrFail($items['database']->id);
    expect($retried->attempts)->toBe(1)->and($retried->step)->toBe(ImportItemStep::Copy);

    $copy = ImportRuns::lease($server);
    expect($copy->spec->mode)->toBe('import');
    ImportRuns::succeed($server, $copy, ['mode' => 'import', 'tables' => 3, 'sizeBytes' => 1000]);
    ImportRuns::succeed($server, ImportRuns::lease($server), ['mode' => 'inspect', 'tables' => 3]);

    expect(ireItems($run)['database']->status)->toBe(ImportItemStatus::Done)
        ->and(Project::query()->where('team_id', $team->id)->count())->toBe(1)
        // One reach, two copies, one check.
        ->and(DaemonTask::query()->where('team_id', $team->id)->count())->toBe(4);
});

test('ticks and a restart mid-run continue instead of creating twice', function (): void {
    [$team, $server, , $owner] = ImportRuns::team();
    $run = ireStart($this, ImportRuns::planning($team, $owner), $owner);
    ireTick(3);
    Projects::report($server);
    Projects::report($server);
    ireTick(3);

    $task = ireItems($run)['database']->daemon_task_id;
    expect($task)->not->toBeNull()
        ->and(Project::query()->where('team_id', $team->id)->count())->toBe(1)
        ->and(Deployment::query()->whereIn('service_instance_id', DB::table('service_instances')->where('team_id', $team->id)->pluck('id'))->count())->toBe(1)
        ->and(DaemonTask::query()->where('team_id', $team->id)->count())->toBe(1);

    // The control plane was down for ten minutes: the next tick picks up the same task.
    $stopped = now()->subMinutes(10)->startOfSecond();
    ImportRun::query()->whereKey($run->id)->update(['advanced_at' => $stopped]);
    ireTick();

    expect(ireItems($run)['database']->daemon_task_id)->toBe($task)
        ->and($run->refresh()->resumed_from?->equalTo($stopped))->toBeTrue()
        ->and(DaemonTask::query()->where('team_id', $team->id)->count())->toBe(1);
});

test('skipping a database needs a confirmation; its project then deploys and the run ends with issues', function (): void {
    [$team, $server, , $owner] = ImportRuns::team();
    $run = ireStart($this, ImportRuns::planning($team, $owner), $owner);
    Projects::report($server);
    Projects::report($server);
    ireTick();
    ImportRuns::fail($server, ImportRuns::lease($server), 'could not connect to server: Connection refused');

    $database = ireItems($run)['database'];
    expect($database->message)->toContain('couldn’t reach the database');

    $this->actingAs($owner)->post(route('imports.items.skip', [$run, $database]))->assertSessionHasErrors('confirmed');
    $this->post(route('imports.items.skip', [$run, $database]), ['confirmed' => true])->assertSessionHasNoErrors();

    ireDeploy($this, $server);

    expect(ireItems($run)['database']->status)->toBe(ImportItemStatus::Skipped)
        ->and(ireItems($run)['project']->status)->toBe(ImportItemStatus::Done)
        ->and($run->refresh()->status)->toBe(ImportRunStatus::FinishedWithIssues)
        ->and(AuditEvent::query()->where('action', 'import.item_skipped')->exists())->toBeTrue();
});

test('cancelling stops open items, keeps the created project and deletes the token', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    $run = ireStart($this, ImportRuns::planning($team, $owner), $owner);
    $prepared = Deployment::query()->whereIn('service_instance_id', DB::table('service_instances')->where('team_id', $team->id)->pluck('id'))->sole();

    $this->actingAs($owner)->post(route('imports.cancel', $run))->assertSessionHasNoErrors();
    $run->refresh();
    $items = ireItems($run);

    expect($run->status)->toBe(ImportRunStatus::Cancelled)
        ->and($items['project']->status)->toBe(ImportItemStatus::Cancelled)
        ->and($items['database']->status)->toBe(ImportItemStatus::Cancelled)
        ->and(Project::query()->where('team_id', $team->id)->count())->toBe(1)
        ->and($prepared->refresh()->status)->toBe(DeploymentStatus::Cancelled)
        ->and($run->source?->hasToken())->toBeFalse()
        ->and(AuditEvent::query()->where('action', 'import.cancelled')->exists())->toBeTrue();

    $this->post(route('imports.cancel', $run))->assertForbidden();
});

test('a kept source keeps its token when the run finishes', function (): void {
    [$team, $server, $keypair, $owner] = ImportRuns::team();
    $run = ireStart($this, ImportRuns::planning($team, $owner, keep: true), $owner);
    ireCopy($server, $keypair);
    ireDeploy($this, $server);

    expect($run->refresh()->status)->toBe(ImportRunStatus::Finished)
        ->and($run->source?->hasToken())->toBeTrue();
});

test('a domain another service took meanwhile becomes a question, and Move it here moves it', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    // The domain is free when the run starts and taken before its domain step
    // (the queue is faked, so the engine moves only when this test ticks).
    Queue::fake();
    $run = ireStart($this, ImportRuns::planning($team, $owner), $owner);
    $other = Projects::image(Projects::create($team, 'Old site'));
    $instance = $other->instances()->sole();
    resolve(AddDomain::class)->handle($instance, 'shop.example.com', AuditActor::system());
    ireTick();
    $domain = ireItems($run)['domain'];

    expect($domain->status)->toBe(ImportItemStatus::Waiting)
        ->and($domain->state->question)->toBe('domain_taken:shop.example.com')
        ->and($run->refresh()->status)->toBe(ImportRunStatus::NeedsYou)
        ->and($run->plan?->question('domain_taken:shop.example.com'))->not->toBeNull();

    $this->actingAs($owner)->post(route('imports.answers', $run), ['questionId' => 'domain_taken:shop.example.com', 'choice' => 'move_here'])->assertSessionHasNoErrors();
    ireTick();

    $moved = Domain::query()->where('hostname', 'shop.example.com')->sole();
    expect(ireItems($run)['domain']->status)->toBe(ImportItemStatus::Done)
        ->and($moved->service_instance_id)->not->toBe($instance->id)
        ->and(ireItems($run)['domain']->domain_id)->toBe($moved->id);
});

test('a value pasted while the run waits is set before the first deploy', function (): void {
    [$team, $server, $keypair, $owner] = ImportRuns::team();
    $values = new SealedValues;
    $project = ImportRuns::shop($values);
    $project->environments[0]->services[0]->variables[] = new SourceVariable('STRIPE_KEY', readable: false, secret: true);
    $run = ireStart($this, ImportRuns::planning($team, $owner, [$project], values: $values), $owner);
    ireCopy($server, $keypair);
    ireTick();

    $items = ireItems($run);
    expect($items['project']->status)->toBe(ImportItemStatus::Waiting)
        ->and($items['project']->step)->toBe(ImportItemStep::WaitForData)
        ->and($run->refresh()->status)->toBe(ImportRunStatus::NeedsYou);

    $this->actingAs($owner)->post(route('imports.answers', $run), ['questionId' => 'value_unknown:app-web:STRIPE_KEY', 'choice' => 'provide_value', 'value' => 'sk_pasted_while_running'])->assertSessionHasNoErrors();

    $items = ireItems($run);
    $variable = Variable::query()->where('key', 'STRIPE_KEY')->where('project_id', $items['project']->project_id)->sole();
    expect($items['project']->step)->toBeIn([ImportItemStep::Deploy, ImportItemStep::Health, ImportItemStep::Ready])
        ->and(resolve(VariableStore::class)->plaintext(Project::query()->findOrFail($items['project']->project_id), $variable))->toBe('sk_pasted_while_running')
        ->and(json_encode(DB::table('import_runs')->get()))->not->toContain('sk_pasted_while_running');
});

test('the start is refused with the reason when no server runs apps', function (): void {
    $team = Team::factory()->create();
    $owner = memberOf($team, TeamRole::Owner);
    $run = ImportRuns::planning($team, $owner);

    $this->actingAs($owner)->post(route('imports.start', $run))->assertSessionHasErrors(['start' => 'Add a server that runs apps first. Your choices stay as they are.']);

    expect($run->refresh()->status)->toBe(ImportRunStatus::Planning)
        ->and(ImportRunItem::query()->where('import_run_id', $run->id)->exists())->toBeFalse();
});

test('subscribed channels hear that an import needs the user and that it finished', function (): void {
    Alerts::fakeDns();
    Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
    [$team, $server, $keypair, $owner] = ImportRuns::team();
    $channel = Alerts::channel($team, $owner);
    $channel->forceFill(['events' => ['import_finished', 'import_needs_you']])->save();
    $run = ireStart($this, ImportRuns::planning($team, $owner), $owner);
    Projects::report($server);
    Projects::report($server);
    ireTick();
    ImportRuns::fail($server, ImportRuns::lease($server), 'connection refused');

    $deliveries = static fn (): array => AlertDelivery::query()->where('import_run_id', $run->id)->pluck('event')->map(static fn ($event): string => $event->value)->all();
    expect($deliveries())->toBe(['import_needs_you']);

    $this->actingAs($owner)->post(route('imports.items.retry', [$run, ireItems($run)['database']]));
    ireCopy($server, $keypair);
    ireDeploy($this, $server);

    expect($deliveries())->toBe(['import_needs_you', 'import_finished']);
});

test('copy latest data holds the apps that use the database, copies again with replace, then lets them go', function (): void {
    [$team, $server, $keypair, $owner] = ImportRuns::team();
    $run = ireStart($this, ImportRuns::planning($team, $owner, keep: true), $owner);
    ireCopy($server, $keypair);
    ireDeploy($this, $server);
    $database = ireItems($run)['database'];

    $this->actingAs($owner)->post(route('imports.items.copy-latest', [$run, $database]))->assertSessionHasErrors('sourceStopped');
    $this->post(route('imports.items.copy-latest', [$run, $database]), ['sourceStopped' => true])->assertSessionHasNoErrors();

    $item = ImportRunItem::query()->findOrFail($database->id);
    $held = LatestCopyHolds::heldBy($item);
    expect($item->state->copyAgain)->toBeTrue()
        ->and($item->daemon_task_id)->toBeNull()
        ->and($held)->not->toBe([])
        ->and(array_keys(Holds::instanceIds()))->toContain(...$held);

    // The apps still run: no copy yet.
    $tasks = DaemonTask::query()->count();
    ireTick();
    expect(DaemonTask::query()->count())->toBe($tasks);

    // They stopped: the copy with replace starts.
    $apps = Placement::query()->whereIn('service_instance_id', $held)->pluck('workload_id')->mapWithKeys(static fn (string $id): array => [$id => 'exited'])->all();
    Projects::report($server, phases: $apps);
    ireTick();

    $copy = ImportRuns::lease($server);
    expect($copy->spec->mode)->toBe('import')->and($copy->spec->replace)->toBeTrue();

    ImportRuns::succeed($server, $copy, ['mode' => 'import', 'tables' => 12, 'sizeBytes' => 9_900_000]);
    $after = ImportRunItem::query()->findOrFail($database->id);

    expect($after->state->copyAgain)->toBeFalse()
        ->and($after->state->copiedAt)->not->toBeNull()
        ->and($after->message)->toBe('The latest data is in. The apps that use it start again.')
        ->and(array_intersect(array_keys(Holds::instanceIds()), $held))->toBe([]);
});

test('copy latest data copies nothing when the apps that use the database do not stop', function (): void {
    [$team, $server, $keypair, $owner] = ImportRuns::team();
    $run = ireStart($this, ImportRuns::planning($team, $owner, keep: true), $owner);
    ireCopy($server, $keypair);
    ireDeploy($this, $server);
    $database = ireItems($run)['database'];
    $this->actingAs($owner)->post(route('imports.items.copy-latest', [$run, $database]), ['sourceStopped' => true])->assertSessionHasNoErrors();
    $tasks = DaemonTask::query()->count();

    $this->travel(config()->integer('launchroom.transfers.hold_timeout_seconds') + 1)->seconds();
    Projects::report($server);
    ireTick();

    $after = ImportRunItem::query()->findOrFail($database->id);
    expect(DaemonTask::query()->count())->toBe($tasks)
        ->and($after->state->copyAgain)->toBeFalse()
        ->and($after->message)->toContain('nothing was copied')
        ->and(Holds::instanceIds())->toBe([]);
});

test('what a run read is deleted seven days after it ended', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    $run = ireStart($this, ImportRuns::planning($team, $owner), $owner);
    $this->actingAs($owner)->post(route('imports.cancel', $run));

    $this->travel(6)->days();
    expect(resolve(PurgeImportRuns::class)->handle())->toBe(0);

    $this->travel(2)->days();
    expect(resolve(PurgeImportRuns::class)->handle())->toBe(1);
    $run->refresh();

    expect($run->purged_at)->not->toBeNull()
        ->and($run->getRawOriginal('inventory'))->toBeNull()
        ->and($run->getRawOriginal('vault'))->toBeNull()
        ->and($run->plan)->not->toBeNull();
});

test('a staging environment is created from production with its own values and data, and deploys', function (): void {
    [$team, $server, $keypair, $owner] = ImportRuns::team();
    $values = new SealedValues;
    $project = ImportRuns::shop($values);
    $source = new ImportInventories;
    $source->values = $values;
    $production = $project->environments[0];
    $staging = new SourceEnvironment('prj-shop-staging', 'staging', false, [
        new SourceService(
            ref: 'app-web',
            name: 'web',
            kind: SourceServiceKind::Image,
            image: $production->services[0]->image,
            port: 80,
            variables: $source->variables(['DATABASE_URL' => 'postgresql://shop:s@shop-db-abc123:5432/shop', 'API_KEY' => 'sk_staging_value']),
            hostnames: ['shop-web-abc123'],
        ),
    ], [
        $source->postgres('db-shop', 'shop-db', ['shop-db-abc123'], databases: ['shop'], user: 'shop', url: 'postgresql://shop:stage@203.0.113.51:5433/shop', public: true),
    ]);
    $run = ireStart($this, ImportRuns::planning($team, $owner, [new SourceProject('prj-shop', 'Shop', [$production, $staging])], values: $values), $owner);

    expect($run->plan?->environments)->toHaveCount(1)
        ->and($run->projects_total)->toBe(2);

    // Drive every task the run creates until nothing is left.
    $urls = [];

    for ($i = 0; $i < 12; $i++) {
        Projects::report($server);
        $this->travel(31)->seconds();
        resolve(SweepDeployments::class)->handle();
        ireTick();

        $tasks = resolve(LeaseTasks::class)->handle($server, LeaseRequest::validateAndCreate([
            'apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 8, 'types' => ['db_import'],
        ]));

        foreach ($tasks as $leased) {
            $task = DaemonTask::query()->where('public_id', $leased->id)->sole();

            if (isset($task->spec->source->url->sealed)) {
                $urls[] = Backups::openTaskEnv($task->spec->source->url->sealed, $keypair)['env']['SOURCE_URL'];
            }

            ImportRuns::succeed($server, $task, $task->spec->mode === 'import' ? ['mode' => 'import', 'tables' => 2, 'sizeBytes' => 100] : ['mode' => 'inspect', 'tables' => 2]);
        }
    }

    $environmentItem = ImportRunItem::query()->where('import_run_id', $run->id)->where('key', 'like', 'env:%')->sole();
    $environment = Environment::query()->findOrFail($environmentItem->state->environmentId);
    $apiKey = Variable::query()->where('key', 'API_KEY')->whereHas('targets', static fn (Builder $query) => $query->where('environment_id', $environment->id))->sole();

    expect($environment->kind)->toBe(EnvironmentKind::Persistent)
        ->and($environment->name)->toBe('staging')
        ->and(resolve(VariableStore::class)->plaintext($environment->project, $apiKey))->toBe('sk_staging_value')
        ->and(array_values(array_unique($urls)))->toEqualCanonicalizing([ImportRuns::SOURCE_URL, 'postgresql://shop:stage@203.0.113.51:5433/shop'])
        ->and($environmentItem->status)->toBe(ImportItemStatus::Done)
        ->and($run->refresh()->status)->toBe(ImportRunStatus::Finished)
        ->and($run->projects_ready)->toBe(2);

    // Copy latest data names the staging copy apart from production's.
    $this->get(route('imports.cutover', $run))->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->where('databases.0.label', 'shop-db')
        ->where('databases.1.label', 'shop-db in staging'));
});

test('a backup file at the source’s S3 is copied from a presigned link made right before the task', function (): void {
    [$team, $server, $keypair, $owner] = ImportRuns::team();
    $values = new SealedValues;
    $project = ImportRuns::shop($values);
    $project->environments[0]->databases[0]->access = new DataAccess(backups: [new SourceBackupFile(
        objectKey: 'shop-db/2026-12-05T03:00:00.sql.gz',
        storage: new SourceBackupStorage('https://s3.example.com', 'dokploy-backups', $values->seal('AKIDEXAMPLE'), $values->seal('backup-storage-secret'), 'eu-central-1', pathStyle: true),
        sizeBytes: 4_000_000,
    )]);
    $run = ireStart($this, ImportRuns::planning($team, $owner, [$project], values: $values), $owner);
    Projects::report($server);
    Projects::report($server);
    ireTick();

    $reach = ImportRuns::lease($server);
    $url = Backups::openTaskEnv($reach->spec->source->url->sealed, $keypair)['env']['SOURCE_URL'];

    expect($reach->spec->source->kind)->toBe('remote_file')
        ->and($reach->spec->source->maxBytes)->toBe(4_000_000 + 1024 * 1024 * 1024)
        ->and($reach->required_features)->toBe(['projectImports'])
        ->and($url)->toStartWith('https://s3.example.com/dokploy-backups/shop-db/2026-12-05T03%3A00%3A00.sql.gz?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=AKIDEXAMPLE%2F')
        ->and($url)->toContain('X-Amz-Signature=')
        ->and(json_encode(DB::table('import_run_items')->get()))->not->toContain('X-Amz-Signature')
        ->and(json_encode(DB::table('daemon_tasks')->get()))->not->toContain('backup-storage-secret');
});

test('a copy that needs a newer launchroomd fails with the server named', function (): void {
    [$team, $server, , $owner] = ImportRuns::team();
    $values = new SealedValues;
    $project = ImportRuns::shop($values);
    $project->environments[0]->databases[0]->access = new DataAccess(backups: [new SourceBackupFile(
        objectKey: 'shop.dump',
        storage: new SourceBackupStorage('https://s3.example.com', 'b', $values->seal('k'), $values->seal('s')),
    )]);
    $server->forceFill(['daemon_features' => [DaemonFeature::DataTransfer->value]])->save();
    $run = ireStart($this, ImportRuns::planning($team, $owner, [$project], values: $values), $owner);
    Projects::report($server);
    Projects::report($server);
    ireTick();

    expect(ireItems($run)['database']->status)->toBe(ImportItemStatus::Failed)
        ->and(ireItems($run)['database']->message)->toBe("Update launchroomd on {$server->name} first: this copy needs a newer release there.")
        ->and(DaemonTask::query()->where('team_id', $team->id)->count())->toBe(0);
});

test('a dump uploaded for one logical database of a central server lands in that database', function (): void {
    [$team, $server, , $owner] = ImportRuns::team();
    $values = new SealedValues;
    $source = new ImportInventories;
    $source->values = $values;
    $project = ImportInventories::project('prj-shop', 'Shop', services: [
        new SourceService(ref: 'app-shop', name: 'shop', kind: SourceServiceKind::Image, image: new SourceImage('nginx@'.Projects::DIGEST), port: 80,
            variables: $source->variables(['DATABASE_URL' => 'postgresql://shop:source-db-password@shop-db-abc123:5432/shop']), hostnames: ['shop-abc123']),
        new SourceService(ref: 'app-blog', name: 'blog', kind: SourceServiceKind::Image, image: new SourceImage('nginx@'.Projects::DIGEST), port: 80,
            variables: $source->variables(['DATABASE_URL' => 'postgresql://shop:source-db-password@shop-db-abc123:5432/blog']), hostnames: ['blog-abc123']),
    ], databases: [
        $source->postgres('db-shop', 'shop-db', ['shop-db-abc123'], databases: ['shop', 'blog'], user: 'shop', url: ImportRuns::SOURCE_URL, public: false, sizeBytes: 10_000_000, unlock: DataUnlock::DokployExternalPort),
    ]);
    $run = ImportRuns::planning($team, $owner, [$project], values: $values);
    $blog = collect($run->plan->data)->firstWhere('targetDatabase', 'blog');
    expect($blog)->not->toBeNull();

    $this->actingAs($owner)->post(route('imports.answers', $run), ['questionId' => $blog->question, 'choice' => 'upload'])->assertSessionHasNoErrors();
    $run = ireStart($this, $run->refresh(), $owner);
    Projects::report($server);
    Projects::report($server);
    ireTick(2);

    $item = ImportRunItem::query()->where('import_run_id', $run->id)->where('key', $blog->key)->firstOrFail();
    expect($item->status)->toBe(ImportItemStatus::Waiting)->and($item->message)->toBe('Upload a dump of blog.');

    Transfers::useTempStore();
    $bytes = Transfers::pgCustom('17.2', '17.2');
    $response = $this->postJson(route('imports.items.upload', [$run, $item]), ['purpose' => 'database_import', 'fileName' => 'blog.dump', 'sizeBytes' => strlen($bytes)])->assertCreated();
    $transfer = DataTransfer::query()->where('public_id', $response->json('id'))->firstOrFail();
    expect($transfer->import_run_item_id)->toBe($item->id);

    foreach (str_split($bytes, Transfers::CHUNK) as $index => $chunk) {
        Transfers::putChunk($this, $transfer->public_id, $index, $chunk)->assertOk();
    }

    $this->postJson(route('transfers.complete', $transfer->public_id))->assertSuccessful();
    $daemon = Transfers::daemon($server);
    $chunkUrl = "/daemon/v1/transfers/{$transfer->public_id}/chunks/0";
    $daemon->send($this, 'GET', $chunkUrl)->assertNotFound();

    ireTick();
    $copy = ImportRuns::lease($server);
    expect($copy->spec->mode)->toBe('import')
        ->and($copy->spec->targetDatabase)->toBe('blog')
        ->and($copy->spec->source->kind)->toBe('file')
        ->and($copy->spec->source->file?->id)->toBe($transfer->public_id)
        ->and($copy->spec->replace)->toBeTrue();

    // The item's leased task may read the upload (D55 runs aren't involved).
    expect($daemon->send($this, 'GET', $chunkUrl)->assertOk()->getContent())->toBe(substr($bytes, 0, Transfers::CHUNK));
});

test('Check again reads the source once more and copies through the address the database got there', function (): void {
    [$team, $server, $keypair, $owner] = ImportRuns::team();
    $values = new SealedValues;
    $run = ImportRuns::planning($team, $owner, [ImportRuns::shop($values, publicDatabase: false)], values: $values);
    $question = 'reach_database:db-shop';
    expect($run->plan->question($question))->not->toBeNull();

    // Still closed at the source: refused with the reason, nothing recorded.
    $reader = FakeSourceReader::install(new FakeSourceReader(
        new SourceAccount('acme'),
        static fn (SealedValues $fresh): DiscoveryResult => DiscoveryResult::complete(new SourceInventory(ImportSourceKind::Dokploy, 'acme', '2026-12-05T11:00:00+00:00', [ImportRuns::shop($fresh, publicDatabase: false)])),
    ));
    $this->actingAs($owner)->post(route('imports.answers', $run), ['questionId' => $question, 'choice' => 'check_again'])->assertSessionHasErrors('choice');
    expect($run->refresh()->choices->answer($question))->toBeNull();

    // Opened at the source: the new address is carried into the run and the copy reads it.
    $reader->discover = static function (SealedValues $fresh): DiscoveryResult {
        $project = ImportRuns::shop($fresh);
        $project->environments[0]->databases[0]->access = new DataAccess(url: $fresh->seal('postgresql://shop:source-db-password@198.51.100.20:6543/shop'), public: true);

        return DiscoveryResult::complete(new SourceInventory(ImportSourceKind::Dokploy, 'acme', '2026-12-05T11:00:00+00:00', [$project]));
    };
    $this->post(route('imports.answers', $run), ['questionId' => $question, 'choice' => 'check_again'])->assertSessionHasNoErrors();
    $run = ireStart($this, $run->refresh(), $owner);
    Projects::report($server);
    Projects::report($server);
    ireTick();

    $reach = ImportRuns::lease($server);
    expect(Backups::openTaskEnv($reach->spec->source->url->sealed, $keypair)['env'])->toBe(['SOURCE_URL' => 'postgresql://shop:source-db-password@198.51.100.20:6543/shop']);
});

test('Check again succeeds once the source’s IP allow list lets the server in (Render)', function (): void {
    [$team, $server, $keypair, $owner] = ImportRuns::team();
    $values = new SealedValues;
    $behindList = static function (SealedValues $values, array $allowList): SourceProject {
        $project = ImportRuns::shop($values);
        $project->environments[0]->databases[0]->access = new DataAccess(url: $values->seal('postgresql://shop:source-db-password@198.51.100.20:6543/shop'), public: false, unlock: DataUnlock::RenderIpAllowList, allowList: $allowList);

        return $project;
    };
    $run = ImportRuns::planning($team, $owner, [$behindList($values, ['198.51.100.0/24'])], values: $values);
    $question = 'reach_database:db-shop';
    expect($run->plan->question($question)?->unlock)->toBe(DataUnlock::RenderIpAllowList);

    // The list doesn't name the server's address yet: refused.
    $reader = FakeSourceReader::install(new FakeSourceReader(
        new SourceAccount('acme'),
        static fn (SealedValues $fresh): DiscoveryResult => DiscoveryResult::complete(new SourceInventory(ImportSourceKind::Render, 'acme', '2026-12-05T11:00:00+00:00', [$behindList($fresh, ['198.51.100.0/24'])])),
    ));
    $this->actingAs($owner)->post(route('imports.answers', $run), ['questionId' => $question, 'choice' => 'check_again'])->assertSessionHasErrors('choice');

    // The user added the server's public address ($server->public_ipv4) to the list.
    $reader->discover = static fn (SealedValues $fresh): DiscoveryResult => DiscoveryResult::complete(new SourceInventory(ImportSourceKind::Render, 'acme', '2026-12-05T11:00:00+00:00', [$behindList($fresh, ['198.51.100.0/24', "{$server->public_ipv4}/32"])]));
    $this->post(route('imports.answers', $run), ['questionId' => $question, 'choice' => 'check_again'])->assertSessionHasNoErrors();
    $run = ireStart($this, $run->refresh(), $owner);
    Projects::report($server);
    Projects::report($server);
    ireTick();

    $reach = ImportRuns::lease($server);
    expect(Backups::openTaskEnv($reach->spec->source->url->sealed, $keypair)['env'])->toBe(['SOURCE_URL' => 'postgresql://shop:source-db-password@198.51.100.20:6543/shop']);
});

test('a pasted link to a dump (heroku pg:backups:url) is copied as a remote file', function (): void {
    [$team, $server, $keypair, $owner] = ImportRuns::team();
    $values = new SealedValues;
    $run = ImportRuns::planning($team, $owner, [ImportRuns::shop($values, publicDatabase: false)], values: $values);
    $question = 'reach_database:db-shop';
    $link = 'https://xfrtu.s3.amazonaws.com/acme/2026-12-06/b001.dump?X-Amz-Signature=deadbeef';
    expect($run->plan->question($question)?->choices)->toContain(NeedsYouChoice::BackupLink);

    $this->actingAs($owner)->post(route('imports.answers', $run), ['questionId' => $question, 'choice' => 'backup_link', 'value' => 'http://files.example.com/b001.dump'])->assertSessionHasErrors('value');
    $this->post(route('imports.answers', $run), ['questionId' => $question, 'choice' => 'backup_link', 'value' => $link])->assertSessionHasNoErrors();

    $run->refresh();
    $item = collect($run->plan->data)->firstWhere('source', 'db-shop');
    expect($item->path)->toBe(DataPath::BackupLink)
        ->and($item->question)->toBeNull()
        ->and(json_encode($run->plan->toArray(), JSON_THROW_ON_ERROR))->not->toContain('X-Amz-Signature');

    $run = ireStart($this, $run, $owner);
    Projects::report($server);
    Projects::report($server);
    ireTick();

    $reach = ImportRuns::lease($server);
    expect($reach->spec->source->kind)->toBe('remote_file')
        ->and(Backups::openTaskEnv($reach->spec->source->url->sealed, $keypair)['env'])->toBe(['SOURCE_URL' => $link]);
});

test('an imported domain keeps its response headers, and the cutover shows the source’s DNS records', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    $values = new SealedValues;
    $project = ImportRuns::shop($values);
    $project->environments[0]->services[0]->domains = [new SourceDomain('shop.example.com', dnsAtSource: true, headers: ['X-Frame-Options' => 'DENY', 'Permissions-Policy' => 'camera=()'], sourceRecords: ['ALIAS @ cname.vercel-dns-017.com', 'MX @ mx1.mail.example'])];
    $run = ireStart($this, ImportRuns::planning($team, $owner, [$project], values: $values), $owner);

    $domain = Domain::query()->where('hostname', 'shop.example.com')->sole();
    expect(ireItems($run)['domain']->status)->toBe(ImportItemStatus::Done)
        ->and(array_map(static fn (DomainHeaderData $header): array => [$header->name, $header->value], $domain->headers?->all() ?? []))->toBe([['X-Frame-Options', 'DENY'], ['Permissions-Policy', 'camera=()']]);

    $this->get(route('imports.cutover', $run))->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->where('domains.0.dnsAtSource', true)
        // Only the records launchroom's replace; mail stays.
        ->where('domains.0.sourceRecords', ['ALIAS @ cname.vercel-dns-017.com']));
});

test('Retry after a failed deploy deploys again only what failed', function (): void {
    [$team, $server, $keypair, $owner] = ImportRuns::team();
    $run = ireStart($this, ImportRuns::planning($team, $owner), $owner);
    ireCopy($server, $keypair);
    ireTick();

    $project = ireItems($run)['project'];
    $first = Deployment::query()->whereIn('id', $project->state->deployments)->get();
    expect($first)->not->toBeEmpty();
    Deployment::query()->whereKey($first[0]->id)->update(['status' => DeploymentStatus::Failed->value, 'failure_message' => 'The container exited with code 0 before it became healthy.']);
    $before = Deployment::query()->where('service_instance_id', $first[0]->service_instance_id)->count();
    ireTick();
    expect(ireItems($run)['project']->status)->toBe(ImportItemStatus::Failed);

    $this->actingAs($owner)->post(route('imports.items.retry', [$run, ireItems($run)['project']]))->assertSessionHasNoErrors();
    ireTick();

    $retried = ireItems($run)['project'];
    expect($retried->status)->not->toBe(ImportItemStatus::Failed)
        ->and($retried->state->deployments)->not->toContain($first[0]->id)
        ->and(Deployment::query()->where('service_instance_id', $first[0]->service_instance_id)->count())->toBe($before + 1);
});

test('a database the user chose to start empty says so, never that it is a cache', function (): void {
    [$team, $server, , $owner] = ImportRuns::team();
    $values = new SealedValues;
    $run = ImportRuns::planning($team, $owner, [ImportRuns::shop($values, publicDatabase: false)], values: $values);
    $this->actingAs($owner)->post(route('imports.answers', $run), ['questionId' => 'reach_database:db-shop', 'choice' => 'start_empty'])->assertSessionHasNoErrors();
    $run = ireStart($this, $run->refresh(), $owner);
    Projects::report($server);
    Projects::report($server);
    ireTick(2);

    expect(ireItems($run)['database']->message)->toBe('Starts empty, as you chose.');
});

test('a Compose stack imported before counts as imported on the next run', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    $values = new SealedValues;
    $stack = new SourceService(ref: 'cmp-tools', name: 'tools-stack', kind: SourceServiceKind::Compose,
        compose: new SourceCompose($values->seal("services:\n  app:\n    image: traefik/whoami:v1.11.0\n")));
    $project = ImportInventories::project('prj-tools', 'tools', [$stack]);
    $first = ImportRuns::planning($team, $owner, [$project], values: $values);
    expect(collect($first->plan->services)->firstWhere('ref', 'cmp-tools')->status)->toBe(PlannedServiceStatus::Ready);

    $service = Projects::image(Projects::create($team, 'Tools old'), 'app');
    $service->forceFill(['imported_from' => new BlueprintOrigin(ImportSourceKind::Dokploy, 'prj-tools', 'cmp-tools#app', 'https://panel.example.com')])->save();
    $second = ImportRuns::planning($team, $owner, [$project], values: $values);

    expect(collect($second->plan->services)->firstWhere('ref', 'cmp-tools')->status)->toBe(PlannedServiceStatus::AlreadyImported);
});
