<?php

declare(strict_types=1);

use App\Data\Blueprints\BlueprintService;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\InferredLink;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\PlannedDomainItem;
use App\Data\Imports\PlannedService;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceSchedule;
use App\Data\Imports\SourceUnsupported;
use App\Data\Imports\SourceVariable;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\LinkKind;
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
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Services\Imports\Readers\Vercel\VercelApi;
use App\Services\Imports\Readers\Vercel\VercelReader;
use App\Support\Imports\ImportPlanner;
use App\Support\Imports\SealedValues;
use App\Support\Imports\SourceConnection;
use Illuminate\Support\Facades\Http;
use Tests\Support\GitProviderFake;
use Tests\Support\ImportInventories;
use Tests\Support\Projects;
use Tests\Support\RecordedSource;

/*
| docs/25 §2.3: the Vercel reader against answers built from Vercel's
| documented REST shapes (tests/Fixtures/imports/vercel/README.md): a
| Next.js project with preview values, a Secret value, a Neon store and two
| crons, a static Vite site, and an API-only project refused.
*/

const VERCEL_SECRETS = ['Vc-neon-7f3a9e21c4', 'Vc-neon-staging-2b8d', 'Vc-cron-5e1d7a90b3', 'Vc-blob-4c2e9f', 'Vc-session-8a4f2c6e1b', 'Vc-hook-91c3e5', 'vercel-test-token'];

const VERCEL_TEAM = 'team_7Hq2LmZx9KcW4bN1';

function vercelConnection(?string $scope = null, bool $files = true): SourceConnection
{
    $connection = new SourceConnection(ImportSourceKind::Vercel, 'vercel-test-token', scope: $scope);

    return $files ? $connection->withFiles(RecordedSource::repository('vercel')) : $connection;
}

/**
 * @return array{SourceInventory, SealedValues, RecordedSource}
 */
function vercelInventory(): array
{
    $source = RecordedSource::vercel();
    $values = new SealedValues;
    $result = resolve(VercelReader::class)->discover(vercelConnection(), $values, RecordedSource::progress());

    expect($result->isComplete())->toBeTrue()
        ->and($source->unmatched)->toBe([]);

    return [$result->inventory, $values, $source];
}

function vercelProject(SourceInventory $inventory, string $name): SourceProject
{
    return array_find($inventory->projects, fn (SourceProject $project): bool => $project->name === $name) ?? throw new RuntimeException("No project {$name}");
}

/**
 * @param  list<SourceUnsupported>  $notes
 * @return list<array{UnsupportedFeature, string}>
 */
function vercelNotes(array $notes): array
{
    return array_map(fn (SourceUnsupported $note): array => [$note->kind, $note->detail], $notes);
}

it('is registered for Vercel', function (): void {
    expect(resolve(SourceReaderRegistry::class)->for(ImportSourceKind::Vercel))->toBeInstanceOf(VercelReader::class);
});

it('verifies a token and names its team', function (): void {
    $source = RecordedSource::vercel();

    $account = resolve(VercelReader::class)->verify(vercelConnection());

    expect([$account->name, $account->scope, $account->scopes])->toBe(['Acme', VERCEL_TEAM, ['Team Acme']]);
    Http::assertSent(fn ($request): bool => str_starts_with($request->url(), VercelApi::BASE) && $request->header('Authorization') === ['Bearer vercel-test-token']);
    expect($source->unmatched)->toBe([]);
});

it('says when the token doesn’t reach the chosen team', function (): void {
    RecordedSource::vercel();

    expect(fn () => resolve(VercelReader::class)->verify(vercelConnection('team_other')))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect([$e->reason, $e->getMessage(), $e->missing[0]->scope])->toBe([SourceFailureReason::MissingScope, 'This Vercel token doesn’t reach the chosen team.', 'team']);
        });
});

it('turns Vercel’s refusals into typed failures', function (int $status, SourceFailureReason $reason, string $message): void {
    RecordedSource::vercel()->answer('/v2/teams', fn () => Http::response(['error' => ['code' => 'forbidden', 'message' => 'secret detail']], $status));

    expect(fn () => resolve(VercelReader::class)->verify(vercelConnection()))
        ->toThrow(function (SourceReaderFailed $e) use ($reason, $message): void {
            expect([$e->reason, $e->getMessage()])->toBe([$reason, $message]);
        });
})->with([
    'wrong token' => [401, SourceFailureReason::Unauthorized, VercelApi::platform()->rejected],
    'a project token' => [403, SourceFailureReason::MissingScope, VercelApi::platform()->forbidden],
    'an outage' => [502, SourceFailureReason::UnexpectedResponse, 'Vercel’s API answered with an error (HTTP 502). Try again in a moment.'],
]);

