<?php

declare(strict_types=1);

use App\Data\Blueprints\BlueprintNote;
use App\Data\Blueprints\BlueprintService;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\InferredLink;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\PlannedDataItem;
use App\Data\Imports\PlannedDomainItem;
use App\Data\Imports\PlannedProject;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDomain;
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
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceFailureReason;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\SourceVolumeKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Portainer\PortainerReader;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Support\Imports\ImportPlanner;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Illuminate\Support\Facades\Http;
use Tests\Support\ImportInventories;
use Tests\Support\RecordedSource;

/*
| docs/25 §2.4: the Portainer reader against the recorded answers of the dev
| Portainer (tests/Fixtures/imports/portainer, seeded by dev/import-sources).
*/

/** Seeded values that must never leave the vault. */
const PORTAINER_SECRETS = ['Inventory-pg-dev-8d2f5b90', 'Ledger-pg-dev-1c7e4a36', 'dev-inventory-api-key-4f8b2d6e', 'portainer-test-key'];

const PORTAINER_LEDGER_API = '/endpoints/1/docker/containers/f1f12b01aeda15b5966c04fe4830cfcb93a9320285ebbda0e4eb1179cb95f949/json';

function portainerConnection(): SourceConnection
{
    return new SourceConnection(ImportSourceKind::Portainer, 'portainer-test-key', RecordedSource::PORTAINER_URL);
}

/**
 * @return array{SourceInventory, SealedValues, RecordedSource}
 */
function portainerInventory(?RecordedSource $source = null): array
{
    $source ??= RecordedSource::portainer();
    $values = new SealedValues;
    $result = resolve(PortainerReader::class)->discover(portainerConnection(), $values, RecordedSource::progress());

    expect($result->isComplete())->toBeTrue()
        ->and($source->unmatched)->toBe([]);

    return [$result->inventory, $values, $source];
}

function portainerItem(SourceInventory $inventory, string $name): SourceService|SourceDatabase
{
    foreach ($inventory->projects as $project) {
        foreach ($project->environments as $environment) {
            foreach ([...$environment->services, ...$environment->databases] as $item) {
                if ($item->name === $name) {
                    return $item;
                }
            }
        }
    }

    throw new RuntimeException("No item {$name}");
}

it('is registered for Portainer', function (): void {
    expect(resolve(SourceReaderRegistry::class)->for(ImportSourceKind::Portainer))->toBeInstanceOf(PortainerReader::class);
});

it('verifies an administrator’s token', function (): void {
    $source = RecordedSource::portainer();

    $account = resolve(PortainerReader::class)->verify(portainerConnection());

    expect([$account->name, $account->scopes, $account->missing])->toBe(['admin', ['administrator'], []])
        ->and($source->unmatched)->toBe([]);

    Http::assertSent(fn ($request): bool => $request->header('X-API-Key') === ['portainer-test-key']);
});

it('lists a standard user’s token as missing the administrator scope', function (): void {
    $source = RecordedSource::portainer();
    $me = $source->fixture('users.me.json');
    $source->answer('/users/me', fn () => Http::response([...$me, 'Role' => 2]));

    $account = resolve(PortainerReader::class)->verify(portainerConnection());

    expect($account->missing[0]->scope)->toBe('administrator')
        ->and(fn () => resolve(PortainerReader::class)->discover(portainerConnection(), new SealedValues, RecordedSource::progress()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect($e->reason)->toBe(SourceFailureReason::MissingScope);
        });
});

it('says when Portainer doesn’t accept the token', function (): void {
    RecordedSource::portainer()->answer('/users/me', fn () => Http::response(['message' => 'Unauthorized'], 401));

    expect(fn () => resolve(PortainerReader::class)->verify(portainerConnection()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect([$e->reason, $e->getMessage()])->toBe([SourceFailureReason::Unauthorized, 'Portainer didn’t accept this access token. Create one under My account, Access tokens (an administrator account).']);
        });
});

it('refuses an address that isn’t Portainer', function (): void {
    RecordedSource::portainer()->answer('/system/status', fn () => Http::response('<html></html>', 200, ['Content-Type' => 'text/html']));

    expect(fn () => resolve(PortainerReader::class)->verify(portainerConnection()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect($e->reason)->toBe(SourceFailureReason::UnexpectedResponse);
        });
});

