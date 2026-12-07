<?php

declare(strict_types=1);

use App\Data\Blueprints\BlueprintService;
use App\Data\Imports\DiscoveryCheckpoint;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\InferredLink;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceUnsupported;
use App\Data\Imports\SourceVariable;
use App\Data\Imports\SourceVolume;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\LinkKind;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Imports\NeedsYouType;
use App\Enums\Imports\ReferencePart;
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceFailureReason;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Enums\ServiceKind;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Fly\FlyApi;
use App\Services\Imports\Readers\Fly\FlyReader;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Support\Imports\ImportPlanner;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Illuminate\Support\Facades\Http;
use Tests\Support\ImportInventories;
use Tests\Support\RecordedSource;

/*
| docs/25 §2.4: the Fly.io reader against answers built from Fly's
| documented Machines API shapes (tests/Fixtures/imports/fly/README.md):
| process groups, a scheduled Machine, secrets by name, certificates,
| volumes, a Fly Postgres app, a Managed Postgres cluster, fly.toml after
| the repository is picked, and the plan.
*/

const FLY_TOKEN = 'FlyV1 fm2_lJPECAAAAAAAAtest,fm2_flyreadonlytest';

const FLY_WEB = '682kqp6pdno9d543';

const FLY_UPLOADS = '7wq3lx0g2k5dyprm';

const FLY_PG = 'y4ov2p9r3kmz81qe';

const FLY_CLUSTER = 'gjpkdon3nkerylw0';

function flyConnection(?string $organization = 'acme'): SourceConnection
{
    return new SourceConnection(ImportSourceKind::Fly, FLY_TOKEN, scope: $organization);
}

/**
 * @return array{SourceInventory, SealedValues, RecordedSource}
 */
function flyInventory(?RecordedSource $source = null): array
{
    $source ??= RecordedSource::fly();
    $values = new SealedValues;
    $result = resolve(FlyReader::class)->discover(flyConnection(), $values, RecordedSource::progress());

    expect($result->isComplete())->toBeTrue()
        ->and($source->unmatched)->toBe([]);

    return [$result->inventory, $values, $source];
}

function flyService(SourceInventory $inventory, string $ref): SourceService
{
    foreach ($inventory->projects as $project) {
        foreach ($project->environments as $environment) {
            foreach ($environment->services as $service) {
                if ($service->ref === $ref) {
                    return $service;
                }
            }
        }
    }

    throw new RuntimeException("No service {$ref}");
}

function flyDatabase(SourceInventory $inventory, string $ref): SourceDatabase
{
    foreach ($inventory->projects as $project) {
        foreach ($project->environments as $environment) {
            foreach ($environment->databases as $database) {
                if ($database->ref === $ref) {
                    return $database;
                }
            }
        }
    }

    throw new RuntimeException("No database {$ref}");
}

function flyVariable(SourceService $service, string $key): ?SourceVariable
{
    return array_find($service->variables, fn (SourceVariable $variable): bool => $variable->key === $key);
}

it('is registered for Fly.io', function (): void {
    expect(resolve(SourceReaderRegistry::class)->for(ImportSourceKind::Fly))->toBeInstanceOf(FlyReader::class);
});

it('verifies a read-only token for an organization', function (): void {
    $source = RecordedSource::fly();

    $account = resolve(FlyReader::class)->verify(flyConnection());

    expect([$account->name, $account->scope, $account->scopes])->toBe(['Acme Inc', 'acme', ['Organization Acme Inc']])
        ->and($account->missing)->toBe([])
        ->and($source->unmatched)->toBe([]);

    Http::assertSent(fn ($request): bool => $request->url() === FlyApi::BASE.'/v1/apps?org_slug=acme'
        && $request->header('Authorization') === ['Bearer '.FLY_TOKEN]);
});

it('refuses a token Fly doesn’t accept', function (): void {
    RecordedSource::fly()->answer('/v1/apps', fn () => Http::response(['error' => 'unauthorized'], 401));

    expect(fn () => resolve(FlyReader::class)->verify(flyConnection()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect([$e->reason, $e->getMessage()])->toBe([SourceFailureReason::Unauthorized, FlyApi::rejected()])
                ->and($e->getMessage())->not->toContain('fm2_');
        });
});