it('reads the Next.js project with its values, store, crons, domains and staging', function (): void {
    [$inventory, $values, $source] = vercelInventory();

    expect($inventory->account)->toBe('Acme')
        ->and(array_map(fn (SourceProject $project): string => $project->name, $inventory->projects))->toBe(['storefront', 'docs', 'webhooks-api'])
        ->and($inventory->sourceHosts)->toBe(['.vercel.app']);

    $project = vercelProject($inventory, 'storefront');
    [$production, $staging] = $project->environments;
    $web = $production->services[0];

    expect([$web->ref, $web->kind, $web->git?->provider, $web->git?->repository, $web->git?->branch, $web->git?->rootDirectory])->toBe(['prj_StoreFront01', SourceServiceKind::App, 'github', 'acme/storefront', 'main', 'apps/web'])
        ->and([$web->build?->builder, $web->build?->installCommand, $web->build?->buildCommand])->toBe([SourceBuilder::Auto, 'pnpm install', null]);

    // Production values, a Secret one unreadable; system, branch and development values left out.
    $variable = fn (string $key, bool $preview = false): ?SourceVariable => array_find($web->variables, fn (SourceVariable $v): bool => $v->key === $key && $v->preview === $preview);
    expect(array_map(fn (SourceVariable $v): string => $v->key.($v->preview ? ' (preview)' : ''), $web->variables))->toBe([
        'DATABASE_URL', 'DATABASE_URL_UNPOOLED', 'STRIPE_SECRET_KEY', 'NEXT_PUBLIC_API_URL', 'CRON_SECRET', 'BLOB_READ_WRITE_TOKEN', 'SESSION_SECRET',
        'STRIPE_SECRET_KEY (preview)', 'NEXT_PUBLIC_API_URL (preview)',
    ])
        ->and([$variable('STRIPE_SECRET_KEY')?->readable, $variable('STRIPE_SECRET_KEY')?->value])->toBe([false, null])
        ->and($values->reveal($variable('NEXT_PUBLIC_API_URL', true)?->value))->toBe('https://preview-api.acme.dev')
        ->and([$variable('NEXT_PUBLIC_API_URL')?->secret, $variable('CRON_SECRET')?->secret])->toBe([false, true]);

    // The Neon store: dumped through the direct host, linked by both hosts.
    [$neon] = $production->databases;
    expect([$neon->ref, $neon->name, $neon->engine, $neon->databases, $neon->users[0]->name])->toBe(['store:store_N3onA1', 'neon', SourceDatabaseEngine::Postgres, ['neondb'], 'neondb_owner'])
        ->and($neon->hostnames)->toContain('ep-misty-sun-a5x7k2q1-pooler.us-east-2.aws.neon.tech', 'ep-misty-sun-a5x7k2q1.us-east-2.aws.neon.tech')
        ->and([$neon->access->public, $values->reveal($neon->access->url)])->toBe([true, 'postgresql://neondb_owner:Vc-neon-7f3a9e21c4@ep-misty-sun-a5x7k2q1.us-east-2.aws.neon.tech/neondb?sslmode=require']);

    // Crons from the project as request-path crons with Vercel's CRON_SECRET header.
    expect(array_map(fn (SourceSchedule $task): array => [$task->name, $task->cron, $task->command, $task->request?->path, $task->request?->sendsCronSecret()], $web->tasks))->toBe([
        ['sync-inventory', '*/15 * * * *', 'GET /api/cron/sync-inventory', '/api/cron/sync-inventory', true],
        ['cleanup', '0 3 * * *', 'GET /api/cron/cleanup', '/api/cron/cleanup', true],
    ]);

    // Domains: the www redirect, the generated address, headers from vercel.json, Vercel DNS records.
    expect(array_map(fn (SourceDomain $domain): array => [$domain->hostname, $domain->generated, $domain->redirectTo, $domain->dnsAtSource], $web->domains))->toBe([
        ['acme.dev', false, null, true],
        ['www.acme.dev', false, 'acme.dev', true],
        ['storefront-acme.vercel.app', true, null, false],
    ])
        ->and($web->domains[0]->headers)->toBe(['X-Frame-Options' => 'DENY', 'Strict-Transport-Security' => 'max-age=63072000'])
        ->and($web->domains[0]->sourceRecords)->toBe(['ALIAS @ cname.vercel-dns-017.com', 'MX @ mx1.mail.example'])
        ->and($web->domains[1]->sourceRecords)->toBe(['CNAME www cname.vercel-dns-017.com']);

    $notes = vercelNotes($web->unsupported);
    expect(array_column($notes, 1))->toContain(
        'Incremental static regeneration and image optimization run inside next start here. Their cache is in the container, so it starts over with each deploy.',
        'Its Vercel Blob files stay on Vercel. The app keeps using them with BLOB_READ_WRITE_TOKEN, which is copied.',
        'Values for single preview branches (FEATURE_CHECKOUT_V2) aren’t imported: previews here share one set of preview values.',
        'Development values (LOCAL_MAIL_CATCHER) stay on Vercel: launchroom has no development environment. Pull them with vercel env pull when you need them locally.',
        'These redirect and rewrite rules aren’t imported: /old-shop/:path* → /shop/:path* (308). launchroom has no redirects or rewrites for single paths; handle them in the app.',
        'Headers for /assets/(.*) aren’t imported: launchroom sets response headers for the whole domain.',
        'These headers can’t be set on a launchroom domain: Set-Cookie.',
    )->and(array_filter($notes, fn (array $note): bool => $note[0]->blocksImport()))->toBe([]);

    // The custom environment: its branch, its own Neon branch and domain.
    $stagingWeb = $staging->services[0];
    expect([$staging->ref, $staging->name, $staging->isProduction, $stagingWeb->ref, $stagingWeb->git?->branch])->toBe(['env_Stg4a9', 'staging', false, 'prj_StoreFront01@env_Stg4a9', 'staging'])
        ->and(array_map(fn (SourceVariable $v): string => $v->key, $stagingWeb->variables))->toBe(['DATABASE_URL', 'NEXT_PUBLIC_API_URL'])
        ->and(array_map(fn (SourceDomain $domain): string => $domain->hostname, $stagingWeb->domains))->toBe(['staging.acme.dev'])
        ->and($staging->databases[0]->ref)->toBe('store:store_N3onA1@env_Stg4a9');

    // vercel.json came from the repository's root directory.
    expect($source->requests)->not->toContain('https://api.vercel.com/v13/deployments/dpl_Sf9aQ?teamId='.VERCEL_TEAM);
});

