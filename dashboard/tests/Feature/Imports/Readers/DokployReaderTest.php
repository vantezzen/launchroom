<?php

declare(strict_types=1);

use App\Data\Blueprints\BlueprintService;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\InferredLink;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\PlannedDataItem;
use App\Data\Imports\PlannedDomainItem;
use App\Data\Imports\PlannedProject;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDatabaseUser;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceVariable;
use App\Data\Imports\SourceVolume;
use App\Enums\DatabaseEngine;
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
use App\Enums\Imports\SourceVolumeKind;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Dokploy\DokployApi;
use App\Services\Imports\Readers\Dokploy\DokployReader;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Support\Imports\ImportPlanner;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\Support\ImportInventories;
use Tests\Support\RecordedSource;

/*
| docs/25 §2.3: the Dokploy reader against the recorded answers of the dev
| Dokploy (tests/Fixtures/imports/dokploy, seeded by dev/import-sources).
*/

/** Seeded values that must never leave the vault. */
const DOKPLOY_SECRETS = ['Shop-pg-dev-2f7c9a41', 'Blog-pg-dev-91d3e5c0', 'Shop-redis-dev-5b8e1d07', 'dev-session-secret-0f4b8c2e6a1d9f37', 'Crm-mysql-root-dev-1b7c3d9e', 'Tools-pg-dev-6c0a2b9e', 'launchroom-dev-secret', 'dokploy-test-key'];

function dokployConnection(): SourceConnection
{
    return new SourceConnection(ImportSourceKind::Dokploy, 'dokploy-test-key', RecordedSource::DOKPLOY_URL);
}

/**
 * @return array{SourceInventory, SealedValues, RecordedSource}
 */
function dokployInventory(?RecordedSource $source = null): array
{
    $source ??= RecordedSource::dokploy();
    $values = new SealedValues;
    $result = resolve(DokployReader::class)->discover(dokployConnection(), $values, RecordedSource::progress());

    expect($result->isComplete())->toBeTrue()
        ->and($source->unmatched)->toBe([]);

    return [$result->inventory, $values, $source];
}

function dokployService(SourceInventory $inventory, string $name): SourceService
{
    foreach ($inventory->projects as $project) {
        foreach ($project->environments as $environment) {
            foreach ($environment->services as $service) {
                if ($service->name === $name) {
                    return $service;
                }
            }
        }
    }

    throw new RuntimeException("No service {$name}");
}

function dokployDatabase(SourceInventory $inventory, string $name): SourceDatabase
{
    foreach ($inventory->projects as $project) {
        foreach ($project->environments as $environment) {
            foreach ($environment->databases as $database) {
                if ($database->name === $name) {
                    return $database;
                }
            }
        }
    }

    throw new RuntimeException("No database {$name}");
}

it('is registered for Dokploy', function (): void {
    expect(resolve(SourceReaderRegistry::class)->for(ImportSourceKind::Dokploy))->toBeInstanceOf(DokployReader::class);
});

it('verifies an owner key with the organization name', function (): void {
    $source = RecordedSource::dokploy();

    $account = resolve(DokployReader::class)->verify(dokployConnection());

    expect($account->name)->toBe('My Organization')
        ->and($account->scope)->toBe('pV21V2Jf1nUiitc7uqsDZ')
        ->and($account->scopes)->toBe(['owner'])
        ->and($account->missing)->toBe([])
        ->and($source->requests)->toHaveCount(2)
        ->and($source->unmatched)->toBe([]);

    Http::assertSent(fn ($request): bool => $request->header('x-api-key') === ['dokploy-test-key']);
});

it('names what a member key would miss', function (): void {
    $source = RecordedSource::dokploy();
    $organizations = $source->fixture('organization.all.json');
    $organizations[0]['members'][0]['role'] = 'member';
    $source->answer('/organization.all', fn () => Http::response($organizations));

    $account = resolve(DokployReader::class)->verify(dokployConnection());

    expect($account->missing)->toHaveCount(1)
        ->and($account->missing[0]->scope)->toBe('owner or admin');

    expect(fn () => resolve(DokployReader::class)->discover(dokployConnection(), new SealedValues, RecordedSource::progress()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect($e->reason)->toBe(SourceFailureReason::MissingScope);
        });
});

it('says a rejected key may be one with Dokploy’s rate limit on', function (): void {
    RecordedSource::dokploy()->answer('/settings.getDokployVersion', fn () => Http::response(['message' => 'Unauthorized', 'code' => 'UNAUTHORIZED'], 401));

    expect(fn () => resolve(DokployReader::class)->verify(dokployConnection()))
        ->toThrow(fn (SourceReaderFailed $e) => expect($e->reason)->toBe(SourceFailureReason::Unauthorized)
            ->and($e->getMessage())->toBe(DokployApi::REJECTED)->toContain('10 requests a day')->not->toContain('dokploy-test-key'));
});

