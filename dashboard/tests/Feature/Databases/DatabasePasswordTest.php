<?php

declare(strict_types=1);

use App\Actions\Connections\CreateConnection;
use App\Actions\Crypto\RotateProjectKey;
use App\Actions\Daemons\RequeueExpiredLeases;
use App\Actions\Databases\AdvanceDatabasePasswords;
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Deployments\RedeployService;
use App\Actions\Deployments\SweepDeployments;
use App\Actions\Deployments\UndoSettingsChange;
use App\Actions\Environments\CreateEnvironment;
use App\Actions\Environments\DiscardChanges;
use App\Actions\Servers\AdvanceServerReplacements;
use App\Actions\Servers\ReplaceServer;
use App\Actions\Services\UpdateServiceSettings;
use App\Data\Audit\AuditActor;
use App\Data\Environments\CreateEnvironmentData;
use App\Data\Moves\ServerMoveOptionsData;
use App\Data\Moves\StartedMovePlanData;
use App\Data\Protocol\V1\TaskCompletion;
use App\Data\Protocol\V1\Tasks\DbPasswordSpec;
use App\Data\Services\UpdateServiceSettingsData;
use App\Data\Variables\VariableTargetRow;
use App\Enums\Backups\BackupSubject;
use App\Enums\Backups\RestoreMode;
use App\Enums\Backups\RestoreRunStatus;
use App\Enums\ConnectionMode;
use App\Enums\ConnectionStyle;
use App\Enums\DaemonFeature;
use App\Enums\Databases\DatabasePasswordStatus;
use App\Enums\Databases\PasswordRefusal;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentTrigger;
use App\Enums\ServerStatus;
use App\Enums\TeamRole;
use App\Enums\VariableType;
use App\Models\AuditEvent;
use App\Models\Backups\RestoreRun;
use App\Models\DaemonTask;
use App\Models\Databases\DatabasePasswordRun;
use App\Models\Deployment;
use App\Models\Moves\ServerMove;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\Variable;
use App\Queries\CurrentEnvironmentSpec;
use App\Queries\RollbackPreview;
use App\Queries\SettingsUndo;
use App\Services\Backups\PointInTimeRecovery;
use App\Services\Crypto\ProjectKeyring;
use App\Services\Databases\PasswordEnv;
use App\Services\Databases\PasswordVault;
use App\Services\Deployments\DeploymentFactory;
use App\Services\Moves\MovePlanner;
use App\Services\Storage\StorageMovePlan;
use App\Services\Variables\VariableStore;
use App\Support\Changes\SpecDiff;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Tests\Support\Backups;
use Tests\Support\FakeDaemon;
use Tests\Support\Projects;
use Tests\Support\ProtocolSchemas;

/*
| Changing a managed database's password (D180, docs/14 §20): the order of
| engine, variable and restarts, every way it can stop halfway, rollbacks to
| a deployment with the old one, the refusals, and that no password leaves.
*/

beforeEach(function (): void {
    Projects::useTestKek();
});

/**
 * A running database with a connected web app and a site that has nothing
 * to do with it.
 *
 * @return object{team: Team, server: Server, keypair: string, daemon: FakeDaemon, db: ServiceInstance, web: ServiceInstance, site: ServiceInstance}
 */
function dpwWorld(string $engine = 'postgres', string $version = '17'): object
{
    $team = Team::factory()->create();
    [$server, $keypair] = Projects::server($team);
    $seed = random_bytes(32);
    $server->forceFill([
        'signing_public_key' => Server::factory()->withSigningSeed($seed)->make()->signing_public_key,
        'daemon_features' => [DaemonFeature::DbPassword->value],
    ])->save();
    $project = Projects::create($team, 'shop-'.bin2hex(random_bytes(3)));
    $database = Projects::database($project, $engine, $version, 'db');
    $web = Projects::image($project);
    $site = Projects::image($project, 'site');
    resolve(CreateConnection::class)->handle($web, $database, ConnectionMode::Private, ConnectionStyle::Url, null, AuditActor::system());
    $environment = $project->production()->sole();
    resolve(DeployEnvironment::class)->handle($environment, null, AuditActor::system());
    Projects::report($server);
    Projects::report($server);
    $instance = static fn (int $service): ServiceInstance => ServiceInstance::query()->where('service_id', $service)->where('environment_id', $environment->id)->sole();
    $world = (object) [
        'team' => $team, 'server' => $server->refresh(), 'keypair' => $keypair, 'daemon' => new FakeDaemon($seed)->as($server->public_id),
        'db' => $instance($database->id), 'web' => $instance($web->id), 'site' => $instance($site->id),
    ];
    expect($world->db->active_deployment_id)->not->toBeNull()->and($world->web->active_deployment_id)->not->toBeNull();

    return $world;
}

function dpwAdvance(): void
{
    resolve(AdvanceDatabasePasswords::class)->handle();
}

function dpwStart(object $world): DatabasePasswordRun
{
    test()->actingAs(memberOf($world->team, TeamRole::Developer))->postJson(route('transfers.services.password.store', $world->db))->assertSuccessful();

    return DatabasePasswordRun::query()->where('service_instance_id', $world->db->id)->latest('id')->firstOrFail();
}

