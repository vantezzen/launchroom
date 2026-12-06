<?php

declare(strict_types=1);

use App\Contracts\Imports\RepositoryFiles;
use App\Data\Blueprints\BlueprintNote;
use App\Data\Blueprints\BlueprintService;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\ImportServerData;
use App\Data\Imports\InferredLink;
use App\Data\Imports\NeedsYouAnswer;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\PlannedDataItem;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceUnsupported;
use App\Data\Imports\SourceVariable;
use App\Data\Imports\SourceVariableReference;
use App\Data\Imports\SourceVolume;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\LinkKind;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Imports\NeedsYouType;
use App\Enums\Imports\PlannedServiceStatus;
use App\Enums\Imports\ReferencePart;
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceFailureReason;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\SourceVolumeKind;
use App\Enums\ServiceKind;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Render\RenderApi;
use App\Services\Imports\Readers\Render\RenderReader;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Support\Imports\ImportPlanner;
use App\Support\Imports\PlannerContext;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Illuminate\Support\Facades\Http;
use Tests\Support\ImportInventories;
use Tests\Support\RecordedSource;

/*
| docs/25 §2.2: the Render reader against answers built from Render's
| documented REST API shapes (tests/Fixtures/imports/render/README.md): a
| project with an environment group, a private service, a cron job, a
| Postgres behind an IP allow list and Key Value, a static site outside
| any project, render.yaml references and the plan.
*/

const RENDER_SECRETS = ['Rnd-pg-prod-2b7e9c41', 'Rnd-kv-3e4f5a6b', 'rnd-session-1c2d3e4f', 'rnd-meili-7a8b9c0d', 'rnd-sentry-5f4e3d2c', 'MIIBrnd', 'render-test-key'];

const RENDER_OWNER = 'tea-cq1a2b3c4d5e6f7g8h90';

const RENDER_WEB = 'srv-cq4a2b3c4d5e6f7g8h93';

const RENDER_SEARCH = 'srv-cq5a2b3c4d5e6f7g8h94';

const RENDER_CRON = 'crn-cq6a2b3c4d5e6f7g8h95';

const RENDER_DOCS = 'srv-cq7a2b3c4d5e6f7g8h96';

const RENDER_PG = 'dpg-cq8a2b3c4d5e6f7g8h97-a';

const RENDER_KV = 'red-cq9a2b3c4d5e6f7g8h98';

function renderConnection(?string $scope = null, ?RepositoryFiles $files = null): SourceConnection
{
    return new SourceConnection(ImportSourceKind::Render, 'render-test-key', scope: $scope, files: $files);
}

/**
 * @return array{SourceInventory, SealedValues}
 */
function renderInventory(?RepositoryFiles $files = null): array
{
    $source = RecordedSource::render();
    $values = new SealedValues;
    $result = resolve(RenderReader::class)->discover(renderConnection(files: $files), $values, RecordedSource::progress());

    expect($result->isComplete())->toBeTrue()
        ->and($source->unmatched)->toBe([]);

    return [$result->inventory, $values];
}

function renderService(SourceInventory $inventory, string $ref): SourceService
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

function renderDatabase(SourceInventory $inventory, string $ref): SourceDatabase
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

function renderVariable(SourceService $service, string $key, bool $preview = false): SourceVariable
{
    return array_find($service->variables, fn (SourceVariable $variable): bool => $variable->key === $key && $variable->preview === $preview) ?? throw new RuntimeException("No variable {$key}");
}

it('is registered for Render', function (): void {
    expect(resolve(SourceReaderRegistry::class)->for(ImportSourceKind::Render))->toBeInstanceOf(RenderReader::class);
});

