<?php

declare(strict_types=1);

use App\Data\Blueprints\BlueprintService;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\PlannedDomainItem;
use App\Data\Imports\PlannedProject;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceVariable;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\LinkKind;
use App\Enums\Imports\NeedsYouType;
use App\Enums\Imports\ReferencePart;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceFailureReason;
use App\Enums\Imports\SourceServiceKind;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\Coolify\CoolifyReader;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Support\Imports\ImportPlanner;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Illuminate\Support\Facades\Http;
use Tests\Support\ImportInventories;
use Tests\Support\RecordedSource;

/*
| docs/25 §2.3: the Coolify v4 reader against the recorded answers of the
| dev Coolify (tests/Fixtures/imports/coolify, seeded by dev/import-sources).
*/

const COOLIFY_SECRETS = ['Acme-pg-dev-4d1e8b72', 'dev-acme-secret-key-8b2f6e0d4c1a', 'Analytics-pg-dev-0e5d9a3b', 'launchroom-dev-secret', 'coolify-test-token'];

const COOLIFY_ACME_DB = '5w2rbfgw2ednmdienc5trh7x';

function coolifyConnection(): SourceConnection
{
    return new SourceConnection(ImportSourceKind::Coolify, 'coolify-test-token', RecordedSource::COOLIFY_URL);
}

/**
 * @return array{SourceInventory, SealedValues}
 */
function coolifyInventory(): array
{
    $source = RecordedSource::coolify();
    $values = new SealedValues;
    $result = resolve(CoolifyReader::class)->discover(coolifyConnection(), $values, RecordedSource::progress());

    expect($result->isComplete())->toBeTrue()
        ->and($source->unmatched)->toBe([]);

    return [$result->inventory, $values];
}

it('is registered for Coolify', function (): void {
    expect(resolve(SourceReaderRegistry::class)->for(ImportSourceKind::Coolify))->toBeInstanceOf(CoolifyReader::class);
});

it('verifies a read and read:sensitive token with the team name', function (): void {
    $source = RecordedSource::coolify();

    $account = resolve(CoolifyReader::class)->verify(coolifyConnection());

    expect($account->name)->toBe('Root Team')
        ->and($account->scope)->toBe('0')
        ->and($account->scopes)->toBe(['read', 'read:sensitive', 'Coolify 4.7.10'])
        ->and($account->missing)->toBe([])
        ->and($source->unmatched)->toBe([]);

    Http::assertSent(fn ($request): bool => $request->header('Authorization') === ['Bearer coolify-test-token']);
});

it('asks for read:sensitive when values come back without it', function (): void {
    $source = RecordedSource::coolify();
    $databases = array_map(function (array $row): array {
        unset($row['internal_db_url'], $row['external_db_url'], $row['postgres_password']);

        return $row;
    }, $source->fixture('databases.json'));
    $source->answer('/databases', fn () => Http::response($databases));

    $account = resolve(CoolifyReader::class)->verify(coolifyConnection());

    expect($account->missing)->toHaveCount(1)
        ->and($account->missing[0]->scope)->toBe('read:sensitive');

    expect(fn () => resolve(CoolifyReader::class)->discover(coolifyConnection(), new SealedValues, RecordedSource::progress()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect($e->reason)->toBe(SourceFailureReason::MissingScope)->and($e->missing[0]->scope)->toBe('read:sensitive');
        });
});

it('maps Coolify’s refusals to typed reasons', function (int $status, array $body, SourceFailureReason $reason, string $says): void {
    RecordedSource::coolify()->answer('/version', fn () => Http::response($body, $status));

    expect(fn () => resolve(CoolifyReader::class)->verify(coolifyConnection()))
        ->toThrow(function (SourceReaderFailed $e) use ($reason, $says): void {
            expect($e->reason)->toBe($reason)->and($e->getMessage())->toContain($says);
        });
})->with([
    'invalid token' => [401, ['message' => 'Unauthenticated.'], SourceFailureReason::Unauthorized, 'didn’t accept this API token'],
    'API turned off' => [403, ['success' => true, 'message' => 'API is disabled.'], SourceFailureReason::ApiDisabled, 'Settings → Advanced → API Access'],
    'address not allowed' => [403, ['success' => true, 'message' => 'You are not allowed to access the API.'], SourceFailureReason::ApiDisabled, 'Allowed IPs'],
    'member token' => [403, ['message' => 'This API token has permissions (read:sensitive) that exceed your current role as a team member.'], SourceFailureReason::MissingScope, 'team member'],
    'no read ability' => [403, ['message' => 'Missing required permissions: read'], SourceFailureReason::MissingScope, 'read permission'],
    'not Coolify' => [404, ['message' => 'Not Found'], SourceFailureReason::UnexpectedResponse, 'No Coolify API'],
]);