/**
 * The server takes the open task and answers it.
 *
 * @return array{password: string, other: string, keepOther: bool}
 */
function dpwTask(object $world, string $outcome = 'succeeded', ?string $refusal = null): array
{
    dpwAdvance();
    $leased = $world->daemon->send(test()->target, 'POST', '/daemon/v1/tasks/lease', ['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 4, 'types' => ['db_password']])->assertOk();
    expect(ProtocolSchemas::errors('task-lease', (string) $leased->getContent()))->toBe([]);
    $task = $leased->json('tasks.0');
    expect($task)->not->toBeNull();
    $open = static function (string $field) use ($task, $world): string {
        $plain = json_decode((string) sodium_crypto_box_seal_open((string) base64_decode((string) $task['spec'][$field]['sealed'], true), $world->keypair), true, 8, JSON_THROW_ON_ERROR);
        expect($plain['purpose'])->toBe($field === 'password' ? 'db_password' : 'db_password_other')->and($plain['taskId'])->toBe($task['id']);

        return $plain['token'];
    };
    $world->daemon->send(test()->target, 'POST', "/daemon/v1/tasks/{$task['id']}/complete", [
        'apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskCompletion', 'attempt' => $task['attempt'], 'outcome' => $outcome,
        ...($outcome === 'failed' ? ['error' => 'the connection was lost'] : []),
        ...($outcome === 'succeeded' || $refusal !== null ? ['dbPassword' => ['otherValid' => $task['spec']['keepOther'] ?? false, ...($refusal === null ? [] : ['refusal' => $refusal])]] : []),
    ], ['Idempotency-Key' => $task['id'].':1'])->assertNoContent();
    $sealed = ['password' => $open('password'), 'other' => $open('other'), 'keepOther' => $task['spec']['keepOther'] ?? false];
    dpwAdvance();

    return $sealed;
}

/** What $instance runs with. @return array<string, string> */
function dpwEnv(ServiceInstance $instance): array
{
    $deployment = $instance->refresh()->activeDeployment()->firstOrFail();

    return resolve(ProjectKeyring::class)->decryptSnapshot($instance->environment->project, $deployment->public_id, (string) $deployment->env_snapshot);
}

function dpwApplied(ServiceInstance $database): string
{
    return (string) resolve(PasswordEnv::class)->applied(ServiceInstance::query()->findOrFail($database->id));
}

/** Containers come up and the run goes on, until nothing moves. */
function dpwSettle(object $world, int $rounds = 4): void
{
    for ($i = 0; $i < $rounds; $i++) {
        Projects::report($world->server);
        dpwAdvance();
    }
}

/** @return list<string> */
function dpwRestarted(object $world): array
{
    return Deployment::query()->where('trigger', DeploymentTrigger::Restart->value)->with('serviceInstance.service')->orderBy('id')->get()
        ->map(static fn (Deployment $deployment): string => $deployment->serviceInstance->service->name)->all();
}

/** The next deployment of $instance fails its health check. */
function dpwFail(object $world, ServiceInstance $instance): void
{
    $deployment = Deployment::query()->where('service_instance_id', $instance->id)->latest('id')->firstOrFail();
    expect($deployment->trigger)->toBe(DeploymentTrigger::Restart);
    $placement = static fn (): ?Placement => Placement::query()->where('deployment_id', $deployment->id)->first();

    if (! $placement() instanceof Placement) {
        Projects::report($world->server); // a database's old container stops first
    }

    $new = $placement()?->workload_id;
    Projects::report($world->server, phases: [$new => 'failed'], messages: [$new => 'It never became healthy']);
    expect($deployment->refresh()->status)->toBe(DeploymentStatus::Failed);
    dpwAdvance();
}

test('the Go fixtures decode into the PHP mirrors', function (): void {
    $read = static fn (string $name): array => json_decode((string) file_get_contents(ProtocolSchemas::root()."/fixtures/v1/{$name}.json"), true, 64, JSON_THROW_ON_ERROR);

    expect(TaskCompletion::validateAndCreate($read('task-completion.db-password'))->results->dbPassword?->refusal)->toBeNull()
        ->and(TaskCompletion::validateAndCreate($read('task-completion.db-password-refused'))->results->dbPassword?->refusal)->toBe(PasswordRefusal::LoginRefused);

    foreach ($read('task-lease.db-password')['tasks'] as $task) {
        expect(DbPasswordSpec::from($task['spec'])->toProtocol())->toEqual($task['spec']);
    }
});

test('the engine, the variable and only the services that use it get the new password', function (): void {
    $world = dpwWorld();
    $old = dpwApplied($world->db);
    $run = dpwStart($world);

    // Nothing but the run knows it before the server answered.
    expect(dpwApplied($world->db))->toBe($old)->and($run->status)->toBe(DatabasePasswordStatus::Changing);
    $sealed = dpwTask($world);
    $new = $sealed['password'];

    expect($sealed['other'])->toBe($old)->and($sealed['keepOther'])->toBeFalse()->and($new)->toMatch('/^[A-Za-z0-9]{32}$/')->not->toBe($old)
        ->and(dpwApplied($world->db))->toBe($new)
        ->and($run->refresh()->status)->toBe(DatabasePasswordStatus::Restarting)
        // The database waits for the apps.
        ->and(dpwRestarted($world))->toBe(['web']);

    dpwSettle($world);

    expect($run->refresh()->status)->toBe(DatabasePasswordStatus::Succeeded)
        ->and(dpwRestarted($world))->toBe(['web', 'db'])
        ->and(dpwEnv($world->web)['DATABASE_URL'])->toContain(":{$new}@")
        ->and(dpwEnv($world->db)['POSTGRES_PASSWORD'])->toBe($new);

    // Nothing is left staged, and the next deploy has it too.
    $environment = $world->db->environment()->with('lastAppliedRevision')->sole();
    expect(SpecDiff::between($environment->lastAppliedRevision->spec, resolve(CurrentEnvironmentSpec::class)->get($environment))->items)->toBe([]);

    // Only the password that no longer works stays with the run.
    $vault = resolve(PasswordVault::class);
    expect($vault->open($run))->toBeNull()->and($vault->retired($run))->toBe($old);
});

test('no password is in an answer, an audit entry or a stored task', function (): void {
    $world = dpwWorld();
    $old = dpwApplied($world->db);
    dpwStart($world);
    $new = dpwTask($world)['password'];
    $answers = $this->getJson(route('transfers.services.password.show', $world->db))->assertOk()->getContent();
    dpwSettle($world);
    $answers .= $this->getJson(route('transfers.services.password.show', $world->db))->assertOk()->getContent();
    $stored = json_encode([AuditEvent::query()->get()->toArray(), DaemonTask::query()->get()->toArray(), DB::table('database_password_runs')->get()->all(), DB::table('environment_revisions')->get()->all()], JSON_THROW_ON_ERROR);

    foreach ([$old, $new] as $password) {
        expect($answers)->not->toContain($password)->and($stored)->not->toContain($password);
    }

    expect(AuditEvent::query()->where('action', 'like', 'database.password_%')->orderBy('id')->pluck('action')->map->value->all())
        ->toBe(['database.password_change_started', 'database.password_change_finished']);
});

test('MySQL and MariaDB keep both passwords until everything restarted', function (string $engine, string $version, string $key): void {
    $world = dpwWorld($engine, $version);
    $run = dpwStart($world);
    $first = dpwTask($world);
    expect($first['keepOther'])->toBeTrue();
    dpwSettle($world);

    expect($run->refresh()->status)->toBe(DatabasePasswordStatus::Finishing);
    $last = dpwTask($world);

    expect($last)->toBe([...$first, 'keepOther' => false])
        ->and($run->refresh()->status)->toBe(DatabasePasswordStatus::Succeeded)
        ->and(dpwEnv($world->db)[$key])->toBe($first['password']);
})->with([['mysql', '8.4', 'MYSQL_PASSWORD'], ['mariadb', '11.8', 'MARIADB_PASSWORD']]);

test('Redis forgets the old password with its restart, ClickHouse restarts first', function (): void {
    $redis = dpwWorld('redis', '7');
    $run = dpwStart($redis);
    expect(dpwTask($redis)['keepOther'])->toBeTrue();
    dpwSettle($redis);
    expect($run->refresh()->status)->toBe(DatabasePasswordStatus::Succeeded)->and(dpwRestarted($redis))->toBe(['web', 'db']);

    Deployment::query()->where('trigger', DeploymentTrigger::Restart->value)->update(['trigger' => DeploymentTrigger::Manual->value]);
    $clickhouse = dpwWorld('clickhouse', (string) array_key_first(config()->array('launchroom.database_engines.clickhouse.images')));
    // It needs nothing from the server's launchroomd.
    $clickhouse->server->forceFill(['daemon_features' => []])->save();
    $run = dpwStart($clickhouse);
    dpwAdvance();
    expect(DaemonTask::query()->where('type', 'db_password')->where('server_id', $clickhouse->server->id)->exists())->toBeFalse();
    dpwSettle($clickhouse);
    expect($run->refresh()->status)->toBe(DatabasePasswordStatus::Succeeded)->and(dpwRestarted($clickhouse))->toBe(['db', 'web']);
});

test('a refusal changes nothing', function (): void {
    $world = dpwWorld();
    $old = dpwApplied($world->db);
    $run = dpwStart($world);
    dpwTask($world, 'failed', 'login_refused');

    expect($run->refresh()->status)->toBe(DatabasePasswordStatus::Failed)
        ->and($run->error)->toContain('POSTGRES_PASSWORD')
        ->and($run->passwords)->toBeNull()
        ->and(dpwApplied($world->db))->toBe($old)
        ->and(dpwRestarted($world))->toBe([]);
    dpwStart($world);
});

test('a lost answer is asked again, then the old password is set before the run ends', function (): void {
    $world = dpwWorld();
    $old = dpwApplied($world->db);
    $run = dpwStart($world);

    foreach (range(1, 3) as $attempt) {
        expect(dpwTask($world, 'failed')['other'])->toBe($old);
    }

    expect($run->refresh()->status)->toBe(DatabasePasswordStatus::Changing)->and($run->restoring)->toBeTrue();
    $back = dpwTask($world);

    expect($back['password'])->toBe($old)->and($back['keepOther'])->toBeFalse()
        ->and($run->refresh()->status)->toBe(DatabasePasswordStatus::Failed)
        ->and($run->error)->toContain('the connection was lost')
        ->and(dpwApplied($world->db))->toBe($old)
        ->and(dpwRestarted($world))->toBe([]);
});

/** Every container of the database is $phase. */
function dpwPhase(object $world, string $phase): void
{
    Placement::query()->where('service_instance_id', $world->db->id)->update(['phase' => $phase]);
}

/**
 * One thing that can happen to the open task or the database.
 *
 * @param  list<string>  $accepted  the passwords the engine may accept, changed as an engine would
 */
function dpwEvent(object $world, string $event, array &$accepted): void
{
    if ($event === 'gone' || $event === 'died') {
        // Down for longer than anyone waits, then back.
        dpwAdvance();
        dpwPhase($world, 'failed');

        if ($event === 'died') {
            dpwEvent($world, 'lost', $accepted);
        }

        foreach (range(1, 6) as $minute) {
            test()->travel(1)->minutes();
            dpwAdvance();
        }

        dpwPhase($world, 'healthy');

        return;
    }

    dpwAdvance();

    if ($event === 'silent') {
        test()->travel(3)->minutes();
        dpwAdvance();

        return;
    }

    if ($event === 'restarted') {
        dpwSettle($world, 2);

        return;
    }

    $leased = $world->daemon->send(test()->target, 'POST', '/daemon/v1/tasks/lease', ['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 4, 'types' => ['db_password']])->assertOk();
    $task = $leased->json('tasks.0');

    if ($task === null) {
        return;
    }

    $wanted = json_decode((string) sodium_crypto_box_seal_open((string) base64_decode((string) $task['spec']['password']['sealed'], true), $world->keypair), true, 8, JSON_THROW_ON_ERROR)['token'];

    if ($event === 'expired') {
        $accepted = array_values(array_unique([...$accepted, $wanted]));
        test()->travel(30)->minutes();
        resolve(RequeueExpiredLeases::class)->handle();
        dpwAdvance();

        return;
    }

    $world->daemon->send(test()->target, 'POST', "/daemon/v1/tasks/{$task['id']}/complete", [
        'apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskCompletion', 'attempt' => $task['attempt'], 'outcome' => $event === 'done' ? 'succeeded' : 'failed',
        ...($event === 'done' ? [] : ['error' => 'the connection was lost']),
        ...($event === 'lost' ? [] : ['dbPassword' => ['otherValid' => false, ...($event === 'done' ? [] : ['refusal' => 'login_refused'])]]),
    ], ['Idempotency-Key' => $task['id'].':1'])->assertNoContent();
    $accepted = match ($event) {
        'done' => [$wanted],
        'lost' => array_values(array_unique([...$accepted, $wanted])),
        default => $accepted,
    };
    dpwAdvance();
}

test('both passwords stay stored until it is proven which one the engine accepts', function (string $engine, string $version, array $before): void {
    $world = dpwWorld($engine, $version);
    $run = dpwStart($world);
    $accepted = [dpwApplied($world->db)];

    foreach ($before as $event) {
        dpwEvent($world, $event, $accepted);
    }

    $checked = 0;
    $walk = function (array $path, array $accepted, int $depth) use (&$walk, &$checked, $world, $run): void {
        foreach (['done', 'lost', 'expired', 'refused', 'silent', 'gone', 'died', 'restarted'] as $event) {
            DB::beginTransaction();
            $now = now()->toImmutable();
            $after = $accepted;
            dpwEvent($world, $event, $after);
            $run->refresh();
            $names = implode(', ', [...$path, $event]);

            if (resolve(PasswordVault::class)->open($run) === null) {
                // The one password left is the variable's.
                expect($run->status->isTerminal())->toBeTrue($names)
                    ->and($after)->toBe([dpwApplied($world->db)], "{$names}: ended as {$run->status->value}");
            } elseif ($depth > 1) {
                $walk([...$path, $event], $after, $depth - 1);
            }

            $checked++;
            DB::rollBack();
            test()->travelTo($now);
        }
    };
    $walk($before, $accepted, 3);
    expect($checked)->toBeGreaterThan(100);
})->with([
    'from the start' => ['postgres', '17', []],
    'after two lost answers' => ['postgres', '17', ['lost', 'lost']],
    'Redis, on the way back' => ['redis', '7', ['lost', 'gone']],
]);

test('a database that went away after the change was sent keeps both passwords', function (): void {
    $world = dpwWorld();
    $old = dpwApplied($world->db);
    $run = dpwStart($world);
    dpwAdvance();
    dpwPhase($world, 'failed');
    $new = dpwTask($world, 'failed')['password'];

    // It has a moment to come back first.
    expect($run->refresh()->status)->toBe(DatabasePasswordStatus::Changing)->and($run->restoring)->toBeFalse();

    foreach (range(1, 6) as $minute) {
        $this->travel(1)->minutes();
        dpwAdvance();
    }

    $kept = resolve(PasswordVault::class)->open($run->refresh());
    expect($run->status)->toBe(DatabasePasswordStatus::Attention)
        ->and([$kept?->target, $kept?->other])->toBe([$old, $new]);

    dpwPhase($world, 'healthy');
    $this->postJson(route('transfers.services.password.continue', $world->db), ['putBack' => false])->assertSuccessful();
    expect(dpwTask($world)['password'])->toBe($old)->and($run->refresh()->status)->toBe(DatabasePasswordStatus::Failed)->and(dpwApplied($world->db))->toBe($old);
});

test('a server that doesn’t answer ends the change', function (): void {
    $world = dpwWorld();
    $run = dpwStart($world);
    dpwAdvance();
    $this->travel(3)->minutes();
    dpwAdvance();

    expect($run->refresh()->status)->toBe(DatabasePasswordStatus::Failed)
        ->and(DaemonTask::query()->where('type', 'db_password')->sole()->status->value)->toBe('cancelled');
});

test('an app that doesn’t restart stops the change with both ways open', function (bool $putBack): void {
    $world = dpwWorld();
    $old = dpwApplied($world->db);
    $run = dpwStart($world);
    $new = dpwTask($world)['password'];
    dpwFail($world, $world->web);
    dpwSettle($world);

    expect($run->refresh()->status)->toBe(DatabasePasswordStatus::Attention)->and($run->error)->toContain('web didn’t restart: ');
    $this->getJson(route('transfers.services.password.show', $world->db))->assertOk()
        ->assertJsonPath('run.status', 'attention')->assertJsonPath('run.canPutBack', true)
        ->assertJsonPath('run.services.0.state', 'failed')->assertJsonPath('run.services.1.state', 'done');
    // Nothing else starts on the database meanwhile.
    $this->postJson(route('transfers.services.password.store', $world->db))->assertStatus(409);
    expect(DatabasePasswordRun::blocks($world->db->id, 'Restore'))->toContain('Restore once');

    $this->postJson(route('transfers.services.password.continue', $world->db), ['putBack' => $putBack])->assertSuccessful();
    $again = dpwTask($world);
    dpwSettle($world);
    $valid = $putBack ? $old : $new;

    expect($again['password'])->toBe($valid)
        ->and($run->refresh()->status)->toBe($putBack ? DatabasePasswordStatus::PutBack : DatabasePasswordStatus::Succeeded)
        ->and(dpwApplied($world->db))->toBe($valid)
        ->and(dpwEnv($world->web)['DATABASE_URL'])->toContain(":{$valid}@")
        ->and(dpwEnv($world->db)['POSTGRES_PASSWORD'])->toBe($valid);
})->with(['try again' => false, 'put back' => true]);

test('the database restarts although an app failed', function (string $engine, string $version, string $key): void {
    $world = dpwWorld($engine, $version);
    $run = dpwStart($world);
    $new = dpwTask($world)['password'];
    dpwFail($world, $world->web);
    expect($run->refresh()->status)->toBe(DatabasePasswordStatus::Restarting);
    Projects::report($world->server);
    Projects::report($world->server);

    if ($engine === 'redis') {
        // Its new container only knows the new password: web still needs the old one.
        expect(dpwTask($world))->toMatchArray(['password' => $new, 'keepOther' => true]);
    }

    dpwAdvance();
    expect(dpwEnv($world->db)[$key])->toBe($new)
        ->and($run->refresh()->status)->toBe(DatabasePasswordStatus::Attention)
        ->and($run->error)->toContain('web didn’t restart: ')
        ->and(resolve(PasswordVault::class)->open($run))->not->toBeNull();
})->with([['redis', '7', 'REDIS_PASSWORD'], ['mongodb', '7.0', 'MONGO_INITDB_ROOT_PASSWORD'], ['mysql', '8.4', 'MYSQL_PASSWORD']]);

test('a database that doesn’t restart gets the change once more, then someone decides', function (): void {
    $world = dpwWorld('redis', '7');
    $run = dpwStart($world);
    dpwTask($world);

    // The app restarts first.
    for ($i = 0; $i < 5 && ! in_array('db', dpwRestarted($world), true); $i++) {
        Projects::report($world->server);
        dpwAdvance();
    }

    dpwFail($world, $world->db);
    // Its old container came back with the old password only.
    expect($run->refresh()->status)->toBe(DatabasePasswordStatus::Changing);
    Projects::report($world->server);
    $new = dpwTask($world)['password'];
    dpwFail($world, $world->db);

    // The app runs with the new password, which the old container has to know.
    expect($run->refresh()->status)->toBe(DatabasePasswordStatus::Restarting);
    Projects::report($world->server);
    expect(dpwTask($world))->toMatchArray(['password' => $new, 'keepOther' => true])
        ->and($run->refresh()->status)->toBe(DatabasePasswordStatus::Attention)->and($run->error)->toContain('db didn’t restart');
});

test('a change goes on after the project’s key was rotated in between', function (): void {
    $world = dpwWorld();
    $run = dpwStart($world);
    $counts = resolve(RotateProjectKey::class)->handle($world->db->environment->project, prune: true);
    expect($counts['databasePasswords'])->toBe(1)->and($counts['pruned'])->toBe(1);
    $new = dpwTask($world)['password'];
    dpwSettle($world);

    expect($run->refresh()->status)->toBe(DatabasePasswordStatus::Succeeded)->and(dpwEnv($world->web)['DATABASE_URL'])->toContain(":{$new}@");
});

test('running an earlier deployment again uses the current password', function (): void {
    $world = dpwWorld();
    $before = $world->web->activeDeployment()->sole();
    dpwStart($world);
    dpwTask($world);
    dpwSettle($world);
    dpwStart($world);
    $newest = dpwTask($world)['password'];
    dpwSettle($world);

    // Two changes later, also after the project's key was rotated.
    resolve(RotateProjectKey::class)->handle($world->db->environment->project);
    $rollback = DB::transaction(fn (): Deployment => resolve(DeploymentFactory::class)->rerun($before->refresh(), DeploymentTrigger::Rollback, null, rollback: true));
    $env = resolve(ProjectKeyring::class)->decryptSnapshot($world->db->environment->project, $rollback->public_id, (string) $rollback->env_snapshot);

    expect($env['DATABASE_URL'])->toContain(":{$newest}@");
});

test('one row for several environments is split, the others keep their password', function (): void {
    $world = dpwWorld();
    $project = $world->db->environment->project;
    $staging = resolve(CreateEnvironment::class)->handle($project, new CreateEnvironmentData('Staging'), null, AuditActor::system());
    $row = Variable::query()->where('service_id', $world->db->service_id)->where('key', 'POSTGRES_PASSWORD')->whereHas('targets', fn (Builder $q) => $q->where('environment_id', $world->db->environment_id))->sole();
    $row->targets()->create(['environment_id' => $staging->id, 'all_previews' => false]);
    $old = dpwApplied($world->db);
    dpwStart($world);
    $new = dpwTask($world)['password'];

    expect(dpwApplied($world->db))->toBe($new)
        ->and($row->refresh()->targets()->pluck('environment_id')->all())->toBe([$staging->id])
        ->and(resolve(VariableStore::class)->plaintext($project, $row))->toBe($old)
        ->and(Variable::query()->where('service_id', $world->db->service_id)->where('key', 'POSTGRES_PASSWORD')->whereHas('targets', fn (Builder $q) => $q->where('environment_id', $world->db->environment_id))->sole()->generator)->toBe($row->generator);
});

test('a rollback warns about other secrets that go back, not about the changed password', function (): void {
    $world = dpwWorld();
    $project = $world->db->environment->project;
    $store = resolve(VariableStore::class);
    $deploy = function () use ($world): void {
        resolve(DeployEnvironment::class)->handle($world->db->environment->refresh(), null, AuditActor::system());
        dpwSettle($world);
    };
    $secret = $store->write($project, fn (): Variable => $store->create($project, $world->web->service, 'STRIPE_KEY', 'sk_old', VariableType::Secret, [VariableTargetRow::environment($world->db->environment_id)]));
    $deploy();
    $web = $world->web->refresh()->activeDeployment()->sole();
    $db = $world->db->refresh()->activeDeployment()->sole();

    dpwStart($world);
    dpwTask($world);
    // The variable has it, web still runs with the one from before.
    expect(resolve(RollbackPreview::class)->for($web->fresh())->secrets)->toBe([]);
    dpwSettle($world);
    $store->write($project, fn () => $store->updateValue($project, $secret->refresh(), 'sk_new'));
    $deploy();
    resolve(RedeployService::class)->handle($world->db->refresh(), null, null, AuditActor::system());
    dpwSettle($world);

    expect(dpwEnv($world->web)['STRIPE_KEY'])->toBe('sk_new')
        ->and(resolve(RollbackPreview::class)->for($web->fresh())->secrets)->toBe(['STRIPE_KEY']);
    $preview = resolve(RollbackPreview::class)->for($db->fresh());
    expect($preview->secrets)->toBe([])->and($preview->items)->toBe([]);
});

test('undoing or reverting keeps the changed password', function (bool $split, bool $undo): void {
    $world = dpwWorld();
    $environment = $world->db->environment;
    $before = $environment->lastAppliedRevision()->sole();

    if ($split) {
        $staging = resolve(CreateEnvironment::class)->handle($environment->project, new CreateEnvironmentData('Staging'), null, AuditActor::system());
        Variable::query()->where('service_id', $world->db->service_id)->where('key', 'POSTGRES_PASSWORD')->whereHas('targets', fn (Builder $q) => $q->where('environment_id', $environment->id))->sole()
            ->targets()->create(['environment_id' => $staging->id, 'all_previews' => false]);
    }

    dpwStart($world);
    $new = dpwTask($world)['password'];
    dpwSettle($world);
    $instance = $world->db->refresh();
    $drain = $instance->deploy->drainSeconds;
    resolve(UpdateServiceSettings::class)->handle($instance, UpdateServiceSettingsData::from(['deploy' => [...$instance->deploy->toArray(), 'drainSeconds' => 25]]));
    resolve(DeployEnvironment::class)->handle($environment->refresh(), null, AuditActor::system());

    if ($undo) {
        $failed = Deployment::query()->where('service_instance_id', $instance->id)->latest('id')->firstOrFail();
        $failed->forceFill(['status' => DeploymentStatus::Failed])->save();
        expect(array_column(resolve(SettingsUndo::class)->for($failed)->items ?? [], 'path'))->toBe(["services.{$instance->service->public_id}.deploy.drainSeconds"]);
        resolve(UndoSettingsChange::class)->handle($failed, memberOf($world->team, TeamRole::Developer), AuditActor::system());
    } else {
        resolve(DiscardChanges::class)->handle($environment->refresh(), null, AuditActor::system(), $before);
        resolve(DeployEnvironment::class)->handle($environment->refresh(), null, AuditActor::system());
    }

    expect(dpwApplied($world->db))->toBe($new)
        ->and($world->db->refresh()->deploy->drainSeconds)->toBe($drain);
})->with([
    'undo' => [false, true], 'undo, split variable' => [true, true],
    'revert' => [false, false], 'revert, split variable' => [true, false],
]);

test('a replay sets the new password while the database still waits for its restart', function (): void {
    $world = dpwWorld();
    dpwStart($world);
    $new = dpwTask($world)['password'];

    expect(dpwEnv($world->db)['POSTGRES_PASSWORD'])->not->toBe($new)
        ->and(resolve(PointInTimeRecovery::class)->postgresEnv($world->db->refresh())['POSTGRES_PASSWORD'] ?? null)->toBe($new);
});

test('the dialog names what restarts and where the password was pasted', function (): void {
    $world = dpwWorld();
    $password = dpwApplied($world->db);
    $other = Projects::create($world->team, 'Reports');
    $job = Projects::image($other, 'job');
    resolve(VariableStore::class)->write($other, fn () => resolve(VariableStore::class)->create($other, $job, 'SHOP_DB', "postgresql://app:{$password}@db.example.com/app", VariableType::Secret, [VariableTargetRow::environment($other->production()->sole()->id)]));

    $this->actingAs(memberOf($world->team, TeamRole::Developer))->getJson(route('transfers.services.password.show', $world->db))->assertOk()
        ->assertJsonPath('unavailable', null)->assertJsonPath('mode', 'single')->assertJsonPath('run', null)
        ->assertJsonPath('restarts.*.name', ['web'])
        ->assertJsonPath('pasted.0.key', 'SHOP_DB')->assertJsonPath('pasted.0.projectName', 'Reports')->assertJsonCount(1, 'pasted');
});

test('it says why the password can’t be changed', function (Closure $given, string $message): void {
    $world = dpwWorld();
    $given($world);
    $this->actingAs(memberOf($world->team, TeamRole::Owner));

    expect($this->getJson(route('transfers.services.password.show', $world->db))->assertOk()->json('unavailable'))->toContain($message);
    $this->postJson(route('transfers.services.password.store', $world->db))->assertClientError();
    expect(DatabasePasswordRun::query()->count())->toBe(0);
})->with([
    'an older server' => [fn (object $w) => $w->server->forceFill(['daemon_features' => []])->save(), 'in Settings → Updates to change database passwords'],
    'an offline server' => [fn (object $w) => $w->server->forceFill(['status' => 'offline'])->save(), 'is offline'],
    'a stopped database' => [fn (object $w) => $w->db->forceFill(['stopped_at' => now()])->save(), 'is stopped'],
    'a running deployment' => [fn (object $w) => DB::transaction(fn () => resolve(DeploymentFactory::class)->rerun($w->web->activeDeployment()->sole(), DeploymentTrigger::Restart, null)), 'A deployment of web is in progress'],
    'an image that is gone' => [fn (object $w) => $w->web->activeDeployment()->update(['image_pruned_at' => now()]), 'no longer stored'],
    'a staged password' => [function (object $w): void {
        $store = resolve(VariableStore::class);
        $row = Variable::query()->where('service_id', $w->db->service_id)->where('key', 'POSTGRES_PASSWORD')->sole();
        $store->write($row->project, fn () => $store->updateValue($row->project, $row, 'something-else'));
    }, 'isn’t deployed'],
]);

test('it needs the permissions to write variables and to deploy, and an engine that can', function (): void {
    $world = dpwWorld();
    $this->actingAs(memberOf($world->team, TeamRole::Viewer))->getJson(route('transfers.services.password.show', $world->db))->assertForbidden();
    $this->postJson(route('transfers.services.password.store', $world->db))->assertForbidden();
    $this->postJson(route('transfers.services.password.continue', $world->db), ['putBack' => true])->assertForbidden();
    $this->actingAs(memberOf(Team::factory()->create(), TeamRole::Owner))->postJson(route('transfers.services.password.store', $world->db))->assertNotFound();
    $this->actingAs(memberOf($world->team, TeamRole::Developer))->getJson(route('transfers.services.password.show', $world->db))->assertOk();
    $this->getJson(route('transfers.services.password.show', $world->web))->assertNotFound();
});

test('nothing moves the database while its password is being changed', function (): void {
    $world = dpwWorld();
    $blockers = static fn (): array => array_values(array_filter(resolve(MovePlanner::class)->plan($world->server->refresh(), null)->blockers, static fn (string $blocker): bool => str_contains($blocker, 'password')));
    expect($blockers())->toBe([]);
    $run = dpwStart($world);
    expect($blockers())->toBe(['The password of db is being changed. Finish that first.'])
        // Another storage, or its disk on another server.
        ->and(resolve(StorageMovePlan::class)->busy($world->db->refresh())?->message)->toContain('password of this database is being changed. Try again once');

    dpwTask($world);
    dpwFail($world, $world->web);
    dpwSettle($world);
    expect($run->refresh()->status)->toBe(DatabasePasswordStatus::Attention)->and($blockers())->toHaveCount(1);
});

test('a server that is being moved keeps its passwords', function (): void {
    $world = dpwWorld();
    [$target] = Projects::server($world->team, ip: '203.0.113.9');
    ServerMove::query()->create(['team_id' => $world->team->id, 'source_server_id' => $world->server->id, 'target_server_id' => $target->id, 'options' => new ServerMoveOptionsData, 'plan' => new StartedMovePlanData]);

    test()->actingAs(memberOf($world->team, TeamRole::Developer))->postJson(route('transfers.services.password.store', $world->db))->assertStatus(409)->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'is moving to another server'));
    expect(DatabasePasswordRun::query()->count())->toBe(0);
});

test('a dead server is replaced during a password change, which ends on the new one', function (string $when): void {
    Backups::fakeEnvironment();
    $world = dpwWorld();
    $old = dpwApplied($world->db);
    $run = dpwStart($world);
    $new = dpwTask($world, $when === 'unknown' ? 'failed' : 'succeeded')['password'];
    [$target, $keypair] = Projects::server($world->team, ip: '203.0.113.9');
    $seed = random_bytes(32);
    $target->forceFill(['signing_public_key' => Server::factory()->withSigningSeed($seed)->make()->signing_public_key, 'daemon_features' => [DaemonFeature::DbPassword->value]])->save();
    $world->server->refresh()->transitionTo(ServerStatus::Offline);
    $owner = memberOf($world->team, TeamRole::Owner);
    resolve(ReplaceServer::class)->handle($world->server, $target->refresh(), [], $owner, AuditActor::user($owner), sourceOff: true);

    // The backup is loaded first: nothing sets a password or restarts meanwhile.
    $restore = new RestoreRun(['team_id' => $world->team->id, 'destination_id' => Backups::destination($world->team, $owner)->id, 'snapshot_id' => str_repeat('ab', 32), 'source_service_instance_id' => $world->db->id, 'target_service_instance_id' => $world->db->id, 'mode' => RestoreMode::InPlace, 'subject' => BackupSubject::Database, 'actor_id' => $owner->id]);
    $restore->status = RestoreRunStatus::Restoring;
    $restore->save();
    $tasks = DaemonTask::query()->where('type', 'db_password')->count();

    foreach (range(1, 4) as $round) {
        Projects::report($target);
        dpwAdvance();
    }

    expect(DaemonTask::query()->where('type', 'db_password')->count())->toBe($tasks)->and(DatabasePasswordRun::openFor($world->db->id))->not->toBeNull();
    $restore->forceFill(['status' => RestoreRunStatus::Succeeded])->save();
    $world->server = $target->refresh();
    $world->keypair = $keypair;
    $world->daemon = new FakeDaemon($seed)->as($target->public_id);
    dpwAdvance();

    if ($when === 'unknown') {
        $new = dpwTask($world)['password'];
    }

    foreach (range(1, 4) as $round) {
        // A restart that was under way on the dead server runs out of time.
        $this->travel(10)->minutes();
        Placement::query()->update(['observed_at' => now()]);
        resolve(SweepDeployments::class)->handle();
        resolve(AdvanceServerReplacements::class)->handle();
        dpwSettle($world, 2);
    }

    expect($run->refresh()->status)->toBe(DatabasePasswordStatus::Succeeded)
        ->and($new)->not->toBe($old)
        ->and(dpwApplied($world->db))->toBe($new)
        ->and(dpwEnv($world->db)['POSTGRES_PASSWORD'])->toBe($new)
        ->and(dpwEnv($world->web)['DATABASE_URL'])->toContain(":{$new}@");
})->with(['after a lost answer' => 'unknown', 'while the apps restart' => 'restarting']);
