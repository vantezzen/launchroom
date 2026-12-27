<?php

declare(strict_types=1);

use App\Data\Protocol\V1\TaskCompletion;
use App\Data\Protocol\V1\Tasks\DbMaintenanceSpec;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskStatus;
use App\Enums\DaemonTaskType;
use App\Enums\Databases\MaintenanceRefusal;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\DaemonTask;
use App\Models\Team;
use App\Services\Backups\DatabaseWorkloads;
use Tests\Support\Backups;
use Tests\Support\ProtocolSchemas;
use Tests\Support\Sessions;
use Tests\TestCase;

/*
| Database maintenance (D169, docs/08 §16.1): the measured tables, cleaning
| up, giving space back to the disk with its refusals, cancel, and who may.
*/

beforeEach(function (): void {
    $this->world = Sessions::world();
    $this->db = $this->world['instance'];
    $this->owner = memberOf($this->world['team'], TeamRole::Owner);
    $this->world['server']->forceFill(['daemon_features' => [DaemonFeature::DbMaintenance->value]])->save();
});

/**
 * @return array<string, mixed>
 */
function dbmFixture(string $name): array
{
    return json_decode((string) file_get_contents(ProtocolSchemas::root()."/fixtures/v1/{$name}.json"), true, 64, JSON_THROW_ON_ERROR);
}

/**
 * Leases the open task to the database's server and completes it.
 *
 * @param  array<string, mixed>  $completion
 */
