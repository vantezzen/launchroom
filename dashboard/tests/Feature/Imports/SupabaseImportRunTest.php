<?php

declare(strict_types=1);

use App\Actions\Deployments\SweepDeployments;
use App\Actions\Imports\AdvanceImportRuns;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\SourceInventory;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\Imports\ImportItemStatus;
use App\Enums\Imports\ImportItemStep;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\Imports\ImportSourceKind;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Imports\ImportSource;
use App\Models\Server;
use App\Models\User;
use App\Services\Imports\ImportPlans;
use App\Services\Imports\ImportVault;
use App\Services\Imports\Readers\Supabase\SupabaseReader;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\Backups;
use Tests\Support\ImportRuns;
use Tests\Support\Projects;
use Tests\Support\RecordedSource;
use Tests\Support\VolumeServices;

/*
| A Supabase import's run (docs/25 §2.4, §6.2): the template deploys first,
| then its database gets the project's roles, schemas and data through a
| db_import with the `supabase` profile, each step with a fresh temporary
| login opened at Supabase right before it.
*/

const SBR_REF = 'qwkzrtbnvxlmhpjdfgsa';

const SBR_LOGIN = 'postgresql://cli_login_postgres.qwkzrtbnvxlmhpjdfgsa:Dev-supa-login-7c2e9f41@aws-0-eu-central-1.pooler.supabase.com:5432/postgres?sslmode=require';

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
});

/**
 * A planning Supabase run read from the fixtures (Auth without SMTP and
 * providers, so no question holds the deploy back).
 *
 * @return array{ImportRun, Server, string, User, RecordedSource}
 */
function sbrPlanning(bool $supabaseImports = true): array
{
    [$team, $server, $keypair, $owner] = ImportRuns::team();
    $server->forceFill(['daemon_features' => [DaemonFeature::DataTransfer->value, DaemonFeature::ProjectImports->value, DaemonFeature::ObjectCopy->value, ...($supabaseImports ? [DaemonFeature::SupabaseImports->value] : [])]])->save();

    $recorded = RecordedSource::supabase()->answer('/v1/projects/'.SBR_REF.'/config/auth', fn () => Http::response(['site_url' => 'https://app.acme.example', 'disable_signup' => false, 'external_email_enabled' => true]));
    $values = new SealedValues;
    $inventory = resolve(SupabaseReader::class)->discover(new SourceConnection(ImportSourceKind::Supabase, 'test-token'), $values, RecordedSource::progress())->inventory;
    expect($inventory)->toBeInstanceOf(SourceInventory::class);

    $source = ImportSource::factory()->kind(ImportSourceKind::Supabase)->create(['team_id' => $team->id, 'created_by' => $owner->id]);
    $run = ImportRun::factory()->forSource($source)->status(ImportRunStatus::Planning)->create(['started_by' => $owner->id]);
    $vault = resolve(ImportVault::class);
    $vault->storeInventory($run, $inventory);
    $vault->storeValues($run, $values);
    $run->save();
    $run->plan = resolve(ImportPlans::class)->plan($run, new ImportChoices)->plan;
    $run->save();

    return [$run->refresh(), $server->refresh(), $keypair, $owner, $recorded];
}

function sbrTick(int $times = 1): void
{
    for ($i = 0; $i < $times; $i++) {
        resolve(AdvanceImportRuns::class)->handle();
    }
}

/**
 * @return array<string, ImportRunItem>
 */
function sbrItems(ImportRun $run): array
{
    return ImportRunItem::query()->where('import_run_id', $run->id)->orderBy('position')->get()->keyBy(static fn (ImportRunItem $item): string => $item->kind->value)->all();
}

