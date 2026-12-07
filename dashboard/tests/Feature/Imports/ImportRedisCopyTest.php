<?php

declare(strict_types=1);

use App\Actions\Imports\AdvanceImportRuns;
use App\Data\Imports\DataAccess;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceProject;
use App\Enums\DaemonFeature;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportItemStep;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Models\DaemonTask;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Server;
use App\Models\User;
use App\Support\Imports\SealedValues;
use Illuminate\Foundation\Testing\TestCase;
use Tests\Support\Backups;
use Tests\Support\ImportRuns;
use Tests\Support\Projects;

/*
| Redis and Valkey data in an import run (docs/25 §4, P3D): a cache whose
| keys the user asked for is copied with db_import from its redis:// URL
| into the managed Redis, verified by its key count; a server without the
| redisImports feature refuses with its name.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
});

const IRC_URL = 'redis://default:cache-secret@203.0.113.60:6380';

function ircProject(SealedValues $values): SourceProject
{
    $project = ImportRuns::shop($values);
    $project->environments[0]->databases = [new SourceDatabase(
        ref: 'db-cache',
        name: 'shop-cache',
        engine: SourceDatabaseEngine::Redis,
        hostnames: ['shop-cache-abc'],
        access: new DataAccess(url: $values->seal(IRC_URL), public: true),
        sizeBytes: 2_000_000,
    )];
    $project->environments[0]->services[0]->variables = [];

    return $project;
}

function ircRun(TestCase $test, User $owner, ImportRun $run): ImportRun
{
    $test->actingAs($owner)->post(route('imports.answers', $run), ['questionId' => 'redis_data:db-cache', 'choice' => 'copy'])->assertSessionHasNoErrors();
    $test->actingAs($owner)->post(route('imports.start', $run))->assertSessionHasNoErrors();

    return $run->refresh();
}

function ircItem(ImportRun $run): ImportRunItem
{
    return ImportRunItem::query()->where('import_run_id', $run->id)->where('kind', 'database')->sole();
}

function ircTick(Server $server): void
{
    Projects::report($server);
    Projects::report($server);
    resolve(AdvanceImportRuns::class)->handle();
}

test('the keys of a cache the user asked for are copied from its URL and verified by count', function (): void {
    [$team, $server, $keypair, $owner] = ImportRuns::team();
    $server->forceFill(['daemon_features' => [...$server->daemon_features, DaemonFeature::RedisImports->value]])->save();
    $values = new SealedValues;
    $run = ircRun($this, $owner, ImportRuns::planning($team, $owner, [ircProject($values)], values: $values));
    ircTick($server);

    $reach = ImportRuns::lease($server);
    expect($reach->spec->engine)->toBe('redis')
        ->and($reach->spec->mode)->toBe('inspect')
        ->and($reach->spec->targetDatabase ?? null)->toBeNull()
        ->and(Backups::openTaskEnv($reach->spec->source->url->sealed, $keypair)['env'])->toBe(['SOURCE_URL' => IRC_URL]);
    ImportRuns::succeed($server, $reach, ['mode' => 'inspect', 'empty' => true, 'sourceKeys' => 120]);

    $copy = ImportRuns::lease($server);
    expect($copy->spec->engine)->toBe('redis')->and($copy->spec->mode)->toBe('import')->and($copy->spec->replace)->toBeTrue();
    ImportRuns::succeed($server, $copy, ['mode' => 'import', 'keys' => 120, 'sourceKeys' => 120, 'sizeBytes' => 1_500_000]);

    $verify = ImportRuns::lease($server);
    expect($verify->spec->mode)->toBe('inspect')->and(isset($verify->spec->source))->toBeFalse();
    ImportRuns::succeed($server, $verify, ['mode' => 'inspect', 'keys' => 120]);

    $item = ircItem($run);
    expect($item->status)->toBe(ImportItemStatus::Done)
        ->and($item->step)->toBe(ImportItemStep::Done)
        ->and($item->state->importedKeys)->toBe(120)
        ->and($item->message)->toBe('120 keys copied.');
});

test('a Redis copy whose target holds fewer keys than it brought fails the verify', function (): void {
    [$team, $server, , $owner] = ImportRuns::team();
    $server->forceFill(['daemon_features' => [...$server->daemon_features, DaemonFeature::RedisImports->value]])->save();
    $values = new SealedValues;
    $run = ircRun($this, $owner, ImportRuns::planning($team, $owner, [ircProject($values)], values: $values));
    ircTick($server);

    ImportRuns::succeed($server, ImportRuns::lease($server), ['mode' => 'inspect', 'empty' => true]);
    ImportRuns::succeed($server, ImportRuns::lease($server), ['mode' => 'import', 'keys' => 1_200]);
    ImportRuns::succeed($server, ImportRuns::lease($server), ['mode' => 'inspect', 'keys' => 40]);

    expect(ircItem($run)->status)->toBe(ImportItemStatus::Failed)
        ->and(ircItem($run)->message)->toBe('The copy brought 1,200 keys, but the database here has 40. Retry the copy.');
});

test('a Redis copy on a server without redisImports fails with the server named', function (): void {
    [$team, $server, , $owner] = ImportRuns::team();
    $values = new SealedValues;
    $run = ircRun($this, $owner, ImportRuns::planning($team, $owner, [ircProject($values)], values: $values));
    ircTick($server);

    expect(ircItem($run)->status)->toBe(ImportItemStatus::Failed)
        ->and(ircItem($run)->message)->toBe("Update launchroomd on {$server->name} first: copying the keys of a Redis or Valkey database needs a newer release there.")
        ->and(DaemonTask::query()->where('team_id', $team->id)->count())->toBe(0);
});