it('says when the key stops working partway through discovery', function (): void {
    RecordedSource::dokploy()->answer('/postgres.one', fn () => Http::response(['message' => 'Unauthorized'], 401));

    expect(fn (): array => dokployInventory())
        ->toThrow(function (SourceReaderFailed $e): void {
            expect($e->reason)->toBe(SourceFailureReason::Unauthorized)->and($e->getMessage())->toBe(DokployApi::STOPPED);
        });
});

it('fails with a typed reason when the address is not Dokploy', function (int $status, string $body): void {
    RecordedSource::dokploy()->answer('/settings.getDokployVersion', fn () => Http::response($body, $status, ['Content-Type' => 'text/html']));

    expect(fn () => resolve(DokployReader::class)->verify(dokployConnection()))
        ->toThrow(fn (SourceReaderFailed $e) => expect($e->reason)->toBe(SourceFailureReason::UnexpectedResponse)->and($e->getMessage())->not->toContain('<html'));
})->with([
    'a 404' => [404, '<html>Not found</html>'],
    'an HTML page' => [200, '<html><body>Welcome</body></html>'],
    'a JSON answer that is no version' => [200, '{"ok":true}'],
]);

it('fails with a typed reason when the panel is unreachable or redirects', function (): void {
    $source = RecordedSource::dokploy()->answer('/settings.getDokployVersion', fn () => throw new ConnectionException('Connection refused'));

    expect(fn () => resolve(DokployReader::class)->verify(dokployConnection()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect($e->reason)->toBe(SourceFailureReason::Unreachable);
        });

    $source->answer('/settings.getDokployVersion', fn () => Http::response('', 302, ['Location' => 'https://elsewhere.example']));

    expect(fn () => resolve(DokployReader::class)->verify(dokployConnection()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect($e->reason)->toBe(SourceFailureReason::UnexpectedResponse)->and($e->getMessage())->toContain('redirect');
        });

    // A panel on a private address needs the owner's override.
    expect(fn () => resolve(DokployReader::class)->verify(new SourceConnection(ImportSourceKind::Dokploy, 'k', 'https://10.0.0.5')))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect($e->reason)->toBe(SourceFailureReason::Unreachable);
        });
});

it('reads the seeded projects, apps, stack and databases', function (): void {
    [$inventory, $values] = dokployInventory();

    expect($inventory->source)->toBe(ImportSourceKind::Dokploy)
        ->and($inventory->account)->toBe('My Organization')
        ->and(array_map(fn (SourceProject $project): string => $project->name, $inventory->projects))->toBe(['legacy', 'tools', 'blog', 'shop'])
        ->and($inventory->sourceHosts)->toContain('dokploy.example.test', '.traefik.me', '.sslip.io');

    $shop = $inventory->projects[3]->production();
    expect($shop?->isProduction)->toBeTrue()
        ->and(array_map(fn ($variable) => $variable->key, $shop->sharedVariables ?? []))->toBe(['SUPPORT_EMAIL', 'STORE_CURRENCY']);

    $web = dokployService($inventory, 'shop-web');
    expect($web->kind)->toBe(SourceServiceKind::App)
        ->and($web->git?->provider)->toBe('git')
        ->and($web->git?->repository)->toBe('http://git-fixtures:8080/node-hello.git')
        ->and($web->git?->branch)->toBe('main')
        ->and($web->git?->rootDirectory)->toBe('')
        ->and($web->build?->builder)->toBe(SourceBuilder::Nixpacks)
        ->and($web->port)->toBe(3000)
        ->and($web->hostnames)->toBe(['shop-web-xvonsi']);

    // The to-non-www preset becomes the www redirect.
    expect(array_map(fn (SourceDomain $domain): array => [$domain->hostname, $domain->www, $domain->redirectTo, $domain->generated], $web->domains))
        ->toBe([['shop.example.com', true, null, false], ['www.shop.example.com', false, 'shop.example.com', false]]);

    $support = array_find($web->variables, fn ($variable): bool => $variable->key === 'SUPPORT_EMAIL');
    expect($support->references)->toHaveCount(1)
        ->and($support->references[0]->part)->toBe(ReferencePart::Value)
        ->and($support->references[0]->shared)->toBeTrue()
        ->and($values->reveal($support->template))->toBe('${{project.SUPPORT_EMAIL}}')
        ->and($values->reveal($support->value))->toBe('help@shop.example');

    // Build arguments arrive as variables.
    expect($values->reveal(array_find($web->variables, fn ($variable): bool => $variable->key === 'NEXT_PUBLIC_STORE_NAME')?->value))->toBe('Dev Shop');

    $worker = dokployService($inventory, 'shop-worker');
    expect($worker->kind)->toBe(SourceServiceKind::Image)
        ->and($worker->image?->reference)->toBe('traefik/whoami:v1.11.0')
        ->and(array_map(fn (SourceVolume $volume): array => [$volume->name, $volume->mountPath, $volume->kind], $worker->volumes))
        ->toBe([['shop-uploads', '/app/uploads', SourceVolumeKind::Volume], ['worker.json', '/etc/shop/worker.json', SourceVolumeKind::File]])
        ->and($values->reveal($worker->volumes[1]->content))->toContain('"orders"')
        ->and($worker->tasks)->toHaveCount(1)
        ->and($worker->tasks[0]->name)->toBe('nightly-cleanup')
        ->and($worker->tasks[0]->cron)->toBe('0 3 * * *')
        ->and($worker->tasks[0]->timeZone)->toBe('Europe/Berlin')
        ->and($worker->tasks[0]->command)->toBe('node scripts/cleanup.js --older-than 30d');

    $stack = dokployService($inventory, 'tools-stack');
    expect($stack->kind)->toBe(SourceServiceKind::Compose)
        ->and($values->reveal($stack->compose?->file))->toContain('postgres:17-alpine')
        ->and($stack->domains[0]->hostname)->toBe('status.example.com')
        ->and($stack->domains[0]->composeService)->toBe('app')
        ->and(array_map(fn (SourceVariable $variable): string => $variable->key, $stack->variables))->toBe(['TOOLS_DB_PASSWORD', 'TOOLS_ADMIN_TOKEN']);
});