it('reads the stack and the standalone containers', function (): void {
    [$inventory, $values, $source] = portainerInventory();

    expect(count($source->requests))->toBe(9)
        ->and($inventory->account)->toBe('admin')
        ->and(array_map(fn (SourceProject $project): array => [$project->ref, $project->name], $inventory->projects))->toBe([['1:stack:1', 'inventory'], ['1:network:ledger', 'ledger']])
        ->and($inventory->sourceHosts)->toBe(['portainer.example.test']);

    $stack = portainerItem($inventory, 'inventory');
    expect($stack)->toBeInstanceOf(SourceService::class)
        ->and($stack->kind)->toBe(SourceServiceKind::Compose)
        ->and($values->reveal($stack->compose?->file))->toContain('image: postgres:17-alpine')
        ->and($stack->compose?->path)->toBe('/data/compose/1/docker-compose.yml')
        ->and(array_map(fn (SourceVariable $variable): string => $variable->key, $stack->variables))->toBe(['DB_PASSWORD', 'API_KEY'])
        ->and(array_map(fn (SourceDomain $domain): array => [$domain->hostname, $domain->composeService], $stack->domains))->toBe([['inventory.example.com', 'api']])
        ->and($stack->hostnames)->toBe(['inventory-api-1', 'inventory-db-1']);

    $api = portainerItem($inventory, 'ledger-api');
    expect([$api->kind, $api->image?->reference, $api->port, $api->start])->toBe([SourceServiceKind::Image, 'traefik/whoami:v1.11.0', 80, null])
        ->and(array_map(fn (SourceDomain $domain): string => $domain->hostname, $api->domains))->toBe(['ledger.example.com', 'www.ledger.example.com'])
        // PATH is the image's own; only what the user set comes across.
        ->and(array_map(fn (SourceVariable $variable): string => $variable->key, $api->variables))->toBe(['DATABASE_URL', 'PORT', 'TZ'])
        ->and(array_map(fn (SourceVolume $volume): array => [$volume->name, $volume->mountPath, $volume->kind], $api->volumes))->toBe([['/srv/ledger/config', '/config', SourceVolumeKind::Bind]])
        ->and($api->hostnames)->toBe(['ledger-api']);

    $db = portainerItem($inventory, 'ledger-db');
    expect($db)->toBeInstanceOf(SourceDatabase::class)
        ->and([$db->engine, $db->version, $db->databases, $db->access->public, $db->access->unlock])->toBe([SourceDatabaseEngine::Postgres, '17', ['ledger'], true, null])
        ->and($db->hostnames)->toBe(['ledger-db', 'portainer.example.test:5436'])
        ->and($values->reveal($db->access->url))->toBe('postgresql://ledger:Ledger-pg-dev-1c7e4a36@portainer.example.test:5436/ledger');

    RecordedSource::secrets(PORTAINER_SECRETS)(json_encode($inventory->toArray(), JSON_THROW_ON_ERROR));
});

it('reads what a container does that launchroom doesn’t run', function (): void {
    $source = RecordedSource::portainer();
    $inspect = $source->fixture('container.ledger-api.json');
    $inspect['HostConfig']['NetworkMode'] = 'host';
    $inspect['HostConfig']['Privileged'] = true;
    $inspect['HostConfig']['PortBindings'] = ['80/tcp' => [['HostIp' => '', 'HostPort' => '8080']]];
    $inspect['Mounts'][] = ['Type' => 'bind', 'Source' => '/var/run/docker.sock', 'Destination' => '/var/run/docker.sock'];
    $inspect['Config']['Labels']['traefik.http.routers.ledger.middlewares'] = 'auth';
    $inspect['Config']['Labels']['traefik.http.middlewares.auth.basicauth.users'] = 'admin:$apr1$x';
    $inspect['Config']['Cmd'] = ['--port', '8080'];
    $source->answer(PORTAINER_LEDGER_API, fn () => Http::response($inspect));

    [$inventory] = portainerInventory($source);
    $api = portainerItem($inventory, 'ledger-api');

    expect(array_map(fn (SourceUnsupported $note): UnsupportedFeature => $note->kind, $api->unsupported))->toBe([
        UnsupportedFeature::DockerSocket, UnsupportedFeature::HostNetwork, UnsupportedFeature::Privileged, UnsupportedFeature::Other, UnsupportedFeature::BasicAuth,
    ])
        ->and($api->start)->toBe('--port 8080');
});

