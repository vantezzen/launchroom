<?php

declare(strict_types=1);

use App\Data\Blueprints\BlueprintService;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\PlannedDomainItem;
use App\Data\Imports\PlannedService;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceUnsupported;
use App\Data\Imports\SourceVariable;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\NeedsYouType;
use App\Enums\Imports\PlannedServiceStatus;
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceFailureReason;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Models\Team;
use App\Services\Imports\ImportRepositoryFiles;
use App\Services\Imports\ImportVault;
use App\Services\Imports\Readers\Netlify\NetlifyApi;
use App\Services\Imports\Readers\Netlify\NetlifyReader;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Support\Imports\ImportPlanner;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Illuminate\Support\Facades\Http;
use Tests\Support\GitProviderFake;
use Tests\Support\ImportInventories;
use Tests\Support\Projects;
use Tests\Support\RecordedSource;

/*
| docs/25 §2.3: the Netlify reader against answers built from Netlify's
| documented REST shapes (tests/Fixtures/imports/netlify/README.md): a
| static Hugo site with redirects, headers and a form, and a Next.js site
| with Netlify Database, Functions, Edge Functions and a scheduled
| function.
*/

const NETLIFY_SECRETS = ['Nl-dev-contact-77aa', 'Nl-db-owner-3c9e1f', 'Nl-basic-auth-5d2e', 'netlify-test-token'];

const NETLIFY_MARKETING = '3d9b6f2a-1c4e-4a7b-9e8d-0f1a2b3c4d5e';

const NETLIFY_SHOP = '7e2c4a6b-8d0f-4b1a-a3c5-e7f9a1b3c5d7';

function netlifyConnection(?string $scope = null, bool $files = true): SourceConnection
{
    $connection = new SourceConnection(ImportSourceKind::Netlify, 'netlify-test-token', scope: $scope);

    return $files ? $connection->withFiles(RecordedSource::repository('netlify')) : $connection;
}

/**
 * @return array{SourceInventory, SealedValues}
 */
function netlifyInventory(): array
{
    $source = RecordedSource::netlify();
    $values = new SealedValues;
    $result = resolve(NetlifyReader::class)->discover(netlifyConnection(), $values, RecordedSource::progress());

    expect($result->isComplete())->toBeTrue()
        ->and($source->unmatched)->toBe([]);

    return [$result->inventory, $values];
}

function netlifySite(SourceInventory $inventory, string $name): SourceProject
{
    return array_find($inventory->projects, fn (SourceProject $project): bool => $project->name === $name) ?? throw new RuntimeException("No site {$name}");
}

/**
 * @param  list<SourceUnsupported>  $notes
 * @return list<array{UnsupportedFeature, string}>
 */
function netlifyNotes(array $notes): array
{
    return array_map(fn (SourceUnsupported $note): array => [$note->kind, $note->detail], $notes);
}

it('is registered for Netlify', function (): void {
    expect(resolve(SourceReaderRegistry::class)->for(ImportSourceKind::Netlify))->toBeInstanceOf(NetlifyReader::class);
});

it('verifies a token and names its team', function (): void {
    $source = RecordedSource::netlify();

    $account = resolve(NetlifyReader::class)->verify(netlifyConnection());

    expect([$account->name, $account->scope, $account->scopes])->toBe(['Acme', '5f0c2a9e8b7d6c5a4f3e2d1c', ['Team Acme']])
        ->and($source->unmatched)->toBe([]);
    Http::assertSent(fn ($request): bool => str_starts_with($request->url(), NetlifyApi::BASE) && $request->header('Authorization') === ['Bearer netlify-test-token']);
});

it('limits the token to the chosen team by slug', function (): void {
    RecordedSource::netlify();

    expect(resolve(NetlifyReader::class)->verify(netlifyConnection('acme'))->name)->toBe('Acme')
        ->and(fn () => resolve(NetlifyReader::class)->verify(netlifyConnection('other-team')))->toThrow(SourceReaderFailed::class, 'This Netlify token doesn’t reach the chosen team.');
});