it('reads every database engine with its access and backups', function (): void {
    [$inventory, $values] = dokployInventory();

    $db = dokployDatabase($inventory, 'shop-db');
    expect($db->engine)->toBe(SourceDatabaseEngine::Postgres)
        ->and($db->version)->toBe('17')
        ->and($db->databases)->toBe(['shop'])
        ->and($db->hostnames)->toBe(['shop-db-jrtvzs', 'dokploy.example.test:5433'])
        ->and($db->users[0]->name)->toBe('shop')
        ->and($values->reveal($db->users[0]->password))->toBe('Shop-pg-dev-2f7c9a41')
        ->and($db->access->public)->toBeTrue()
        ->and($values->reveal($db->access->url))->toBe('postgresql://shop:Shop-pg-dev-2f7c9a41@dokploy.example.test:5433/shop')
        ->and($db->access->backups)->toHaveCount(1);

    $backup = $db->access->backups[0];
    expect($backup->objectKey)->toBe('daily/shop-db-jrtvzs/backup-input-multi-byte-feed-yk78cq-2026-12-05T13-47-01-348Z.sql.gz')
        ->and($backup->database)->toBe('shop')
        ->and($backup->sizeBytes)->toBe(3252)
        ->and($backup->takenAt)->toBe('2026-12-05T13:47:01Z')
        ->and($backup->storage->bucket)->toBe('dokploy-backups')
        ->and($backup->storage->endpoint)->toBe('http://versitygw:7070')
        ->and($backup->storage->pathStyle)->toBeTrue()
        ->and($values->reveal($backup->storage->accessKey))->toBe('launchroom-dev')
        ->and($values->reveal($backup->storage->secretKey))->toBe('launchroom-dev-secret');

    $cache = dokployDatabase($inventory, 'shop-cache');
    expect($cache->engine)->toBe(SourceDatabaseEngine::Redis)
        ->and($cache->access->public)->toBeFalse()
        ->and($cache->access->unlock)->toBe(DataUnlock::DokployExternalPort)
        ->and($values->reveal($cache->access->url))->toBe('redis://default:Shop-redis-dev-5b8e1d07@shop-cache-vus7f0:6379/');

    $mysql = dokployDatabase($inventory, 'crm-mysql');
    expect([$mysql->engine, $mysql->version, $mysql->databases, array_map(fn (SourceDatabaseUser $user): string => $user->name, $mysql->users)])
        ->toBe([SourceDatabaseEngine::MySql, '8.4', ['crm'], ['root', 'crm']])
        ->and($values->reveal($mysql->access->url))->toBe('mysql://root:Crm-mysql-root-dev-1b7c3d9e@crm-mysql-72qfjw:3306/crm');

    $maria = dokployDatabase($inventory, 'wiki-mariadb');
    expect([$maria->engine, $maria->version, $maria->databases])->toBe([SourceDatabaseEngine::MariaDb, '11.4', ['wiki']])
        ->and($values->reveal($maria->access->url))->toStartWith('mariadb://root:');

    $mongo = dokployDatabase($inventory, 'events-mongo');
    expect([$mongo->engine, $mongo->version, $mongo->databases])->toBe([SourceDatabaseEngine::MongoDb, '7.0', []])
        ->and($values->reveal($mongo->access->url))->toBe('mongodb://events:Events-mongo-dev-2c8f5a06@events-mongo-bpxv3o:27017/?authSource=admin&directConnection=true');
});