function dbmComplete(TestCase $test, array $world, array $completion): DaemonTask
{
    $task = DaemonTask::query()->where('type', DaemonTaskType::DbMaintenance->value)->latest('id')->firstOrFail();
    $leased = $world['daemon']->send($test, 'POST', '/daemon/v1/tasks/lease', ['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 4, 'types' => ['db_maintenance']])->assertOk();
    expect(ProtocolSchemas::errors('task-lease', (string) $leased->getContent()))->toBe([]);
    $world['daemon']->send($test, 'POST', "/daemon/v1/tasks/{$task->public_id}/complete", $completion, ['Idempotency-Key' => $task->public_id.':1'])->assertNoContent();

    return $task->refresh();
}

test('the Go fixtures decode into the PHP mirrors', function (): void {
    foreach (['task-completion.db-maintenance', 'task-completion.db-maintenance-refused'] as $name) {
        $result = TaskCompletion::validateAndCreate(dbmFixture($name))->results->dbMaintenance;
        expect($result?->tables[0]->name)->toBe('website_event')->and($result->serverVersion)->toBe(170004);
    }

    expect($result->refusal)->toBe(MaintenanceRefusal::NoSpace);
    $spec = DbMaintenanceSpec::from(dbmFixture('task-lease.db-maintenance')['tasks'][1]['spec']);
    expect($spec->toProtocol())->toEqual(dbmFixture('task-lease.db-maintenance')['tasks'][1]['spec']);
});

test('measuring reads the tables on the database’s server and shows them', function (): void {
    $url = route('transfers.services.maintenance.show', $this->db);
    $this->actingAs($this->owner)->getJson($url)->assertOk()
        ->assertJsonPath('unavailable', null)->assertJsonPath('measuredAt', null)->assertJsonPath('tables', [])->assertJsonPath('awake', true);

    $this->postJson(route('transfers.services.maintenance.store', $this->db), ['action' => 'inspect'])->assertSuccessful()->assertJsonPath('measuring', true);
    // Asked twice: the same measurement.
    $this->postJson(route('transfers.services.maintenance.store', $this->db), ['action' => 'inspect'])->assertSuccessful();
    expect(DaemonTask::query()->where('type', 'db_maintenance')->count())->toBe(1)
        ->and(AuditEvent::query()->where('action', 'database.maintenance_started')->count())->toBe(0);

    $completion = dbmFixture('task-completion.db-maintenance');
    $completion['dbMaintenance']['action'] = 'inspect';
    unset($completion['dbMaintenance']['beforeBytes'], $completion['dbMaintenance']['afterBytes'], $completion['dbMaintenance']['neededBytes']);
    dbmComplete($this, $this->world, $completion);

    $this->getJson($url)->assertOk()
        ->assertJsonPath('measuring', false)
        ->assertJsonPath('databaseBytes', 310000000)
        ->assertJsonPath('tables.0.name', 'website_event')
        ->assertJsonPath('tables.0.fits', true)
        ->assertJsonPath('run', null);
});

test('giving space back is a pinned, audited task and shows before and after', function (): void {
    $store = route('transfers.services.maintenance.store', $this->db);
    $this->actingAs($this->owner)->postJson($store, ['action' => 'vacuum_full', 'schema' => 'public', 'table' => 'website_event'])
        ->assertSuccessful()->assertJsonPath('run.action', 'vacuum_full')->assertJsonPath('run.table', 'public.website_event');

    $task = DaemonTask::query()->where('type', 'db_maintenance')->sole();
    expect($task->pinned_to_server)->toBeTrue()
        ->and($task->max_attempts)->toBe(1)
        ->and((array) $task->spec)->toMatchArray(['workload' => DatabaseWorkloads::servingPlacement($this->db)?->workload_id, 'engine' => 'postgres', 'action' => 'vacuum_full']);
    $event = AuditEvent::query()->where('action', 'database.maintenance_started')->sole();
    expect($event->meta)->toMatchArray(['maintenance' => 'vacuum_full', 'table' => 'public.website_event']);

    // One at a time.
    $this->postJson($store, ['action' => 'vacuum'])->assertConflict();

    dbmComplete($this, $this->world, dbmFixture('task-completion.db-maintenance'));
    $this->getJson(route('transfers.services.maintenance.show', $this->db))
        ->assertJsonPath('run.status', 'succeeded')
        ->assertJsonPath('run.beforeBytes', 10737418240)
        ->assertJsonPath('run.afterBytes', 287309824);
});

test('a refusal for lack of space names the numbers', function (): void {
    $this->actingAs($this->owner)->postJson(route('transfers.services.maintenance.store', $this->db), ['action' => 'vacuum_full', 'schema' => 'public', 'table' => 'website_event'])->assertSuccessful();
    dbmComplete($this, $this->world, dbmFixture('task-completion.db-maintenance-refused'));

    $response = $this->getJson(route('transfers.services.maintenance.show', $this->db))
        ->assertJsonPath('run.status', 'failed')
        ->assertJsonPath('tables.0.fits', false);
    expect($response->json('run.message'))->toContain('1.3 GB')->toContain('400.0 MB')->toContain('unchanged');
});

test('a running cleanup can be stopped and is not started again', function (): void {
    $this->actingAs($this->owner)->postJson(route('transfers.services.maintenance.store', $this->db), ['action' => 'vacuum'])->assertSuccessful();
    $this->world['daemon']->send($this, 'POST', '/daemon/v1/tasks/lease', ['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'LeaseRequest', 'max' => 4, 'types' => ['db_maintenance']])->assertOk();
    $this->postJson(route('transfers.services.maintenance.cancel', $this->db))->assertSuccessful()->assertJsonPath('run.cancelling', true);
    expect(AuditEvent::query()->where('action', 'database.maintenance_cancelled')->count())->toBe(1);

    $task = DaemonTask::query()->where('type', 'db_maintenance')->sole();
    $this->world['daemon']->send($this, 'POST', "/daemon/v1/tasks/{$task->public_id}/complete", ['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskCompletion', 'attempt' => 1, 'outcome' => 'released'], ['Idempotency-Key' => $task->public_id.':1'])->assertNoContent();
    expect($task->refresh()->status)->toBe(DaemonTaskStatus::Failed);
    $this->postJson(route('transfers.services.maintenance.cancel', $this->db))->assertConflict();
});

test('names outside the grammar never reach a task', function (array $input): void {
    $this->actingAs($this->owner)->postJson(route('transfers.services.maintenance.store', $this->db), $input)->assertUnprocessable();
    expect(DaemonTask::query()->where('type', 'db_maintenance')->count())->toBe(0);
})->with([
    'quote' => [['action' => 'vacuum', 'schema' => 'public', 'table' => 'x"; DROP TABLE y']],
    'control' => [['action' => 'vacuum', 'schema' => 'public', 'table' => "x\ny"]],
    'too long' => [['action' => 'vacuum', 'schema' => 'public', 'table' => str_repeat('a', 64)]],
    'full without a table' => [['action' => 'vacuum_full']],
    'unknown action' => [['action' => 'reindex']],
]);

test('only members who may query databases maintain them', function (): void {
    $show = route('transfers.services.maintenance.show', $this->db);
    $store = route('transfers.services.maintenance.store', $this->db);

    foreach ([TeamRole::Developer, TeamRole::Viewer] as $role) {
        $this->actingAs(memberOf($this->world['team'], $role))->getJson($show)->assertForbidden();
        $this->postJson($store, ['action' => 'vacuum'])->assertForbidden();
        $this->postJson(route('transfers.services.maintenance.cancel', $this->db))->assertForbidden();
    }

    $this->actingAs(memberOf(Team::factory()->create(), TeamRole::Owner))->getJson($show)->assertNotFound();
    expect(DaemonTask::query()->where('type', 'db_maintenance')->count())->toBe(0);
});

test('an outdated server says what to do and other engines have no page', function (): void {
    $this->world['server']->forceFill(['daemon_features' => []])->save();
    $this->actingAs($this->owner)->getJson(route('transfers.services.maintenance.show', $this->db))->assertOk();
    $this->postJson(route('transfers.services.maintenance.store', $this->db), ['action' => 'vacuum'])->assertConflict();

    [$team, , , $mysql] = Backups::runningPostgres(engine: 'mysql', version: '8.4');
    $this->actingAs(memberOf($team, TeamRole::Owner))->getJson(route('transfers.services.maintenance.show', $mysql))->assertNotFound();
});