it('says when the token doesn’t reach the organization', function (): void {
    RecordedSource::fly();

    expect(fn () => resolve(FlyReader::class)->verify(flyConnection(null)))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect([$e->reason, $e->missing[0]->scope ?? null])->toBe([SourceFailureReason::MissingScope, 'organization']);
        });
});

it('reads process groups, a scheduled Machine, secrets by name and certificates', function (): void {
    [$inventory] = flyInventory();

    expect($inventory->account)->toBe('Acme Inc')
        ->and(array_map(fn (SourceProject $project): string => $project->name, $inventory->projects))->toBe(['acme-db', 'acme-web', 'acme-uploads', 'acme-pg', 'acme-status'])
        ->and($inventory->sourceHosts)->toContain('.fly.dev', '.internal', '.flycast', 'direct.gjpkdon3nkerylw0.flympg.net');

    $web = flyService($inventory, FLY_WEB.'/app');
    expect([$web->name, $web->kind, $web->port, $web->healthPath, $web->replicas])->toBe(['acme-web', SourceServiceKind::App, 8080, '/healthz', 2])
        ->and($web->git)->toEqual(new SourceGit(FlyReader::PROVIDER, 'acme-web'))
        ->and($web->image)->toBeNull()
        ->and($web->start)->toBe('bin/rails server -b 0.0.0.0 -p 8080')
        ->and($web->hostnames)->toBe(['acme-web.internal', 'acme-web.flycast'])
        ->and(array_map(fn (SourceDomain $domain): array => [$domain->hostname, $domain->generated], $web->domains))->toBe([['acme-web.fly.dev', true], ['acme.example.com', false], ['www.acme.example.com', false]])
        ->and(array_map(fn (SourceUnsupported $unsupported): UnsupportedFeature => $unsupported->kind, $web->unsupported))->toBe([UnsupportedFeature::Other, UnsupportedFeature::Other])
        // flyctl's own keys stay at Fly.
        ->and(flyVariable($web, 'PRIMARY_REGION'))->toBeNull()
        ->and(flyVariable($web, 'FLY_PROCESS_GROUP'))->toBeNull()
        ->and(flyVariable($web, 'APP_ENV')?->readable)->toBeTrue()
        ->and([flyVariable($web, 'SECRET_KEY_BASE')?->readable, flyVariable($web, 'SECRET_KEY_BASE')?->secret])->toBe([false, true]);

    // `fly mpg attach` set DATABASE_URL: a reference to the cluster.
    $url = flyVariable($web, 'DATABASE_URL');
    expect([$url?->references[0]->target, $url?->references[0]->part])->toBe([FLY_CLUSTER, ReferencePart::Url]);

    $worker = flyService($inventory, FLY_WEB.'/worker');
    expect([$worker->name, $worker->kind, $worker->start, $worker->port, $worker->domains])->toBe(['acme-web-worker', SourceServiceKind::Worker, 'bin/jobs --queue default', null, []]);

    $cron = flyService($inventory, FLY_WEB.'/machine:90801e7c5a6d28');
    expect([$cron->name, $cron->kind, $cron->schedule, $cron->start])->toBe(['nightly-report', SourceServiceKind::Cron, 'daily', 'bin/rails reports:nightly'])
        ->and($cron->git?->repository)->toBe('acme-web');

    $uploads = flyService($inventory, FLY_UPLOADS.'/app');
    expect($uploads->volumes)->toEqual([new SourceVolume('uploads_data', '/data', sizeBytes: 5 * 1024 ** 3)])
        ->and($uploads->unsupported[0]->kind)->toBe(UnsupportedFeature::CustomCertificate)
        ->and(flyVariable($uploads, 'S3_ACCESS_KEY')?->readable)->toBeFalse();

    $status = flyService($inventory, 'zq5n8m1x4vr7kd2w/app');
    expect([$status->kind, $status->image?->reference, $status->port])->toBe([SourceServiceKind::Image, 'louislam/uptime-kuma:1.23.16', 3001]);
});