it('keeps every value in the vault', function (): void {
    [$inventory, $values] = dokployInventory();

    RecordedSource::secrets(DOKPLOY_SECRETS)(json_encode($inventory->toArray(), JSON_THROW_ON_ERROR));
    RecordedSource::secrets(DOKPLOY_SECRETS)(print_r($values, true));
    expect(count($values->refs()))->toBeGreaterThan(20);
});

it('plans the shared database as one project with both logical databases', function (): void {
    [$inventory, $values] = dokployInventory();

    $result = ImportPlanner::plan($inventory, $values, new ImportChoices, ImportInventories::context());
    $plan = $result->plan;
    $shop = array_find($plan->projects, fn ($project): bool => $project->name === 'shop');

    expect(array_map(fn (PlannedProject $project): string => $project->name, $plan->projects))->toBe(['legacy', 'tools', 'shop'])
        ->and($shop->sourceProjects)->toBe(['MIgVGXZqjA05cY-Viqdbj', 'b88uUyY8kMd0nCMI3xsu-'])
        ->and($shop->joinedBecause)->toContain('shop-db')
        ->and(array_map(fn (BlueprintService $service): string => $service->key, $shop->blueprint->services))->toContain('shop-db', 'shop-cache', 'shop-web', 'shop-worker', 'blog-web');

    $data = array_values(array_filter($plan->data, fn (PlannedDataItem $item): bool => $item->source === 'uGQO3BJMme0NHjzP3TpzD'));
    expect(array_map(fn (PlannedDataItem $item): array => [$item->sourceDatabase, $item->targetDatabase, $item->path], $data))
        ->toBe([['shop', 'shop', DataPath::Url], ['blog', 'blog', DataPath::Url]])
        ->and($result->values->reveal($data[1]->urlRef))->toBe('postgresql://shop:Shop-pg-dev-2f7c9a41@dokploy.example.test:5433/blog');

    $links = array_values(array_filter($plan->links, fn (InferredLink $link): bool => $link->to === 'uGQO3BJMme0NHjzP3TpzD'));
    expect(array_map(fn (InferredLink $link): LinkKind => $link->kind, $links))->each->toBe(LinkKind::Hostname)
        ->and(array_map(fn (InferredLink $link): string => $link->evidence, $links))->toContain('DATABASE_URL in blog-web points at shop-db.', 'DB_HOST in shop-worker names shop-db.');

    // D135: MariaDB stays MariaDB, at its own version.
    $legacy = array_find($plan->projects, fn ($project): bool => $project->name === 'legacy');
    $wiki = array_find($legacy->blueprint->services, fn (BlueprintService $service): bool => $service->origin?->ref === dokployDatabase($inventory, 'wiki-mariadb')->ref);
    expect([$wiki?->database?->engine, $wiki?->database?->version])->toBe([DatabaseEngine::MariaDb, '11.4']);

    // The never-deployed databases of legacy aren't reachable; the stack goes on as its own project.
    $types = array_map(fn (NeedsYouQuestion $question): string => $question->id, $plan->questions);
    expect($types)->toContain('reach_database:lRBliofx1-KKz_6nOwh3d', 'pick_repository:Fx4kfmId4QE7D2DD1Z7i0', 'volume_data:-O-h19oKcOzXyZ3tGD1IJ:/app/uploads')
        ->and(array_filter($plan->questions, fn (NeedsYouQuestion $question): bool => $question->type === NeedsYouType::ValueUnknown))->toBe([])
        ->and(array_map(fn (PlannedDomainItem $domain): string => $domain->hostname, $plan->domains))->toContain('shop.example.com', 'blog.example.com', 'status.example.com');

    RecordedSource::secrets(DOKPLOY_SECRETS)(json_encode($plan->toArray(), JSON_THROW_ON_ERROR));
});