it('reads a static site and refuses an API-only project with the reason', function (): void {
    [$inventory] = vercelInventory();

    $docs = vercelProject($inventory, 'docs')->environments[0]->services[0];
    expect([$docs->kind, $docs->build?->builder, $docs->build?->buildCommand])->toBe([SourceServiceKind::StaticSite, SourceBuilder::StaticFiles, 'npm run build:docs'])
        ->and(array_column(vercelNotes($docs->unsupported), 1))->toContain('Vercel serves the files in site-dist. launchroom’s static build finds the usual output folders; check the first deploy serves the right one.');

    $hooks = vercelProject($inventory, 'webhooks-api')->environments[0]->services[0];
    expect(vercelNotes($hooks->unsupported)[0])->toBe([UnsupportedFeature::Serverless, 'It runs only as Vercel Functions (api/stripe, api/github) with no server of its own. Put them behind a server (Express, Hono, FastAPI) to import it.']);
});

it('keeps every value in the vault', function (): void {
    [$inventory, $values] = vercelInventory();

    RecordedSource::secrets(VERCEL_SECRETS)(json_encode($inventory->toArray(), JSON_THROW_ON_ERROR));
    RecordedSource::secrets(VERCEL_SECRETS)(print_r($values, true));
});

it('reads without the repository and takes crons from the project', function (): void {
    $source = RecordedSource::vercel();
    $result = resolve(VercelReader::class)->discover(vercelConnection(files: false), new SealedValues, RecordedSource::progress());
    $web = vercelProject($result->inventory ?? throw new RuntimeException('incomplete'), 'storefront')->environments[0]->services[0];

    expect($web->tasks)->toHaveCount(2)
        ->and($web->domains[0]->headers)->toBe([])
        ->and($source->unmatched)->toBe([]);
});

