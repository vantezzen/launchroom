<?php

declare(strict_types=1);

use App\Data\Blueprints\BlueprintService;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\InferredLink;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\PlannedDomainItem;
use App\Data\Imports\PlannedProject;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceEnvironment;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceVariable;
use App\Data\Imports\SourceVariableReference;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\LinkKind;
use App\Enums\Imports\NeedsYouType;
use App\Enums\Imports\ReferencePart;
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceFailureReason;
use App\Enums\Imports\SourceServiceKind;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Railway\RailwayApi;
use App\Services\Imports\Readers\Railway\RailwayRateLimiter;
use App\Services\Imports\Readers\Railway\RailwayReader;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Support\Imports\ImportPlanner;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Illuminate\Support\Facades\Http;
use Tests\Support\ImportInventories;
use Tests\Support\RecordedSource;

/*
| docs/25 §2.3: the Railway reader against answers built from Railway's
| documented GraphQL shapes (tests/Fixtures/imports/railway/README.md):
| references kept, a sealed value, a Postgres with a TCP proxy, a cron
| service, two environments, and the rate-limit pause.
*/

const RAILWAY_SECRETS = ['Rw-pg-dev-6f1d0c84b2a9', 'Rw-redis-dev-3a7e9c15', 'rw-dev-session-5b2e8f1a0c9d', 'Rw-pg-staging-9c4a1e72', 'railway-test-token'];

const RAILWAY_POSTGRES = '11111111-2222-4333-8444-555555555504';

const RAILWAY_REDIS = '11111111-2222-4333-8444-555555555505';

const RAILWAY_WEB = '11111111-2222-4333-8444-555555555501';

function railwayConnection(?string $scope = null): SourceConnection
{
    return new SourceConnection(ImportSourceKind::Railway, 'railway-test-token', scope: $scope);
}

/**
 * @return array{SourceInventory, SealedValues}
 */
function railwayInventory(): array
{
    $source = RecordedSource::railway();
    $values = new SealedValues;
    $result = resolve(RailwayReader::class)->discover(railwayConnection(), $values, RecordedSource::progress());

    expect($result->isComplete())->toBeTrue()
        ->and($source->unmatched)->toBe([]);

    return [$result->inventory, $values];
}

function railwayService(SourceInventory $inventory, string $name, int $environment = 0): SourceService
{
    return array_find($inventory->projects[0]->environments[$environment]->services, fn ($service): bool => $service->name === $name) ?? throw new RuntimeException("No service {$name}");
}

it('is registered for Railway', function (): void {
    expect(resolve(SourceReaderRegistry::class)->for(ImportSourceKind::Railway))->toBeInstanceOf(RailwayReader::class);
});

it('verifies an account token and lists its workspaces', function (): void {
    $source = RecordedSource::railway();

    $account = resolve(RailwayReader::class)->verify(railwayConnection());

    expect($account->name)->toBe('Jane Doe')
        ->and($account->scope)->toBeNull()
        ->and($account->scopes)->toBe(['Account token', 'Workspace Acme Labs', "Workspace Jane Doe's Projects"])
        ->and($source->requests)->toBe(['account']);

    Http::assertSent(fn ($request): bool => $request->url() === RailwayApi::ENDPOINT && $request->header('Authorization') === ['Bearer railway-test-token']);
});

it('verifies a workspace token, which may not read `me`', function (): void {
    $source = RecordedSource::railway();
    $account = $source->fixture('account.json');
    $source->answer('account', fn () => Http::response([
        'data' => ['apiToken' => ['workspaces' => [$account['data']['apiToken']['workspaces'][0]]], 'me' => null],
        'errors' => [['message' => 'Not Authorized', 'path' => ['me'], 'extensions' => ['code' => 'INTERNAL_SERVER_ERROR']]],
    ]));

    $verified = resolve(RailwayReader::class)->verify(railwayConnection());

    expect($verified->name)->toBe('Acme Labs')
        ->and($verified->scope)->toBe('4c1f8a2e-6b7d-4e9a-9f3c-2d5e8a1b7c40')
        ->and($verified->scopes)->toBe(['Workspace token', 'Workspace Acme Labs']);
});