it('verifies an API key and takes its only workspace', function (): void {
    RecordedSource::render();

    $account = resolve(RenderReader::class)->verify(renderConnection());

    expect([$account->name, $account->scope, $account->scopes, $account->missing])->toBe(['Acme', RENDER_OWNER, ['Workspace Acme'], []]);

    Http::assertSent(fn ($request): bool => str_starts_with($request->url(), RenderApi::BASE.'/owners') && $request->header('Authorization') === ['Bearer render-test-key']);
});

it('refuses a key Render doesn’t accept', function (): void {
    RecordedSource::render()->answer('/owners', fn () => Http::response(['message' => 'unauthorized'], 401));

    expect(fn () => resolve(RenderReader::class)->verify(renderConnection()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect([$e->reason, $e->getMessage()])->toBe([SourceFailureReason::Unauthorized, RenderApi::rejected()]);
        });
});

it('refuses a workspace the key doesn’t reach', function (): void {
    RecordedSource::render();

    expect(fn () => resolve(RenderReader::class)->verify(renderConnection('tea-someoneelse')))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect($e->reason)->toBe(SourceFailureReason::MissingScope);
        });
});

it('stops at Render’s rate limit with when to continue', function (): void {
    RecordedSource::render()->answer('/services', fn () => Http::response(['message' => 'rate limit exceeded'], 429));

    expect(fn () => resolve(RenderReader::class)->discover(renderConnection(), new SealedValues, RecordedSource::progress()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect([$e->reason, $e->retryAt?->isFuture()])->toBe([SourceFailureReason::RateLimited, true]);
        });
});

it('reads the project, its services and the static site outside any project', function (): void {
    [$inventory, $values] = renderInventory();

    expect(array_map(fn (SourceProject $project): string => $project->name, $inventory->projects))->toBe(['shop', 'docs-site'])
        ->and($inventory->account)->toBe('Acme');

    $production = $inventory->projects[0]->environments[0];
    expect([$production->name, $production->isProduction])->toBe(['Production', true])
        ->and(array_map(fn (SourceService $service): array => [$service->name, $service->kind], $production->services))->toBe([
            ['shop-web', SourceServiceKind::App], ['shop-search', SourceServiceKind::App], ['shop-nightly', SourceServiceKind::Cron],
        ]);

    $web = renderService($inventory, RENDER_WEB);
    expect([$web->git?->provider, $web->git?->repository, $web->git?->branch, $web->build?->builder, $web->build?->buildCommand, $web->start, $web->release, $web->port, $web->healthPath, $web->replicas])
        ->toBe(['github', 'acme/shop', 'main', SourceBuilder::Auto, 'npm ci && npm run build', 'npm start', 'npm run migrate', 10000, '/healthz', 2])
        ->and(array_map(fn (SourceDomain $domain): array => [$domain->hostname, $domain->generated, $domain->redirectTo], $web->domains))->toBe([
            ['shop-web.onrender.com', true, null], ['shop.acme.dev', false, null], ['www.shop.acme.dev', false, 'shop.acme.dev'],
        ])
        ->and(array_map(fn (SourceVolume $volume): array => [$volume->mountPath, $volume->kind, $volume->sizeBytes], $web->volumes))->toBe([
            ['/var/data/uploads', SourceVolumeKind::Volume, 10 * 1073741824],
            ['/etc/secrets/certs.pem', SourceVolumeKind::File, null],
        ])
        ->and($values->reveal($web->volumes[1]->content))->toContain('BEGIN CERTIFICATE')
        ->and($web->hostnames)->toBe(['shop-web', 'shop-web:10000']);

    $search = renderService($inventory, RENDER_SEARCH);
    expect([$search->build?->builder, $search->build?->dockerfile, $search->git?->rootDirectory, $search->port, $search->replicas, $search->domains, $search->hostnames])
        ->toBe([SourceBuilder::Dockerfile, 'search/Dockerfile', '', 7700, 1, [], ['shop-search-x1y2', 'shop-search-x1y2:7700']])
        ->and(array_map(fn (SourceUnsupported $unsupported): string => $unsupported->detail, $search->unsupported))->toBe(['Autoscales between 1 and 3 instances at Render; launchroom runs 1. Change the replicas after the import.']);

    $cron = renderService($inventory, RENDER_CRON);
    expect([$cron->schedule, $cron->start, $cron->git?->repository])->toBe(['0 3 * * *', 'npm run report:nightly', 'acme/shop']);

    $docs = renderService($inventory, RENDER_DOCS);
    expect([$docs->kind, $docs->build?->builder, $docs->build?->buildCommand])->toBe([SourceServiceKind::StaticSite, SourceBuilder::StaticFiles, 'npm ci && npm run docs:build'])
        ->and(array_map(fn (SourceDomain $domain): string => $domain->hostname, $docs->domains))->toBe(['docs-site.onrender.com', 'docs.acme.dev'])
        ->and($docs->unsupported[0]->detail)->toBe('Redirect /old-guide/* → /guide/:splat: add it to the app or its proxy rules.');

    expect($inventory->warnings)->toContain('shop-web makes preview environments at Render; launchroom makes its own previews of pull requests.');
});