it('pauses at Vercel’s rate limit and continues from the checkpoint', function (): void {
    $source = RecordedSource::vercel();
    $limited = true;
    $source->answer('/v10/projects/prj_Docs02/env', function () use (&$limited) {
        if ($limited) {
            $limited = false;

            return Http::response(['error' => ['code' => 'rate_limited']], 429, ['X-RateLimit-Reset' => (string) now()->addSeconds(40)->getTimestamp()]);
        }

        return null;
    });
    $values = new SealedValues;
    $reader = resolve(VercelReader::class);

    $paused = $reader->discover(vercelConnection(), $values, RecordedSource::progress());

    expect($paused->isComplete())->toBeFalse()
        ->and($paused->resumeAt?->diffInSeconds(now()->addSeconds(40), absolute: true))->toBeLessThan(5)
        ->and(array_keys($paused->checkpoint->state['projects'] ?? []))->toBe(['prj_StoreFront01']);
    RecordedSource::secrets(VERCEL_SECRETS)(json_encode($paused->checkpoint?->toArray(), JSON_THROW_ON_ERROR));

    $before = count($source->requests);
    $resumed = $reader->discover(vercelConnection(), $values, RecordedSource::progress(), $paused->checkpoint);

    expect($resumed->isComplete())->toBeTrue()
        ->and($resumed->inventory?->projects)->toHaveCount(3)
        // The storefront isn't read again; docs starts over and webhooks-api follows.
        ->and(array_slice($source->requests, $before, 1))->toBe(['https://api.vercel.com/v9/projects/prj_Docs02?teamId='.VERCEL_TEAM]);
});

it('plans the storefront with its Neon data, the Secret value and two crons, and refuses the API-only project', function (): void {
    [$inventory, $values] = vercelInventory();

    $result = ImportPlanner::plan($inventory, $values, new ImportChoices, ImportInventories::context(['acme/storefront', 'acme/docs', 'acme/webhooks']));
    $plan = $result->plan;

    $status = fn (string $ref): ?PlannedService => array_find($plan->services, fn (PlannedService $service): bool => $service->ref === $ref);
    expect($status('prj_StoreFront01')?->status)->toBe(PlannedServiceStatus::NeedsYou)
        ->and($status('store:store_N3onA1')?->status)->toBe(PlannedServiceStatus::Ready)
        ->and($status('prj_Docs02')?->status)->toBe(PlannedServiceStatus::Ready)
        ->and([$status('prj_Hooks03')?->status, $status('prj_Hooks03')?->reason])->toBe([PlannedServiceStatus::CantImport, 'It runs only as Vercel Functions (api/stripe, api/github) with no server of its own. Put them behind a server (Express, Hono, FastAPI) to import it.']);

    // DATABASE_URL and DATABASE_URL_UNPOOLED point at the imported database.
    $links = array_map(fn (InferredLink $link): array => [$link->kind, $link->variable, $link->to], $plan->links);
    expect($links)->toBe([[LinkKind::Hostname, 'DATABASE_URL', 'store:store_N3onA1']]);

    $services = $plan->projects[0]->blueprint->services;
    $web = array_find($services, fn (BlueprintService $service): bool => $service->key === 'storefront');
    $value = fn (string $key): ?string => array_find($web->variables ?? [], fn ($variable): bool => $variable->key === $key && ! $variable->previews)?->value;
    expect([$value('DATABASE_URL'), $value('DATABASE_URL_UNPOOLED')])->toBe(['${{neon.DATABASE_URL}}', '${{neon.DATABASE_URL}}']);

    // The two crons request their paths on the app, with Vercel's CRON_SECRET header.
    $crons = array_values(array_filter($services, fn (BlueprintService $service): bool => $service->parent === 'storefront'));
    expect(array_map(fn (BlueprintService $cron): array => [$cron->name, $cron->schedule?->cron, $cron->schedule?->request?->path, $cron->schedule?->request?->sendsCronSecret()], $crons))->toBe([
        ['sync-inventory', '*/15 * * * *', '/api/cron/sync-inventory', true],
        ['cleanup', '0 3 * * *', '/api/cron/cleanup', true],
    ]);

    $data = array_find($plan->data, fn ($item): bool => $item->source === 'store:store_N3onA1');
    expect([$data?->path, $data?->sourceDatabase])->toBe([DataPath::Url, 'neondb'])
        ->and($result->values->reveal($data?->urlRef))->toContain('ep-misty-sun-a5x7k2q1.us-east-2.aws.neon.tech');

    $questions = array_map(fn (NeedsYouQuestion $question): array => [$question->type, $question->variable], $plan->questions);
    // Production's and the previews' Secret are two questions; their titles say which is which.
    $secretTitles = array_values(array_map(fn (NeedsYouQuestion $question): string => $question->title, array_filter($plan->questions, fn (NeedsYouQuestion $question): bool => $question->variable === 'STRIPE_SECRET_KEY')));
    expect($secretTitles)->toBe(['Paste the value of STRIPE_SECRET_KEY', 'Paste the value of STRIPE_SECRET_KEY for previews']);

    expect($questions)->toContain([NeedsYouType::ValueUnknown, 'STRIPE_SECRET_KEY'])
        ->and(array_map(fn (PlannedDomainItem $domain): string => $domain->hostname, $plan->domains))->toContain('acme.dev', 'docs.acme-docs.com')
        ->and(array_map(fn (PlannedDomainItem $domain): string => $domain->hostname, $plan->domains))->not->toContain('storefront-acme.vercel.app');

    // vercel.json's headers stay on the domain (D127); the cutover page shows Vercel DNS's records.
    $apex = array_find($plan->domains, fn (PlannedDomainItem $domain): bool => $domain->hostname === 'acme.dev');
    $www = array_find($plan->domains, fn (PlannedDomainItem $domain): bool => $domain->hostname === 'www.acme.dev');
    expect($apex?->headers)->toBe(['X-Frame-Options' => 'DENY', 'Strict-Transport-Security' => 'max-age=63072000'])
        ->and($apex?->sourceRecords)->toBe(['ALIAS @ cname.vercel-dns-017.com', 'MX @ mx1.mail.example'])
        ->and($www?->headers)->toBe([])
        ->and($www?->sourceRecords)->toBe(['CNAME www cname.vercel-dns-017.com'])
        ->and(array_find($web->domains, fn ($domain): bool => $domain->hostname === 'acme.dev')?->headers)->toBe($apex?->headers);

    RecordedSource::secrets(VERCEL_SECRETS)(json_encode($plan->toArray(), JSON_THROW_ON_ERROR));
});