it('rejects a token Railway doesn’t accept', function (): void {
    RecordedSource::railway()->answer('account', fn () => Http::response(['data' => null, 'errors' => [['message' => 'Not Authorized', 'extensions' => ['code' => 'UNAUTHENTICATED']]]]));

    expect(fn () => resolve(RailwayReader::class)->verify(railwayConnection()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect($e->reason)->toBe(SourceFailureReason::Unauthorized)->and($e->getMessage())->toBe(RailwayApi::rejected());
        });
});

it('reads the project with references, a sealed value, the database and the cron', function (): void {
    [$inventory, $values] = railwayInventory();

    expect($inventory->account)->toBe('Jane Doe')
        ->and(array_map(fn (SourceProject $project): string => $project->name, $inventory->projects))->toBe(['storefront'])
        ->and($inventory->sourceHosts)->toBe(['.railway.internal', '.proxy.rlwy.net', '.up.railway.app', '.railway.app']);

    // The pull request environment is listed as ephemeral, without its contents.
    $environments = $inventory->projects[0]->environments;
    expect(array_map(fn (SourceEnvironment $environment): array => [$environment->name, $environment->isProduction, $environment->ephemeral], $environments))->toBe([['production', true, false], ['staging', false, false], ['storefront-pr-42', false, true]])
        ->and($environments[2]->services)->toBe([])
        ->and(array_map(fn (SourceVariable $variable): string => $variable->key, $environments[0]->sharedVariables))->toBe(['SUPPORT_EMAIL', 'APP_NAME']);

    $web = railwayService($inventory, 'web');
    expect([$web->ref, $web->kind, $web->git?->repository, $web->git?->branch, $web->build?->builder])->toBe([RAILWAY_WEB, SourceServiceKind::App, 'acme/storefront', 'main', SourceBuilder::Railpack])
        ->and([$web->start, $web->release, $web->port, $web->healthPath, $web->replicas])->toBe(['npm run start', 'npx prisma migrate deploy', 8080, '/healthz', 2])
        ->and($web->hostnames)->toBe(['web.railway.internal'])
        ->and(array_map(fn (SourceDomain $domain): array => [$domain->hostname, $domain->generated], $web->domains))->toBe([['web-production-4d2c.up.railway.app', true], ['shop.acme.dev', false]])
        ->and(array_filter($web->variables, fn (SourceVariable $variable): bool => str_starts_with($variable->key, 'RAILWAY_')))->toBe([]);

    $variable = fn (SourceService $service, string $key): ?SourceVariable => array_find($service->variables, fn ($v): bool => $v->key === $key);
    $reference = fn (SourceService $service, string $key): array => array_map(fn (SourceVariableReference $r): array => [$r->part, $r->key, $r->target, $r->shared], $variable($service, $key)->references);

    expect($reference($web, 'DATABASE_URL'))->toBe([[ReferencePart::Url, 'DATABASE_URL', RAILWAY_POSTGRES, false]])
        ->and($values->reveal($variable($web, 'DATABASE_URL')->template))->toBe('${{Postgres.DATABASE_URL}}')
        ->and($reference($web, 'REDIS_URL'))->toBe([[ReferencePart::Url, 'REDIS_URL', RAILWAY_REDIS, false]])
        ->and($reference($web, 'SUPPORT_EMAIL'))->toBe([[ReferencePart::Value, 'SUPPORT_EMAIL', null, true]])
        ->and($reference($web, 'PUBLIC_URL'))->toBe([[ReferencePart::PublicHost, 'RAILWAY_PUBLIC_DOMAIN', null, false]])
        ->and($variable($web, 'STRIPE_SECRET_KEY')->readable)->toBeFalse()
        ->and($variable($web, 'STRIPE_SECRET_KEY')->value)->toBeNull();

    $worker = railwayService($inventory, 'worker');
    expect($worker->kind)->toBe(SourceServiceKind::Worker)
        ->and($worker->volumes[0]->mountPath)->toBe('/app/storage')
        ->and($worker->volumes[0]->sizeBytes)->toBe(96 * 1024 * 1024)
        ->and($reference($worker, 'DB_HOST'))->toBe([[ReferencePart::Host, 'PGHOST', RAILWAY_POSTGRES, false]])
        ->and($reference($worker, 'DB_PASSWORD'))->toBe([[ReferencePart::Password, 'PGPASSWORD', RAILWAY_POSTGRES, false]])
        ->and($reference($worker, 'DB_NAME'))->toBe([[ReferencePart::Database, 'PGDATABASE', RAILWAY_POSTGRES, false]])
        ->and($reference($worker, 'WEB_INTERNAL_URL'))->toBe([[ReferencePart::PrivateHost, 'RAILWAY_PRIVATE_DOMAIN', RAILWAY_WEB, false], [ReferencePart::Port, 'PORT', RAILWAY_WEB, false]])
        // No launchroom counterpart for the TCP proxy's domain: the rendered value stays.
        ->and($variable($worker, 'LEGACY_DB_PROXY')->references)->toBe([])
        ->and($values->reveal($variable($worker, 'LEGACY_DB_PROXY')->value))->toBe('maglev.proxy.rlwy.net')
        ->and($inventory->warnings)->toContain('LEGACY_DB_PROXY of worker reads something launchroom can’t map, so it keeps the value Railway renders.');

    $cron = railwayService($inventory, 'nightly-report');
    expect([$cron->kind, $cron->schedule, $cron->start])->toBe([SourceServiceKind::Cron, '0 4 * * *', 'node dist/report.js']);

    [$postgres, $redis] = $environments[0]->databases;
    expect([$postgres->ref, $postgres->engine, $postgres->version, $postgres->databases])->toBe([RAILWAY_POSTGRES, SourceDatabaseEngine::Postgres, '17', ['railway']])
        ->and($postgres->hostnames)->toBe(['postgres.railway.internal', 'maglev.proxy.rlwy.net:34521'])
        ->and($postgres->users[0]->name)->toBe('postgres')
        ->and($postgres->access->public)->toBeTrue()
        ->and($values->reveal($postgres->access->url))->toBe('postgresql://postgres:Rw-pg-dev-6f1d0c84b2a9@maglev.proxy.rlwy.net:34521/railway')
        ->and($postgres->sizeBytes)->toBe(412 * 1024 * 1024);

    expect([$redis->engine, $redis->access->public, $redis->access->unlock])->toBe([SourceDatabaseEngine::Redis, false, DataUnlock::RailwayPublicNetworking])
        ->and($redis->hostnames)->toBe(['redis.railway.internal']);

    // Staging keeps its own refs and values.
    $stagingWeb = railwayService($inventory, 'web', 1);
    expect($stagingWeb->ref)->toBe(RAILWAY_WEB.'@f2d8b4a0-3c6e-4d9f-8b2a-4e7c9f1d3b85')
        ->and($stagingWeb->git?->branch)->toBe('develop')
        ->and($reference($stagingWeb, 'DATABASE_URL'))->toBe([[ReferencePart::Url, 'DATABASE_URL', RAILWAY_POSTGRES.'@f2d8b4a0-3c6e-4d9f-8b2a-4e7c9f1d3b85', false]])
        ->and($environments[1]->databases[0]->access->public)->toBeFalse();
});