it('reads only Coolify v4', function (): void {
    RecordedSource::coolify()->answer('/version', fn () => Http::response('3.12.36', 200, ['Content-Type' => 'text/plain']));

    expect(fn () => resolve(CoolifyReader::class)->verify(coolifyConnection()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect($e->reason)->toBe(SourceFailureReason::UnexpectedResponse)->and($e->getMessage())->toContain('v4');
        });
});

it('reads production and staging with their apps, stack and databases', function (): void {
    [$inventory, $values] = coolifyInventory();

    expect($inventory->account)->toBe('Root Team')
        ->and($inventory->projects)->toHaveCount(1)
        ->and($inventory->sourceHosts)->toContain('coolify.example.test', '203.0.113.10', '.sslip.io')
        ->and($inventory->sourceHosts)->not->toContain('host.docker.internal');

    [$production, $staging] = $inventory->projects[0]->environments;
    expect([$production->name, $production->isProduction, $staging->name, $staging->isProduction])->toBe(['production', true, 'staging', false])
        ->and(array_map(fn (SourceVariable $variable): string => $variable->key, $production->sharedVariables))->toBe(['SUPPORT_EMAIL'])
        ->and(array_map(fn (SourceService $service): string => $service->name, $production->services))->toBe(['acme-web', 'analytics'])
        ->and(array_map(fn (SourceService $service): string => $service->name, $staging->services))->toBe(['acme-web-staging']);

    [$web, $analytics] = $production->services;
    expect($web->kind)->toBe(SourceServiceKind::Image)
        ->and($web->git)->toBeNull()
        ->and($web->image?->reference)->toBe('traefik/whoami:v1.11.0')
        ->and($web->port)->toBe(80)
        ->and($web->hostnames)->toBe(['x2rrgelwkyzewluprrblrwbt'])
        ->and(array_map(fn (SourceDomain $domain): string => $domain->hostname, $web->domains))->toBe(['acme.example.com', 'www.acme.example.com'])
        ->and($web->tasks[0]->name)->toBe('weekly-digest')
        ->and($web->tasks[0]->cron)->toBe('0 8 * * 1')
        ->and($web->tasks[0]->timeoutSeconds)->toBe(300)
        ->and($web->tasks[0]->command)->toBe('php artisan digest:send');

    // Preview duplicates stay out while previews are off at Coolify.
    expect(array_map(fn (SourceVariable $variable): string => $variable->key, $web->variables))->toBe(['DATABASE_URL', 'SECRET_KEY', 'SUPPORT_EMAIL', 'APP_ENV', 'STRIPE_SECRET_KEY']);

    $locked = $web->variables[4];
    expect($locked->readable)->toBeFalse()->and($locked->value)->toBeNull()->and($locked->secret)->toBeTrue();

    $support = $web->variables[2];
    expect($support->references)->toHaveCount(1)
        ->and([$support->references[0]->part, $support->references[0]->key, $support->references[0]->shared])->toBe([ReferencePart::Value, 'SUPPORT_EMAIL', true])
        ->and($values->reveal($support->template))->toBe('{{project.SUPPORT_EMAIL}}')
        ->and($values->reveal($support->value))->toBe('help@acme.example');

    expect($analytics->kind)->toBe(SourceServiceKind::Compose)
        ->and($values->reveal($analytics->compose?->file))->toContain('SERVICE_PASSWORD_POSTGRES')->not->toContain('coolify.managed')
        ->and($analytics->domains[0]->generated)->toBeTrue()
        ->and($analytics->domains[0]->composeService)->toBe('analytics')
        ->and(array_map(fn (SourceVariable $variable): string => $variable->key, $analytics->variables))->toBe(['SERVICE_PASSWORD_POSTGRES', 'POSTGRES_PASSWORD']);

    $password = $analytics->variables[1];
    expect([$password->references[0]->part, $password->references[0]->key, $password->references[0]->target, $password->references[0]->shared])
        ->toBe([ReferencePart::Value, 'SERVICE_PASSWORD_POSTGRES', null, false]);
});