it('reads Fly Postgres and Managed Postgres as databases behind the private network', function (): void {
    [$inventory] = flyInventory();

    $pg = flyDatabase($inventory, FLY_PG);
    expect([$pg->engine, $pg->version, $pg->image, $pg->sizeBytes])->toBe([SourceDatabaseEngine::Postgres, '16.4', 'flyio/postgres-flex:16.4', 10 * 1024 ** 3])
        ->and($pg->hostnames)->toContain('acme-pg.internal', 'acme-pg.flycast')
        ->and([$pg->access->url, $pg->access->public, $pg->access->unlock])->toBe([null, false, DataUnlock::FlyProxy]);

    $cluster = flyDatabase($inventory, FLY_CLUSTER);
    expect([$cluster->name, $cluster->version, $cluster->sizeBytes, $cluster->access->unlock])->toBe(['acme-db', '17', 734003200, DataUnlock::FlyProxy])
        ->and($cluster->hostnames)->toContain('direct.gjpkdon3nkerylw0.flympg.net', 'pgbouncer.gjpkdon3nkerylw0.flympg.net:5432');
});

it('keeps every value in the vault', function (): void {
    [$inventory, $values] = flyInventory();

    $json = json_encode($inventory->toArray(), JSON_THROW_ON_ERROR);
    RecordedSource::secrets([FLY_TOKEN, 'fm2_'])($json);

    expect($values->reveal(flyVariable(flyService($inventory, FLY_WEB.'/app'), 'LOG_LEVEL')?->value))->toBe('info')
        ->and($json)->not->toContain('"info"');
});

it('pauses at Fly’s rate limit and continues where it stopped', function (): void {
    $limited = true;
    $source = RecordedSource::fly()->answer('/v1/apps/acme-uploads/machines', function () use (&$limited) {
        return $limited ? Http::response(['error' => 'rate limited'], 429, ['Retry-After' => '30']) : null;
    });
    $values = new SealedValues;

    $paused = resolve(FlyReader::class)->discover(flyConnection(), $values, RecordedSource::progress());

    expect($paused->isComplete())->toBeFalse()
        ->and($paused->resumeAt?->isFuture())->toBeTrue()
        ->and($paused->checkpoint)->toBeInstanceOf(DiscoveryCheckpoint::class);

    $limited = false;
    $before = count($source->requests);
    $result = resolve(FlyReader::class)->discover(flyConnection(), $values, RecordedSource::progress(), $paused->checkpoint);

    expect($result->isComplete())->toBeTrue()
        ->and(array_slice($source->requests, $before))->not->toContain(FlyApi::BASE.'/v1/apps/acme-web/machines')
        ->and(array_map(fn ($project): string => $project->name, $result->inventory->projects ?? []))->toBe(['acme-db', 'acme-web', 'acme-uploads', 'acme-pg', 'acme-status']);
});

it('reads fly.toml from the repository the user picks', function (): void {
    [$inventory, $values] = flyInventory();
    $files = RecordedSource::repository('fly');
    $content = $files->read(new SourceGit('github', 'acme/web'), 'fly.toml');
    $reader = resolve(FlyReader::class);

    expect($reader->repositoryFiles(flyService($inventory, FLY_WEB.'/app')))->toBe(['fly.toml'])
        ->and($reader->repositoryFiles(flyService($inventory, 'zq5n8m1x4vr7kd2w/app')))->toBe([]);

    $reader->applyRepositoryFiles($inventory, $values, FLY_WEB.'/app', ['fly.toml' => (string) $content]);
    $reader->applyRepositoryFiles($inventory, $values, FLY_WEB.'/app', ['fly.toml' => (string) $content]);

    $web = flyService($inventory, FLY_WEB.'/app');
    expect([$web->build?->builder, $web->build?->dockerfile, $web->build?->target])->toBe([SourceBuilder::Dockerfile, 'Dockerfile.production', 'runtime'])
        ->and($web->release)->toBe('bin/rails db:migrate')
        ->and($values->reveal(flyVariable($web, 'TZ')?->value))->toBe('Europe/Berlin')
        ->and(flyService($inventory, FLY_WEB.'/worker')->release)->toBeNull()
        ->and(flyService($inventory, FLY_WEB.'/machine:90801e7c5a6d28')->build?->dockerfile)->toBe('Dockerfile.production')
        // The note on statics once, also after a second pick.
        ->and(array_values(array_filter($inventory->warnings, fn (string $warning): bool => str_contains($warning, '/assets/'))))->toHaveCount(1);

    $reader->applyRepositoryFiles($inventory, $values, FLY_UPLOADS.'/app', ['fly.toml' => '[build']);
    expect($inventory->warnings)->toContain('fly.toml isn’t valid (line 1), so launchroom doesn’t read it.');
});