function sbrLogins(): int
{
    return count(Http::recorded(static fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/cli/login-role')));
}

test('the template deploys first, then the database is restored with fresh logins', function (): void {
    [$run, $server, $keypair, $owner, $recorded] = sbrPlanning();
    $discoveryLogins = sbrLogins();

    $this->actingAs($owner)->post(route('imports.start', $run))->assertSessionHasNoErrors();
    $items = sbrItems($run->refresh());

    expect(array_keys($items))->toBe(['project', 'database', 'bucket'])
        ->and($items['project']->step)->toBeIn([ImportItemStep::Prepare, ImportItemStep::WaitForData, ImportItemStep::Deploy])
        ->and($items['database']->step)->toBe(ImportItemStep::Reach)
        ->and($items['database']->daemon_task_id)->toBeNull();

    // No database is prepared alone: the whole template deploys while the copy waits.
    for ($i = 0; $i < 5; $i++) {
        Projects::report($server);
        $this->travel(31)->seconds();
        resolve(SweepDeployments::class)->handle();
        sbrTick();
    }

    $items = sbrItems($run->refresh());
    expect($items['project']->status)->toBe(ImportItemStatus::Done)
        ->and($items['project']->step)->toBe(ImportItemStep::Ready);

    sbrTick();
    $reach = ImportRuns::lease($server);
    expect([$reach->spec->mode, $reach->spec->engine, $reach->spec->profile])->toBe(['inspect', 'postgres', 'supabase'])
        ->and(Backups::openTaskEnv($reach->spec->source->url->sealed, $keypair)['env'])->toBe(['SOURCE_URL' => SBR_LOGIN])
        ->and(sbrLogins())->toBe($discoveryLogins + 1);
    ImportRuns::succeed($server, $reach, ['mode' => 'inspect', 'empty' => true]);

    sbrTick();
    $copy = ImportRuns::lease($server);
    expect([$copy->spec->mode, $copy->spec->replace, $copy->spec->profile, isset($copy->spec->targetDatabase)])->toBe(['import', true, 'supabase', false])
        ->and(sbrLogins())->toBe($discoveryLogins + 2);
    ImportRuns::succeed($server, $copy, ['mode' => 'import', 'tables' => 4, 'sizeBytes' => 9_000_000]);

    sbrTick();
    $verify = ImportRuns::lease($server);
    expect([$verify->spec->mode, $verify->spec->profile, isset($verify->spec->source)])->toBe(['inspect', 'supabase', false]);
    ImportRuns::succeed($server, $verify, ['mode' => 'inspect', 'tables' => 4]);

    sbrTick();
    $items = sbrItems($run->refresh());
    expect($items['database']->status)->toBe(ImportItemStatus::Done)
        ->and($items['database']->message)->toContain('4 tables copied')
        ->and($recorded->unmatched)->toBe([]);

    // Storage's files (D144): they wait for S3 keys the user creates at Supabase.
    expect($items['bucket']->status)->toBe(ImportItemStatus::Waiting)
        ->and($run->status)->toBe(ImportRunStatus::NeedsYou);

    $this->actingAs($owner)->post(route('imports.answers', $run), [
        'questionId' => 'bucket_keys:supabase:'.SBR_REF.':avatars', 'choice' => 'provide_keys', 'text' => 'sbkey_access_1234', 'value' => 'sb-secret-key-5678',
    ])->assertSessionHasNoErrors();
    expect(json_encode($run->refresh()->plan))->not->toContain('sb-secret-key-5678');

    sbrTick();
    $list = VolumeServices::lease($server, DaemonTaskType::ObjectCopy);
    expect([$list->spec->mode, $list->spec->source->kind, $list->spec->source->endpoint, $list->spec->source->path, $list->spec->source->bucket])
        ->toBe(['inspect', 's3', 'https://'.SBR_REF.'.storage.supabase.co', '/storage/v1/s3', 'avatars'])
        ->and([$list->spec->target?->port, $list->spec->target?->path, $list->spec->target?->accessKeyEnv, $list->spec->target?->bucket])
        ->toBe([5000, '/s3', 'S3_PROTOCOL_ACCESS_KEY_ID', 'avatars'])
        ->and(Backups::openTaskEnv((string) $list->spec->source->credentials?->sealed, $keypair)['env'])
        ->toBe(['SOURCE_ACCESS_KEY_ID' => 'sbkey_access_1234', 'SOURCE_SECRET_ACCESS_KEY' => 'sb-secret-key-5678']);
    VolumeServices::finish($server, $list, 'succeeded', ['objectCopy' => ['mode' => 'inspect', 'objects' => 3, 'bytes' => 52_000, 'durationMs' => 40]]);

    sbrTick();
    $copy = VolumeServices::lease($server, DaemonTaskType::ObjectCopy);
    expect($copy->spec->mode)->toBe('copy');
    VolumeServices::finish($server, $copy, 'succeeded', ['objectCopy' => ['mode' => 'copy', 'objects' => 3, 'copied' => 3, 'copiedBytes' => 52_000, 'durationMs' => 90]]);

    sbrTick();
    $scan = VolumeServices::lease($server, DaemonTaskType::ObjectCopy);
    expect([$scan->spec->mode, $scan->spec->scan?->database->engine, $scan->spec->scan?->prefixes])
        ->toBe(['scan', 'postgres', ['https://'.SBR_REF.'.supabase.co/storage/v1/object/public/avatars/']]);
    VolumeServices::finish($server, $scan, 'succeeded', ['objectCopy' => ['mode' => 'scan', 'columnsScanned' => 40, 'durationMs' => 300,
        'columns' => [['table' => 'public.profiles', 'column' => 'avatar_url', 'prefix' => 0, 'rows' => 3]]]]);

    sbrTick();
    $items = sbrItems($run->refresh());
    expect($items['bucket']->status)->toBe(ImportItemStatus::Done)
        ->and($items['bucket']->message)->toBe('3 files copied, 50.8 KB.')
        ->and($run->status)->toBe(ImportRunStatus::Finished);

    $this->actingAs($owner)->get(route('imports.show', $run))
        ->assertInertia(fn ($page) => $page
            ->where('projects.0.buckets.0.label', 'avatars')
            ->where('done.urlMap.0.from.0', 'https://'.SBR_REF.'.supabase.co/storage/v1/object/public/avatars/')
            ->where('done.urlMap.0.columns.0.column', 'avatar_url')
            ->where('done.urlMap.0.columns.0.rows', 3));
});

test('a login Supabase refuses fails the copy with the reason', function (): void {
    [$run, $server, , $owner, $recorded] = sbrPlanning();
    $this->actingAs($owner)->post(route('imports.start', $run))->assertSessionHasNoErrors();
    $recorded->answer('/v1/projects/'.SBR_REF.'/cli/login-role', fn () => Http::response(['message' => 'Forbidden'], 403));

    for ($i = 0; $i < 5; $i++) {
        Projects::report($server);
        $this->travel(31)->seconds();
        resolve(SweepDeployments::class)->handle();
        sbrTick();
    }

    sbrTick();

    $items = sbrItems($run->refresh());
    expect($items['database']->status)->toBe(ImportItemStatus::Failed)
        ->and($items['database']->message)->toContain('can’t open a database login at Supabase');
});

test('a server without the Supabase restore is asked to update first', function (): void {
    [$run, $server, , $owner] = sbrPlanning(supabaseImports: false);
    $this->actingAs($owner)->post(route('imports.start', $run))->assertSessionHasNoErrors();

    for ($i = 0; $i < 5; $i++) {
        Projects::report($server);
        $this->travel(31)->seconds();
        resolve(SweepDeployments::class)->handle();
        sbrTick();
    }

    sbrTick();
    $items = sbrItems($run->refresh());
    expect($items['database']->status)->toBe(ImportItemStatus::Failed)
        ->and($items['database']->message)->toContain('copying a Supabase project needs a newer release there');
});