it('reads public access and S3 backups of a database', function (): void {
    [$inventory, $values] = coolifyInventory();

    [$production, $staging] = $inventory->projects[0]->environments;
    $db = $production->databases[0];
    expect([$db->ref, $db->engine, $db->version, $db->databases])->toBe([COOLIFY_ACME_DB, SourceDatabaseEngine::Postgres, '17', ['acme']])
        ->and($db->hostnames)->toBe([COOLIFY_ACME_DB, '203.0.113.10:5434'])
        ->and($db->access->public)->toBeTrue()
        ->and($values->reveal($db->access->url))->toBe('postgres://acme:Acme-pg-dev-4d1e8b72@203.0.113.10:5434/acme')
        ->and($values->reveal($db->users[0]->password))->toBe('Acme-pg-dev-4d1e8b72');

    $backup = $db->access->backups[0];
    expect($backup->objectKey)->toBe('data/coolify/backups/databases/root-team-0/acme-db-5w2rbfgw2ednmdienc5trh7x/pg-dump-acme-1796478241-wyik4xpn2gdd2ny9eefdh6wi.dmp')
        ->and([$backup->database, $backup->sizeBytes])->toBe(['acme', 9457])
        ->and([$backup->storage->endpoint, $backup->storage->bucket, $backup->storage->pathStyle])->toBe(['http://192.168.147.7:7070', 'coolify-backups', true])
        ->and($values->reveal($backup->storage->secretKey))->toBe('launchroom-dev-secret');

    $private = $staging->databases[0];
    expect($private->access->public)->toBeFalse()
        ->and($private->access->unlock)->toBe(DataUnlock::CoolifyMakePublic)
        ->and($values->reveal($private->access->url))->toStartWith('postgres://acme:')
        ->and($private->databases)->toBe(['acme_staging']);
});

it('keeps every value in the vault', function (): void {
    [$inventory, $values] = coolifyInventory();

    RecordedSource::secrets(COOLIFY_SECRETS)(json_encode($inventory->toArray(), JSON_THROW_ON_ERROR));
    RecordedSource::secrets(COOLIFY_SECRETS)(print_r($values, true));
});

it('plans acme with its database, stack and the locked value as a question', function (): void {
    [$inventory, $values] = coolifyInventory();

    $result = ImportPlanner::plan($inventory, $values, new ImportChoices, ImportInventories::context());
    $plan = $result->plan;

    expect(array_map(fn (PlannedProject $project): string => $project->name, $plan->projects))->toBe(['acme'])
        ->and(array_map(fn (BlueprintService $service): string => $service->key, $plan->projects[0]->blueprint->services))->toContain('acme-db', 'acme-web', 'analytics');

    $link = array_find($plan->links, fn ($link): bool => $link->to === COOLIFY_ACME_DB);
    expect($link->kind)->toBe(LinkKind::Hostname)->and($link->evidence)->toBe('DATABASE_URL in acme-web points at acme-db.');

    $data = array_find($plan->data, fn ($item): bool => $item->source === COOLIFY_ACME_DB);
    expect([$data->path, $data->sourceDatabase, $data->question])->toBe([DataPath::Url, 'acme', null])
        ->and($result->values->reveal($data->urlRef))->toBe('postgres://acme:Acme-pg-dev-4d1e8b72@203.0.113.10:5434/acme');

    $questions = array_values(array_filter($plan->questions, fn (NeedsYouQuestion $question): bool => $question->type === NeedsYouType::ValueUnknown));
    expect(array_map(fn (NeedsYouQuestion $question): ?string => $question->variable, $questions))->toBe(['STRIPE_SECRET_KEY'])
        // The stack's own Postgres isn't reachable from outside: a dump or an empty start.
        ->and(array_values(array_map(fn (NeedsYouQuestion $question): string => $question->id, array_filter($plan->questions, fn (NeedsYouQuestion $question): bool => $question->type === NeedsYouType::ReachDatabase))))->toBe(['reach_database:mennhbzs1hdxyxmbtvl1ts0y#postgres'])
        ->and(array_map(fn (PlannedDomainItem $domain): string => $domain->hostname, $plan->domains))->toBe(['acme.example.com', 'www.acme.example.com']);

    RecordedSource::secrets(COOLIFY_SECRETS)(json_encode($plan->toArray(), JSON_THROW_ON_ERROR));
});