it('plans the organization with the questions Fly leaves open', function (): void {
    [$inventory, $values] = flyInventory();

    $plan = ImportPlanner::plan($inventory, $values, new ImportChoices, ImportInventories::context([]))->plan;

    // acme-web joins its Managed Postgres cluster.
    $links = array_map(fn (InferredLink $link): array => [$link->from, $link->kind, $link->to], $plan->links);
    expect($links)->toContain([FLY_WEB.'/app', LinkKind::Explicit, FLY_CLUSTER]);

    $web = array_find($plan->projects, fn ($project): bool => in_array(FLY_WEB, $project->sourceProjects, true));
    expect($web)->not->toBeNull()
        ->and($web?->sourceProjects)->toContain(FLY_CLUSTER);

    $cron = array_find($web->blueprint->services ?? [], fn (BlueprintService $service): bool => $service->kind === ServiceKind::Cron);
    expect($cron?->schedule?->cron)->toBe('0 0 * * *');

    $questions = array_map(fn (NeedsYouQuestion $question): array => [$question->type, $question->subject], $plan->questions);
    expect($questions)->toContain(
        [NeedsYouType::PickRepository, FLY_WEB.'/app'],
        [NeedsYouType::PickRepository, FLY_UPLOADS.'/app'],
        [NeedsYouType::ValueUnknown, FLY_WEB.'/app:SECRET_KEY_BASE'],
        [NeedsYouType::ReachDatabase, FLY_CLUSTER],
        [NeedsYouType::ReachDatabase, FLY_PG],
        [NeedsYouType::VolumeData, FLY_UPLOADS.'/app:/data'],
    )
        ->and($questions)->not->toContain([NeedsYouType::ValueUnknown, FLY_WEB.'/app:DATABASE_URL']);

    expect(array_find($plan->questions, fn (NeedsYouQuestion $question): bool => $question->type === NeedsYouType::ReachDatabase)?->unlock)->toBe(DataUnlock::FlyProxy)
        // Reading Fly.io again can never find the private network opened: no Check again.
        ->and(array_values(array_filter($plan->questions, fn (NeedsYouQuestion $question): bool => $question->type === NeedsYouType::ReachDatabase))[0]->choices)->not->toContain(NeedsYouChoice::CheckAgain)
        ->and(array_values(array_filter($plan->questions, fn (NeedsYouQuestion $question): bool => $question->type === NeedsYouType::ReachDatabase))[1]->choices)->toBe([NeedsYouChoice::BackupLink, NeedsYouChoice::Upload, NeedsYouChoice::StartEmpty])
        ->and(array_find($plan->questions, fn (NeedsYouQuestion $question): bool => $question->type === NeedsYouType::PickRepository)?->detail)->toStartWith('Fly.io doesn’t say which repository')
        // Nothing reaches the private network: the copy waits for an upload or a pasted link.
        ->and(array_find($plan->data, fn ($item): bool => $item->source === FLY_CLUSTER)?->path)->toBe(DataPath::Upload)
        ->and(array_find($plan->data, fn ($item): bool => $item->source === FLY_PG))->not->toBeNull();

    RecordedSource::secrets([FLY_TOKEN])(json_encode($plan->toArray(), JSON_THROW_ON_ERROR));
});