it('rejects a token Netlify doesn’t accept', function (): void {
    RecordedSource::netlify()->answer('/user', fn () => Http::response(['code' => 401, 'message' => 'Access Denied'], 401));

    expect(fn () => resolve(NetlifyReader::class)->verify(netlifyConnection()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect([$e->reason, $e->getMessage()])->toBe([SourceFailureReason::Unauthorized, NetlifyApi::platform()->rejected]);
        });
});

it('reads the static site with its values, form, domains, redirects and headers', function (): void {
    [$inventory, $values] = netlifyInventory();

    expect($inventory->account)->toBe('Acme')
        ->and(array_map(fn (SourceProject $project): string => $project->name, $inventory->projects))->toBe(['acme-marketing', 'acme-shop'])
        ->and($inventory->sourceHosts)->toBe(['.netlify.app']);

    $environment = netlifySite($inventory, 'acme-marketing')->environments[0];
    $site = $environment->services[0];

    expect([$site->ref, $site->kind, $site->git?->repository, $site->git?->branch, $site->build?->builder, $site->build?->buildCommand])->toBe([NETLIFY_MARKETING, SourceServiceKind::StaticSite, 'acme/marketing', 'main', SourceBuilder::StaticFiles, 'hugo --minify'])
        ->and($environment->databases)->toBe([]);

    // Production and deploy preview values; the secret one unreadable; netlify.toml values added; the team's shared.
    $variable = fn (string $key, bool $preview = false): ?SourceVariable => array_find($site->variables, fn (SourceVariable $v): bool => $v->key === $key && $v->preview === $preview);
    expect(array_map(fn (SourceVariable $v): string => $v->key.($v->preview ? ' (preview)' : ''), $site->variables))->toBe(['HUGO_VERSION', 'CONTACT_API_KEY', 'ANALYTICS_ID', 'HUGO_ENV', 'NODE_VERSION', 'ANALYTICS_ID (preview)', 'HUGO_ENV (preview)'])
        ->and([$variable('CONTACT_API_KEY')?->readable, $variable('CONTACT_API_KEY')?->value])->toBe([false, null])
        ->and($values->reveal($variable('ANALYTICS_ID', true)?->value))->toBe('G-PREVIEW45')
        ->and($values->reveal($variable('HUGO_ENV')?->value))->toBe('production')
        ->and(array_map(fn (SourceVariable $v): string => $v->key, $environment->sharedVariables))->toBe(['SENTRY_DSN']);

    // acme-old.com redirects to acme.io (netlify.toml), www by Netlify's own rule; headers for every path; Netlify DNS.
    expect(array_map(fn (SourceDomain $domain): array => [$domain->hostname, $domain->generated, $domain->redirectTo, $domain->dnsAtSource], $site->domains))->toBe([
        ['acme.io', false, null, true],
        ['www.acme.io', false, 'acme.io', true],
        ['acme-old.com', false, 'acme.io', false],
        ['acme-marketing.netlify.app', true, null, false],
    ])
        ->and($site->domains[0]->headers)->toBe(['X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'strict-origin-when-cross-origin'])
        ->and($site->domains[0]->sourceRecords)->toBe(['NETLIFY @ acme-marketing.netlify.app', 'MX @ mx1.mail.example']);

    expect(netlifyNotes($site->unsupported))->toBe([
        [UnsupportedFeature::Forms, 'Its forms (contact) stop collecting submissions here: launchroom has no forms. The submissions so far stay on Netlify.'],
        [UnsupportedFeature::Other, 'Netlify build plugins (netlify-plugin-hugo-cache-resources) don’t run here.'],
        [UnsupportedFeature::Other, 'Values for branch deploys (ANALYTICS_ID) aren’t imported: previews here share one set of preview values.'],
        [UnsupportedFeature::PathRouting, 'Netlify passes these paths on to other addresses: /docs/* → https://docs.acme.io/:splat (200). launchroom routes paths only to services of the same project; move them into the app, or add a path rule after the import if the target runs on launchroom too.'],
        [UnsupportedFeature::PathRouting, 'These redirect and rewrite rules aren’t imported: /pricing → /plans (302), /blog/* → /news/:splat (301). launchroom has no redirects or rewrites for single paths; handle them in the app.'],
        [UnsupportedFeature::BasicAuth, '/internal/* asks for a password at Netlify (Basic-Auth). Protect the service in launchroom instead.'],
        [UnsupportedFeature::Other, 'Headers for /assets/* aren’t imported: launchroom sets response headers for the whole domain.'],
    ]);
});

it('reads the Next.js site with Netlify Database, its functions and the scheduled one', function (): void {
    [$inventory, $values] = netlifyInventory();

    $environment = netlifySite($inventory, 'acme-shop')->environments[0];
    [$shop, $scheduled] = $environment->services;

    expect([$shop->kind, $shop->build?->builder])->toBe([SourceServiceKind::App, SourceBuilder::Auto]);

    [$database] = $environment->databases;
    expect([$database->ref, $database->name, $database->engine, $database->databases, $database->access->public])->toBe(['netlify-database:'.NETLIFY_SHOP, 'netlify-database', SourceDatabaseEngine::Postgres, ['netlify'], true])
        ->and($values->reveal($database->access->url))->toBe('postgresql://netlifydb_owner:Nl-db-owner-3c9e1f@ep-cool-fog-a1b2c3d4.us-east-2.aws.neon.tech/netlify?sslmode=require');

    // The variables Netlify sets for its database by itself come along, pointing at it.
    $keys = array_map(fn (SourceVariable $v): string => $v->key, $shop->variables);
    expect($keys)->toContain('NETLIFY_DB_URL', 'NETLIFY_DATABASE_URL', 'STRIPE_SECRET_KEY');

    expect(array_column(netlifyNotes($shop->unsupported), 1))->toBe([
        'Its Netlify Functions (send-receipt) don’t come along. Move them into routes of the app.',
        'It stores data in Netlify Blobs, which stay on Netlify and are only reachable from there.',
    ]);

    expect([$scheduled->ref, $scheduled->kind, $scheduled->schedule])->toBe([NETLIFY_SHOP.':schedule:nightly-report', SourceServiceKind::Cron, '@daily'])
        ->and(netlifyNotes($scheduled->unsupported)[0][0])->toBe(UnsupportedFeature::Serverless);
});

it('asks for the owner connection when the token only reads Netlify Database read-only', function (): void {
    $source = RecordedSource::netlify();
    $source->answer('/sites/'.NETLIFY_SHOP.'/database', fn ($request) => str_contains($request->url(), 'netlifydb_owner')
        ? Http::response(['code' => 403, 'message' => 'Forbidden'], 403)
        : Http::response(['connection_string' => 'postgresql://netlifydb_readonly:Nl-db-ro-1a2b@ep-cool-fog-a1b2c3d4.us-east-2.aws.neon.tech/netlify?sslmode=require']));
    $values = new SealedValues;

    $inventory = resolve(NetlifyReader::class)->discover(netlifyConnection(), $values, RecordedSource::progress())->inventory;
    $database = netlifySite($inventory ?? throw new RuntimeException('incomplete'), 'acme-shop')->environments[0]->databases[0];

    expect([$database->access->url, $database->access->public, $database->access->unlock, $database->users])->toBe([null, false, DataUnlock::NetlifyDatabaseOwner, []]);

    $plan = ImportPlanner::plan($inventory, $values, new ImportChoices, ImportInventories::context(['acme/marketing', 'acme/shop']))->plan;
    $question = array_find($plan->questions, fn (NeedsYouQuestion $question): bool => $question->type === NeedsYouType::ReachDatabase);
    expect([$question?->subject, $question?->unlock])->toBe(['netlify-database:'.NETLIFY_SHOP, DataUnlock::NetlifyDatabaseOwner]);
});

it('refuses a static site that calls Netlify Functions', function (): void {
    $source = RecordedSource::netlify();
    $site = $source->fixture('site.acme-marketing.json');
    $site['published_deploy']['available_functions'] = [['n' => 'subscribe']];
    $source->answer('/sites/'.NETLIFY_MARKETING, fn () => Http::response($site));

    $inventory = resolve(NetlifyReader::class)->discover(netlifyConnection(), new SealedValues, RecordedSource::progress())->inventory;
    $marketing = netlifySite($inventory ?? throw new RuntimeException('incomplete'), 'acme-marketing')->environments[0]->services[0];

    expect(netlifyNotes($marketing->unsupported)[0])->toBe([UnsupportedFeature::Serverless, 'Its pages call Netlify Functions (subscribe), which run only on Netlify. Put them behind a server to import it.']);
});

it('keeps every value in the vault', function (): void {
    [$inventory, $values] = netlifyInventory();

    RecordedSource::secrets(NETLIFY_SECRETS)(json_encode($inventory->toArray(), JSON_THROW_ON_ERROR));
    RecordedSource::secrets(NETLIFY_SECRETS)(print_r($values, true));
});

it('pauses at Netlify’s rate limit and continues from the checkpoint', function (): void {
    $source = RecordedSource::netlify();
    $limited = true;
    $source->answer('/sites/'.NETLIFY_SHOP.'/forms', function () use (&$limited) {
        if ($limited) {
            $limited = false;

            return Http::response(['code' => 429, 'message' => 'Too Many Requests'], 429, ['Retry-After' => '30']);
        }

        return null;
    });
    $values = new SealedValues;
    $reader = resolve(NetlifyReader::class);

    $paused = $reader->discover(netlifyConnection(), $values, RecordedSource::progress());

    expect($paused->isComplete())->toBeFalse()
        ->and($paused->resumeAt?->diffInSeconds(now()->addSeconds(30), absolute: true))->toBeLessThan(5)
        ->and(array_keys($paused->checkpoint->state['sites'] ?? []))->toBe([NETLIFY_MARKETING]);
    RecordedSource::secrets(NETLIFY_SECRETS)(json_encode($paused->checkpoint?->toArray(), JSON_THROW_ON_ERROR));

    $resumed = $reader->discover(netlifyConnection(), $values, RecordedSource::progress(), $paused->checkpoint);

    expect($resumed->isComplete())->toBeTrue()->and($resumed->inventory?->projects)->toHaveCount(2);
});

it('plans the static site with a note that forms stop, and the shop with its database copied by URL', function (): void {
    [$inventory, $values] = netlifyInventory();

    $result = ImportPlanner::plan($inventory, $values, new ImportChoices, ImportInventories::context(['acme/marketing', 'acme/shop']));
    $plan = $result->plan;
    $status = fn (string $ref): ?PlannedService => array_find($plan->services, fn (PlannedService $service): bool => $service->ref === $ref);

    expect($status(NETLIFY_MARKETING)?->status)->toBe(PlannedServiceStatus::NeedsYou)
        ->and([$status(NETLIFY_SHOP.':schedule:nightly-report')?->status, $status(NETLIFY_SHOP.':schedule:nightly-report')?->reason])->toBe([PlannedServiceStatus::CantImport, 'nightly-report is a Netlify scheduled function, which runs only on Netlify. Move the job into a route of an app and add a cron that requests the path.']);

    $marketing = array_find($plan->projects, fn ($project): bool => $project->sourceProjects === [NETLIFY_MARKETING]);
    $site = $marketing?->blueprint->services[0];
    expect($site?->kind->value)->toBe('app')
        ->and($site?->build?->builder)->toBe('static')
        ->and(array_map(fn ($note): string => $note->message, $site->notes ?? []))->toContain('Its forms (contact) stop collecting submissions here: launchroom has no forms. The submissions so far stay on Netlify.');

    expect(array_map(fn (PlannedDomainItem $domain): array => [$domain->hostname, $domain->redirectTo], $plan->domains))->toContain(['acme.io', null], ['www.acme.io', 'acme.io'], ['acme-old.com', 'acme.io']);

    $shop = array_find($plan->projects, fn ($project): bool => in_array(NETLIFY_SHOP, $project->sourceProjects, true));
    $app = array_find($shop->blueprint->services ?? [], fn (BlueprintService $service): bool => $service->kind->value === 'app');
    $value = fn (string $key): ?string => array_find($app->variables ?? [], fn ($variable): bool => $variable->key === $key)?->value;
    expect([$value('NETLIFY_DB_URL'), $value('NETLIFY_DATABASE_URL')])->toBe(['${{netlify-database.DATABASE_URL}}', '${{netlify-database.DATABASE_URL}}']);

    $data = array_find($plan->data, fn ($item): bool => $item->source === 'netlify-database:'.NETLIFY_SHOP);
    expect([$data?->path, $data?->sourceDatabase])->toBe([DataPath::Url, 'netlify']);

    expect(array_map(fn (NeedsYouQuestion $question): array => [$question->type, $question->variable], $plan->questions))->toContain([NeedsYouType::ValueUnknown, 'CONTACT_API_KEY'], [NeedsYouType::ValueUnknown, 'STRIPE_SECRET_KEY']);

    RecordedSource::secrets(NETLIFY_SECRETS)(json_encode($plan->toArray(), JSON_THROW_ON_ERROR));
});

it('reads netlify.toml, _redirects and _headers from a repository the user picks', function (): void {
    Projects::useTestKek();
    $fixture = static fn (string $path): string => (string) file_get_contents(base_path('tests/Fixtures/imports/netlify/repo/acme/marketing/'.$path));
    // The repository's answers first: the recorded Netlify API answers everything else.
    $team = Team::factory()->create();
    $picked = ImportInventories::pickedRepository($team, [
        'netlify.toml' => $fixture('netlify.toml'),
        'public/_redirects' => $fixture('public/_redirects'),
        'public/_headers' => $fixture('public/_headers'),
    ]);
    [$withFiles] = netlifyInventory();
    $values = new SealedValues;
    $inventory = resolve(NetlifyReader::class)->discover(netlifyConnection(files: false), $values, RecordedSource::progress())->inventory ?? throw new RuntimeException('incomplete');
    $before = netlifySite($inventory, 'acme-marketing')->environments[0]->services[0];
    expect($before->domains[0]->headers)->toBe([]);

    $run = ImportInventories::planningRun($team, ImportSourceKind::Netlify, $inventory, $values);
    // Discovery's DNS answers only Netlify's API; the git host resolves again.
    RecordedSource::resolve([parse_url(GitProviderFake::GITLAB, PHP_URL_HOST)]);
    resolve(ImportRepositoryFiles::class)->afterPick($run, NETLIFY_MARKETING, $picked);

    $expected = netlifySite($withFiles, 'acme-marketing')->environments[0]->services[0];
    $after = resolve(ImportVault::class)->inventory($run->fresh()) ?? throw new RuntimeException('no inventory');
    $site = netlifySite($after, 'acme-marketing')->environments[0]->services[0];
    $sealed = resolve(ImportVault::class)->values($run->fresh());

    expect(array_map(fn (SourceDomain $domain): array => [$domain->hostname, $domain->redirectTo, $domain->headers], $site->domains))
        ->toBe(array_map(fn (SourceDomain $domain): array => [$domain->hostname, $domain->redirectTo, $domain->headers], $expected->domains))
        ->and($site->build?->buildCommand)->toBe('hugo --minify')
        ->and(netlifyNotes($site->unsupported))->toEqualCanonicalizing(netlifyNotes($expected->unsupported))
        ->and(array_map(fn (SourceVariable $v): string => $v->key.($v->preview ? ' (preview)' : ''), $site->variables))
        ->toBe(array_map(fn (SourceVariable $v): string => $v->key.($v->preview ? ' (preview)' : ''), $expected->variables))
        ->and($sealed->reveal(array_find($site->variables, fn (SourceVariable $v): bool => $v->key === 'HUGO_ENV' && ! $v->preview)?->value))->toBe('production');
});