it('limits an account token to the chosen workspace', function (): void {
    $source = RecordedSource::railway();

    resolve(RailwayReader::class)->discover(railwayConnection('9e2d4b6a-1c3f-4a8e-b7d5-6f0a2c4e8b91'), new SealedValues, RecordedSource::progress());

    expect($source->requests)->toBe(['account', 'projects']);
});

it('keeps every value in the vault', function (): void {
    [$inventory, $values] = railwayInventory();

    RecordedSource::secrets(RAILWAY_SECRETS)(json_encode($inventory->toArray(), JSON_THROW_ON_ERROR));
    RecordedSource::secrets(RAILWAY_SECRETS)(print_r($values, true));
});

it('pauses at Railway’s rate limit and continues from the checkpoint', function (): void {
    $source = RecordedSource::railway();
    $limited = true;
    $source->answer('project', function () use (&$limited) {
        if ($limited) {
            $limited = false;

            return Http::response('', 429, ['Retry-After' => '900']);
        }

        return null;
    });
    $values = new SealedValues;
    $reader = resolve(RailwayReader::class);

    $paused = $reader->discover(railwayConnection(), $values, RecordedSource::progress());

    expect($paused->isComplete())->toBeFalse()
        ->and($paused->resumeAt?->diffInSeconds(now()->addSeconds(900), absolute: true))->toBeLessThan(5)
        ->and($paused->checkpoint?->state)->toHaveKeys(['account', 'projects'])
        ->and($paused->checkpoint?->state)->not->toHaveKey('structure');

    RecordedSource::secrets(RAILWAY_SECRETS)(json_encode($paused->checkpoint?->toArray(), JSON_THROW_ON_ERROR));

    // Railway asked to wait: the next call stops before sending anything.
    $blocked = $reader->discover(railwayConnection(), $values, RecordedSource::progress(), $paused->checkpoint);
    expect($blocked->isComplete())->toBeFalse()->and($source->requests)->toBe(['account', 'projects', 'projects', 'project']);

    $this->travel(16)->minutes();
    $resumed = $reader->discover(railwayConnection(), $values, RecordedSource::progress(), $blocked->checkpoint);

    expect($resumed->isComplete())->toBeTrue()
        ->and($resumed->inventory?->projects)->toHaveCount(1)
        ->and($source->requests)->toBe(['account', 'projects', 'projects', 'project', 'project', 'environment', 'environment']);
});