it('makes the environment group shared variables its services reference', function (): void {
    [$inventory, $values] = renderInventory();
    $production = $inventory->projects[0]->environments[0];

    expect(array_map(fn (SourceVariable $variable): string => $variable->key, $production->sharedVariables))->toBe(['SUPPORT_EMAIL', 'SENTRY_DSN']);

    $support = renderVariable(renderService($inventory, RENDER_CRON), 'SUPPORT_EMAIL');
    expect(array_map(fn (SourceVariableReference $reference): array => [$reference->part, $reference->key, $reference->shared], $support->references))->toBe([[ReferencePart::Value, 'SUPPORT_EMAIL', true]])
        ->and($values->reveal($support->value))->toBe('help@acme.dev')
        ->and(array_map(fn (SourceVariable $variable): string => $variable->key, renderService($inventory, RENDER_SEARCH)->variables))->toBe(['MEILI_MASTER_KEY']);
});

it('mounts the group’s secret files on its services and leaves out what can’t be a config file', function (): void {
    $source = RecordedSource::render();
    $group = $source->fixture('env-group.shop-shared.json');
    $group['secretFiles'] = [['name' => 'gcp.json', 'content' => '{"private_key": "rnd-gcp-key-8a7b6c5d"}'], ['name' => 'big.bin', 'content' => str_repeat('x', 70000)]];
    $source->answer('/env-groups/evg-cqaa2b3c4d5e6f7g8h99', fn () => Http::response($group));

    $values = new SealedValues;
    $inventory = resolve(RenderReader::class)->discover(renderConnection(), $values, RecordedSource::progress())->inventory;
    $cron = renderService($inventory, RENDER_CRON);

    expect(array_map(fn (SourceVolume $volume): string => $volume->mountPath, $cron->volumes))->toBe(['/etc/secrets/gcp.json'])
        ->and($values->reveal($cron->volumes[0]->content))->toContain('rnd-gcp-key-8a7b6c5d')
        ->and(array_map(fn (SourceUnsupported $unsupported): string => $unsupported->detail, $cron->unsupported))->toBe(['The secret file big.bin of shop-nightly is binary or larger than 64 KiB, so it isn’t imported. Add it as a volume file after the import.'])
        ->and(json_encode($inventory->toArray(), JSON_THROW_ON_ERROR))->not->toContain('rnd-gcp-key-8a7b6c5d');

    // The cron stays a cron of its app (it was an orphan cron when any mount ruled children out); crons run without config files, so the file is a note.
    $plan = ImportPlanner::plan($inventory, $values, new ImportChoices, ImportInventories::context(['acme/shop', 'acme/docs']))->plan;
    $nightly = array_find(array_find($plan->projects, fn ($project): bool => $project->name === 'shop')->blueprint->services, fn (BlueprintService $service): bool => $service->key === 'shop-nightly');

    expect($nightly?->kind)->toBe(ServiceKind::Cron)
        ->and($nightly?->parent)->toBe('shop-web')
        ->and($nightly?->volumes)->toBe([])
        ->and($nightly?->files)->toBe([])
        ->and(array_map(fn (BlueprintNote $note): string => $note->message, $nightly->notes ?? []))->toContain('The file at /etc/secrets/gcp.json isn’t imported: crons run without config files here. Add what it holds as variables, or as a config file on its app.')
        ->and(collect($plan->services)->firstWhere('ref', RENDER_CRON)?->status)->not->toBe(PlannedServiceStatus::CantImport);
});