it('asks for the published port of a database that has none', function (): void {
    $source = RecordedSource::portainer();
    $inspect = $source->fixture('container.ledger-db.json');
    $inspect['HostConfig']['PortBindings'] = ['5432/tcp' => [['HostIp' => '127.0.0.1', 'HostPort' => '5436']]];
    $source->answer('/endpoints/1/docker/containers/7a6817a03efed1935e7bbc1564887d2055cded276bde22a24020d970f66dd489/json', fn () => Http::response($inspect));

    [$inventory, $values] = portainerInventory($source);
    $db = portainerItem($inventory, 'ledger-db');

    expect([$db->access->public, $db->access->unlock])->toBe([false, DataUnlock::PortainerPublishPort])
        ->and($values->reveal($db->access->url))->toBe('postgresql://ledger:Ledger-pg-dev-1c7e4a36@ledger-db:5432/ledger');
});

it('plans the stack through the Compose import and the ledger with its data', function (): void {
    [$inventory, $values] = portainerInventory();

    $result = ImportPlanner::plan($inventory, $values, new ImportChoices, ImportInventories::context());
    $plan = $result->plan;

    expect(array_map(fn (PlannedProject $project): string => $project->name, $plan->projects))->toEqualCanonicalizing(['inventory', 'ledger']);

    $inventoryProject = array_find($plan->projects, fn (PlannedProject $project): bool => $project->name === 'inventory');
    $ledger = array_find($plan->projects, fn (PlannedProject $project): bool => $project->name === 'ledger');
    expect(array_map(fn (BlueprintService $service): string => $service->key, $inventoryProject->blueprint->services))->toContain('db')
        ->and(array_map(fn (BlueprintService $service): string => $service->key, $ledger->blueprint->services))->toContain('ledger-api', 'ledger-db');

    // The stack's own Postgres: no platform opens it, so an upload or an empty start.
    $stackData = array_values(array_filter($plan->data, fn (PlannedDataItem $item): bool => str_starts_with($item->source, '1:stack:1#')));
    expect(array_map(fn (PlannedDataItem $item): DataPath => $item->path, $stackData))->toBe([DataPath::Upload]);
    $reach = array_find($plan->questions, fn (NeedsYouQuestion $question): bool => $question->id === 'reach_database:'.$stackData[0]->source);
    expect($reach?->choices)->toBe([NeedsYouChoice::Upload, NeedsYouChoice::StartEmpty]);

    $ledgerData = array_values(array_filter($plan->data, fn (PlannedDataItem $item): bool => $item->source === '1:container:ledger-db'));
    expect(array_map(fn (PlannedDataItem $item): array => [$item->sourceDatabase, $item->path], $ledgerData))->toBe([['ledger', DataPath::Url]]);

    $links = array_values(array_filter($plan->links, fn (InferredLink $link): bool => $link->to === '1:container:ledger-db'));
    expect(array_map(fn (InferredLink $link): LinkKind => $link->kind, $links))->toBe([LinkKind::Hostname])
        ->and(array_map(fn (PlannedDomainItem $domain): string => $domain->hostname, $plan->domains))->toContain('inventory.example.com', 'ledger.example.com');

    // The reader brought the Traefik host as a domain, so the Compose
    // translator's "add it after the import" note is gone.
    $notes = array_merge(...array_map(fn (BlueprintService $service): array => array_map(fn (BlueprintNote $note): string => $note->message, $service->notes), $inventoryProject->blueprint->services));
    expect(implode("\n", $notes))->not->toContain('labels aren’t applied');

    RecordedSource::secrets(PORTAINER_SECRETS)(json_encode($plan->toArray(), JSON_THROW_ON_ERROR));
});