it('stops before the hour’s budget runs out', function (): void {
    $source = RecordedSource::railway();
    $source->answer('account', fn () => Http::response($source->fixture('account.json'), 200, ['X-RateLimit-Limit' => '100', 'X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => (string) now()->addMinutes(20)->getTimestamp()]));

    $result = resolve(RailwayReader::class)->discover(railwayConnection(), new SealedValues, RecordedSource::progress());

    expect($result->isComplete())->toBeFalse()
        ->and($result->resumeAt?->diffInMinutes(now(), absolute: true))->toBeGreaterThan(19)
        ->and($source->requests)->toBe(['account']);

    // The plan's limit is learned from the answers: 100 requests an hour on the free plan.
    expect(RailwayRateLimiter::DEFAULT_LIMIT)->toBe(100);
});

it('plans one project with explicit links and asks for the sealed value', function (): void {
    [$inventory, $values] = railwayInventory();

    $result = ImportPlanner::plan($inventory, $values, new ImportChoices, ImportInventories::context(['acme/storefront']));
    $plan = $result->plan;

    expect(array_map(fn (PlannedProject $project): string => $project->name, $plan->projects))->toBe(['storefront']);

    $services = $plan->projects[0]->blueprint->services;
    expect(array_map(fn (BlueprintService $service): string => $service->key, $services))->toBe(['postgres', 'redis', 'web', 'worker', 'nightly-report'])
        ->and(array_find($services, fn ($service): bool => $service->key === 'nightly-report')?->parent)->toBe('web');

    $links = array_map(fn (InferredLink $link): array => [$link->kind, $link->evidence], $plan->links);
    expect($links)->toContain([LinkKind::Explicit, 'DATABASE_URL in web references Postgres.'], [LinkKind::Explicit, 'WEB_INTERNAL_URL in worker references web.']);

    $data = array_find($plan->data, fn ($item): bool => $item->source === RAILWAY_POSTGRES);
    expect([$data->path, $data->sourceDatabase])->toBe([DataPath::Url, 'railway'])
        ->and($result->values->reveal($data->urlRef))->toContain('maglev.proxy.rlwy.net:34521');

    $questions = array_map(fn (NeedsYouQuestion $question): array => [$question->type, $question->variable], $plan->questions);
    expect($questions)->toContain([NeedsYouType::ValueUnknown, 'STRIPE_SECRET_KEY'])
        ->and(array_filter($plan->questions, fn (NeedsYouQuestion $question): bool => $question->type === NeedsYouType::ReachDatabase))->toBe([])
        ->and(array_map(fn (PlannedDomainItem $domain): string => $domain->hostname, $plan->domains))->toBe(['shop.acme.dev']);

    RecordedSource::secrets(RAILWAY_SECRETS)(json_encode($plan->toArray(), JSON_THROW_ON_ERROR));
});