it('reads Postgres behind an allow list and Key Value', function (): void {
    [$inventory, $values] = renderInventory();

    $postgres = renderDatabase($inventory, RENDER_PG);
    expect([$postgres->engine, $postgres->version, $postgres->databases, $postgres->users[0]->name, $postgres->sizeBytes])->toBe([SourceDatabaseEngine::Postgres, '16', ['shop'], 'shop', 15 * 1073741824])
        ->and([$postgres->access->public, $postgres->access->unlock, $postgres->access->allowList])->toBe([false, DataUnlock::RenderIpAllowList, ['198.51.100.0/24']])
        ->and($postgres->access->allows('198.51.100.7'))->toBeTrue()
        ->and($postgres->access->allows('203.0.113.9'))->toBeFalse()
        ->and($values->reveal($postgres->access->url))->toContain('.frankfurt-postgres.render.com/shop')
        ->and($postgres->hostnames)->toContain(RENDER_PG, RENDER_PG.':5432');

    $cache = renderDatabase($inventory, RENDER_KV);
    expect([$cache->engine, $cache->version, $cache->persistent])->toBe([SourceDatabaseEngine::Valkey, '8.1', false])
        ->and($cache->hostnames)->toContain(RENDER_KV, RENDER_KV.':6379');
});

it('keeps every value in the vault', function (): void {
    [$inventory] = renderInventory();

    RecordedSource::secrets(RENDER_SECRETS)(json_encode($inventory->toArray(), JSON_THROW_ON_ERROR));
});

it('takes references and preview values from render.yaml', function (): void {
    $files = new readonly class implements RepositoryFiles
    {
        public function read(SourceGit $git, string $path): ?string
        {
            return $git->lookupKey() === 'github:acme/shop' && $path === 'render.yaml' ? <<<'YAML'
                services:
                  - type: web
                    name: shop-web
                    envVars:
                      - key: DATABASE_URL
                        fromDatabase: {name: shop-db, property: connectionString}
                      - key: SEARCH_URL
                        fromService: {type: pserv, name: shop-search, property: hostport}
                      - key: NODE_ENV
                        value: production
                        previewValue: preview
                      - key: REDIS_URL
                        fromService: {type: keyvalue, name: shop-cache, property: connectionString}
                YAML : null;
        }
    };

    [$inventory, $values] = renderInventory($files);
    $web = renderService($inventory, RENDER_WEB);

    expect(array_map(fn (SourceVariableReference $reference): array => [$reference->part, $reference->target], renderVariable($web, 'DATABASE_URL')->references))->toBe([[ReferencePart::Url, RENDER_PG]])
        ->and(array_map(fn (SourceVariableReference $reference): array => [$reference->part, $reference->target], renderVariable($web, 'REDIS_URL')->references))->toBe([[ReferencePart::Url, RENDER_KV]])
        ->and(array_map(fn (SourceVariableReference $reference): array => [$reference->part, $reference->target], renderVariable($web, 'SEARCH_URL')->references))->toBe([[ReferencePart::PrivateHost, RENDER_SEARCH], [ReferencePart::Port, RENDER_SEARCH]])
        ->and($values->reveal(renderVariable($web, 'SEARCH_URL')->template))->toBe('${{'.RENDER_SEARCH.'.host}}:${{'.RENDER_SEARCH.'.port}}')
        ->and($values->reveal(renderVariable($web, 'NODE_ENV', true)->value))->toBe('preview');
});

