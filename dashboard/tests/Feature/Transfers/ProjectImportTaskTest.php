<?php

declare(strict_types=1);

use App\Data\Protocol\V1\DataImportResult;
use App\Data\Protocol\V1\TaskCompletion;
use App\Data\Protocol\V1\Tasks\DbImportSource;
use App\Data\Protocol\V1\Tasks\DbImportSpec;
use App\Data\Protocol\V1\Tasks\TaskSpec;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Models\DaemonTask;
use App\Models\Server;
use App\Services\Transfers\TransferTasks;
use Tests\Support\ProtocolSchemas;

/*
| Imports of a project from another platform (D134, docs/14 §12.3): the
| db_import task with a remote_file source and a target database, built by
| TransferTasks, matches launchroomd's schema and needs projectImports.
*/

/**
 * @return array<string, mixed>
 */
function projectImportSpec(DaemonTask $task): array
{
    return json_decode((string) json_encode($task->spec), true, 32, JSON_THROW_ON_ERROR);
}

const PROJECT_IMPORT_SEALED_URL = 'qbzMnvHxfZlIkASN+YWti1p59V6GK80ssZ2hGerDQuwfkoyX1SabEjn4JboJt+qfd5FL7cn8ndnYwTww3vnN8bXWHciaNdLJJLKMl2B2XalAOelBhMUPh93lRTLxJrSs';

test('a remote file import into another database is a schema-valid task that needs projectImports', function (): void {
    $server = Server::factory()->online()->create();
    $task = resolve(TransferTasks::class)->importDatabaseSource(
        $server, $server->team_id, 'postgres', 'wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7',
        DbImportSource::remoteFile(PROJECT_IMPORT_SEALED_URL, 50 << 30), true, 'app2', TransferTasks::reserveTaskId(),
    );

    expect($task->type)->toBe(DaemonTaskType::DbImport)
        ->and($task->required_features)->toBe([DaemonFeature::ProjectImports->value])
        ->and(projectImportSpec($task))->toMatchArray([
            'mode' => 'import',
            'targetDatabase' => 'app2',
            'replace' => true,
            'source' => ['kind' => 'remote_file', 'url' => ['sealed' => PROJECT_IMPORT_SEALED_URL], 'maxBytes' => 50 << 30],
        ]);

    $lease = ['apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskLease', 'tasks' => [[
        'id' => $task->public_id, 'type' => 'db_import', 'leaseExpiresAt' => '2026-12-05T10:01:00Z', 'attempt' => 1,
        'deadline' => '2026-12-05T16:00:00Z', 'spec' => projectImportSpec($task),
    ]]];
    expect(ProtocolSchemas::errors('task-lease', (string) json_encode($lease)))->toBe([]);
});

test('an inspection of a remote file checks the source without a target database', function (): void {
    $server = Server::factory()->online()->create();
    $task = resolve(TransferTasks::class)->inspectDatabaseSource($server, $server->team_id, 'mysql', 'wl_01J9Z8X7W6V5T4S3R2Q1P0N9N8', DbImportSource::remoteFile(PROJECT_IMPORT_SEALED_URL, 1 << 30), null, null);

    expect(projectImportSpec($task))->toMatchArray(['mode' => 'inspect', 'source' => ['kind' => 'remote_file', 'url' => ['sealed' => PROJECT_IMPORT_SEALED_URL], 'maxBytes' => 1 << 30]])
        ->and(projectImportSpec($task))->not->toHaveKey('targetDatabase')
        ->and($task->required_features)->toBe([DaemonFeature::ProjectImports->value]);
});

test('imports into the service database need no new feature', function (): void {
    $server = Server::factory()->online()->create();
    $task = resolve(TransferTasks::class)->inspectDatabase($server, $server->team_id, 'postgres', 'wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7', null, PROJECT_IMPORT_SEALED_URL);

    expect($task->required_features)->toBe([])
        ->and(projectImportSpec($task)['source'])->toBe(['kind' => 'url', 'url' => ['sealed' => PROJECT_IMPORT_SEALED_URL]]);
});

test('target database names follow the grammar and never name a system database', function (string $engine, string $name): void {
    $server = Server::factory()->online()->create();

    expect(fn () => resolve(TransferTasks::class)->importDatabaseSource($server, $server->team_id, $engine, 'wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7', DbImportSource::url(PROJECT_IMPORT_SEALED_URL), false, $name, null))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'hyphen' => ['postgres', 'app-2'],
    'quote' => ['postgres', 'app"; DROP DATABASE x; --'],
    'too long' => ['postgres', str_repeat('a', 64)],
    'empty' => ['postgres', ''],
    'postgres template' => ['postgres', 'template1'],
    'mysql schema' => ['mysql', 'MySQL'],
    'mongodb admin' => ['mongodb', 'admin'],
]);

test('a remote file cap stays within 1 TiB', function (int $bytes): void {
    expect(fn (): DbImportSource => DbImportSource::remoteFile(PROJECT_IMPORT_SEALED_URL, $bytes))->toThrow(InvalidArgumentException::class);
})->with([0, (1 << 40) + 1]);

test('the project import fixtures decode, need projectImports and re-encode unchanged', function (): void {
    $fixture = json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/task-lease.project-import.json'), true, 32, JSON_THROW_ON_ERROR);

    foreach ($fixture['tasks'] as $task) {
        $spec = TaskSpec::fromStored(DaemonTaskType::DbImport, $task['spec']);

        expect($spec)->toBeInstanceOf(DbImportSpec::class)
            ->and($spec->requiredFeatures())->toBe([DaemonFeature::ProjectImports])
            ->and($spec->toProtocol())->toEqual($task['spec']);
    }

    $completion = TaskCompletion::validateAndCreate(json_decode((string) file_get_contents(ProtocolSchemas::root().'/fixtures/v1/task-completion.data-import-remote.json'), true, 32, JSON_THROW_ON_ERROR));
    expect($completion->results->dataImport)->toBeInstanceOf(DataImportResult::class)
        ->and($completion->results->dataImport instanceof DataImportResult ? $completion->results->dataImport->sourceBytes : null)->toBe(734003200);
});