it('reads vercel.json from a repository the user picks: headers, redirects and notes aren’t lost', function (): void {
    Projects::useTestKek();
    // The repository's answers first: the recorded Vercel API answers everything else.
    $team = Team::factory()->create();
    $picked = ImportInventories::pickedRepository($team, ['apps/web/vercel.json' => (string) file_get_contents(base_path('tests/Fixtures/imports/vercel/repo/acme/storefront/apps/web/vercel.json'))]);
    [$withFiles] = vercelInventory();
    $values = new SealedValues;
    $inventory = resolve(VercelReader::class)->discover(vercelConnection(files: false), $values, RecordedSource::progress())->inventory ?? throw new RuntimeException('incomplete');
    $run = ImportInventories::planningRun($team, ImportSourceKind::Vercel, $inventory, $values);

    // Discovery's DNS answers only Vercel's API; the git host resolves again.
    RecordedSource::resolve([parse_url(GitProviderFake::GITLAB, PHP_URL_HOST)]);
    resolve(ImportRepositoryFiles::class)->afterPick($run, 'prj_StoreFront01', $picked);

    $expected = vercelProject($withFiles, 'storefront')->environments[0]->services[0];
    $web = vercelProject(resolve(ImportVault::class)->inventory($run->fresh()) ?? throw new RuntimeException('no inventory'), 'storefront')->environments[0]->services[0];

    expect(array_map(fn (SourceDomain $domain): array => [$domain->hostname, $domain->redirectTo, $domain->headers], $web->domains))
        ->toBe(array_map(fn (SourceDomain $domain): array => [$domain->hostname, $domain->redirectTo, $domain->headers], $expected->domains))
        ->and($web->domains[0]->headers)->toBe(['X-Frame-Options' => 'DENY', 'Strict-Transport-Security' => 'max-age=63072000'])
        ->and(vercelNotes($web->unsupported))->toEqualCanonicalizing(vercelNotes($expected->unsupported))
        // The project's own crons win over vercel.json's.
        ->and(array_map(fn (SourceSchedule $task): string => $task->name, $web->tasks))->toBe(['sync-inventory', 'cleanup']);

    // Picking again doesn't add the notes twice.
    resolve(ImportRepositoryFiles::class)->afterPick($run->fresh(), 'prj_StoreFront01', $picked);
    $again = vercelProject(resolve(ImportVault::class)->inventory($run->fresh()) ?? throw new RuntimeException('no inventory'), 'storefront')->environments[0]->services[0];
    expect(count($again->unsupported))->toBe(count($web->unsupported));
});