it('plans one project with its links and asks to open the allow list', function (): void {
    [$inventory, $values] = renderInventory();

    $result = ImportPlanner::plan($inventory, $values, new ImportChoices, ImportInventories::context(['acme/shop', 'acme/docs']));
    $plan = $result->plan;

    $shop = array_find($plan->projects, fn ($project): bool => $project->name === 'shop');
    expect($shop)->not->toBeNull();

    $services = $shop->blueprint->services;
    $keys = array_map(fn (BlueprintService $service): string => $service->key, $services);
    expect($keys)->toContain('shop-web', 'shop-search', 'shop-db', 'shop-cache')
        ->and(array_find($services, fn (BlueprintService $service): bool => $service->key === 'shop-nightly')?->parent)->toBe('shop-web');

    $links = array_map(fn (InferredLink $link): array => [$link->kind, $link->from, $link->to], $plan->links);
    expect($links)->toContain([LinkKind::Hostname, RENDER_WEB, RENDER_PG], [LinkKind::Hostname, RENDER_WEB, RENDER_SEARCH]);

    $reach = array_find($plan->questions, fn (NeedsYouQuestion $question): bool => $question->type === NeedsYouType::ReachDatabase && $question->subject === RENDER_PG);
    expect($reach?->unlock)->toBe(DataUnlock::RenderIpAllowList);

    RecordedSource::secrets(RENDER_SECRETS)(json_encode($plan->toArray(), JSON_THROW_ON_ERROR));
});

it('copies straight from Postgres once its allow list lets every server the copy may use in', function (): void {
    [$inventory, $values] = renderInventory();
    $servers = static fn (string ...$ips): array => array_map(
        static fn (int $i, string $ip): ImportServerData => new ImportServerData('srv_01JB7Z6X9Q3T8M5N2P4R6S8V0'.$i, "fra-{$i}", 6000, 80_000, 'linux/amd64', publicIp: $ip),
        array_keys($ips),
        $ips,
    );
    $reachOf = static fn ($plan): ?NeedsYouQuestion => array_find($plan->questions, fn (NeedsYouQuestion $question): bool => $question->type === NeedsYouType::ReachDatabase && $question->subject === RENDER_PG);
    $pathOf = static fn ($plan): ?DataPath => array_find($plan->data, fn (PlannedDataItem $item): bool => $item->source === RENDER_PG)?->path;
    $context = static fn (array $servers): PlannerContext => ImportInventories::context(['acme/shop', 'acme/docs'], ['servers' => $servers]);

    // The fixture's list is 198.51.100.0/24.
    $open = ImportPlanner::plan($inventory, $values, new ImportChoices, $context($servers('198.51.100.7')))->plan;
    $oneOutside = ImportPlanner::plan($inventory, $values, new ImportChoices, $context($servers('198.51.100.7', '203.0.113.9')))->plan;
    $picked = ImportPlanner::plan($inventory, $values, new ImportChoices(answers: [
        new NeedsYouAnswer(NeedsYouType::ChooseServer->value.':'.array_find($oneOutside->projects, fn ($project): bool => $project->name === 'shop')->key, NeedsYouChoice::UseServer, serverId: 'srv_01JB7Z6X9Q3T8M5N2P4R6S8V00'),
    ]), $context($servers('198.51.100.7', '203.0.113.9')))->plan;

    expect($reachOf($open))->toBeNull()
        ->and($pathOf($open))->toBe(DataPath::Url)
        ->and($reachOf($oneOutside)?->unlock)->toBe(DataUnlock::RenderIpAllowList)
        ->and($reachOf($picked))->toBeNull()
        ->and($pathOf($picked))->toBe(DataPath::Url);
});
