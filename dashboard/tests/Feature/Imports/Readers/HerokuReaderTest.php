<?php

declare(strict_types=1);

use App\Contracts\Imports\RepositoryFiles;
use App\Data\Blueprints\BlueprintService;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\InferredLink;
use App\Data\Imports\MissingScope;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\PlannedEnvironment;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceEnvironment;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceSchedule;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceUnsupported;
use App\Data\Imports\SourceVariable;
use App\Data\Imports\SourceVariableReference;
use App\Enums\Git\GitProviderKind;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\LinkKind;
use App\Enums\Imports\NeedsYouType;
use App\Enums\Imports\ReferencePart;
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceFailureReason;
use App\Enums\Imports\SourceServiceKind;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Models\Team;
use App\Services\Imports\ImportRepositoryFiles;
use App\Services\Imports\ImportVault;
use App\Services\Imports\Readers\Heroku\HerokuApi;
use App\Services\Imports\Readers\Heroku\HerokuReader;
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
| docs/25 §2.2: the Heroku reader against answers built from Heroku's
| documented Platform API shapes (tests/Fixtures/imports/heroku/README.md):
| a pipeline with staging and review apps, Heroku Postgres and Key-Value
| Store as references, Scheduler, add-ons, a Private Space database, the
| repository files and the plan.
*/

const HEROKU_SECRETS = ['pHk-prod-7c1e9a4f2b', 'pHk-redis-3b8d1f0a', 'hk-papertrail-9e8d7c6b', 'hk-secret-key-base-6a5b4c3d2e1f', 'pHk-staging-5d4c3b2a', 'hk-secret-staging-1a2b3c', 'pHk-private-0f1e2d3c', 'hk-side-session-4d5e6f', 'sk_test_hk-review-51a2b3', 'heroku-test-token'];

const HEROKU_WEB = '1f2e3d4c-5b6a-4978-8a6b-5c4d3e2f1a01';

const HEROKU_STAGING = '1f2e3d4c-5b6a-4978-8a6b-5c4d3e2f1a02';

const HEROKU_SIDE = '1f2e3d4c-5b6a-4978-8a6b-5c4d3e2f1a04';

const HEROKU_PIPELINE = '9a1b3c5d-7e9f-4a1b-8c3d-5e7f9a1b3c40';

const HEROKU_PG = 'a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c01';

const HEROKU_REDIS = 'a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c02';

const HEROKU_PRIVATE_PG = 'a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c06';

function herokuConnection(?RepositoryFiles $files = null): SourceConnection
{
    return new SourceConnection(ImportSourceKind::Heroku, 'heroku-test-token', files: $files);
}

/**
 * @return array{SourceInventory, SealedValues}
 */
function herokuInventory(?RepositoryFiles $files = null): array
{
    $source = RecordedSource::heroku();
    $values = new SealedValues;
    $result = resolve(HerokuReader::class)->discover(herokuConnection($files), $values, RecordedSource::progress());

    expect($result->isComplete())->toBeTrue()
        ->and($source->unmatched)->toBe([]);

    return [$result->inventory, $values];
}

function herokuService(SourceInventory $inventory, string $ref): SourceService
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

function herokuDatabase(SourceInventory $inventory, string $ref): SourceDatabase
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

/**
 * @param  array<string, string>  $files  path => content
 */
function herokuFiles(array $files): RepositoryFiles
{
    return new readonly class($files) implements RepositoryFiles
    {
        /**
         * @param  array<string, string>  $files
         */
        public function __construct(private array $files) {}

        public function read(SourceGit $git, string $path): ?string
        {
            return $git->lookupKey() === 'github:acme/acme-web' ? ($this->files[$path] ?? null) : null;
        }
    };
}

it('is registered for Heroku', function (): void {
    expect(resolve(SourceReaderRegistry::class)->for(ImportSourceKind::Heroku))->toBeInstanceOf(HerokuReader::class);
});

it('verifies a read-protected token and lists its teams', function (): void {
    RecordedSource::heroku();

    $account = resolve(HerokuReader::class)->verify(herokuConnection());

    expect($account->name)->toBe('Heroku')
        ->and($account->scopes)->toBe(['read-protected', 'Team acme'])
        ->and($account->missing)->toBe([]);

    Http::assertSent(fn ($request): bool => $request->url() === HerokuApi::BASE.'/teams'
        && $request->header('Authorization') === ['Bearer heroku-test-token']
        && $request->header('Accept') === [HerokuApi::ACCEPT]);
});

it('says a token without read-protected can’t read config vars', function (): void {
    RecordedSource::heroku()->answer('/apps/'.HEROKU_WEB.'/config-vars', fn () => Http::response(['id' => 'forbidden', 'message' => 'You do not have access to the app.'], 403));

    $account = resolve(HerokuReader::class)->verify(herokuConnection());

    expect(array_map(fn (MissingScope $missing): string => $missing->scope, $account->missing))->toBe(['read-protected'])
        ->and($account->scopes)->toBe(['Team acme']);
});

it('refuses a token Heroku doesn’t accept', function (): void {
    RecordedSource::heroku()->answer('/account', fn () => Http::response(['id' => 'unauthorized', 'message' => 'Invalid credentials provided.'], 401));

    expect(fn () => resolve(HerokuReader::class)->verify(herokuConnection()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect([$e->reason, $e->getMessage()])->toBe([SourceFailureReason::Unauthorized, HerokuApi::rejected()]);
        });

});

it('refuses a team the token doesn’t reach', function (): void {
    RecordedSource::heroku();

    expect(fn () => resolve(HerokuReader::class)->verify(new SourceConnection(ImportSourceKind::Heroku, 'heroku-test-token', scope: 'other-team')))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect($e->reason)->toBe(SourceFailureReason::MissingScope);
        });
});

it('stops at Heroku’s rate limit with when to continue', function (): void {
    RecordedSource::heroku()->answer('/pipelines', fn () => Http::response(['id' => 'rate_limit', 'message' => 'Your account reached the API rate limit.'], 429, ['Retry-After' => '120']));

    expect(fn () => resolve(HerokuReader::class)->discover(herokuConnection(), new SealedValues, RecordedSource::progress()))
        ->toThrow(function (SourceReaderFailed $e): void {
            expect([$e->reason, $e->retryAt?->isFuture()])->toBe([SourceFailureReason::RateLimited, true]);
        });
});

it('reads a pipeline as one project with staging and review apps', function (): void {
    [$inventory] = herokuInventory();

    expect(array_map(fn (SourceProject $project): string => $project->name, $inventory->projects))->toBe(['acme', 'side-project']);

    $acme = $inventory->projects[0];
    expect(array_map(fn (SourceEnvironment $environment): array => [$environment->name, $environment->isProduction, $environment->ephemeral], $acme->environments))
        ->toBe([['production', true, false], ['staging', false, false], ['review apps', false, true]])
        ->and(array_map(fn (SourceService $service): string => $service->name, $acme->environments[0]->services))->toBe(['acme-web', 'acme-web-worker'])
        ->and($acme->environments[1]->services[0]->ref)->toBe(HEROKU_WEB.'/web@'.HEROKU_STAGING)
        ->and($acme->environments[2]->services)->toBe([]);

    $web = herokuService($inventory, HEROKU_WEB.'/web');
    expect([$web->kind, $web->git?->provider, $web->git?->repository, $web->build?->builder, $web->start, $web->replicas])
        ->toBe([SourceServiceKind::App, 'github', 'acme/acme-web', SourceBuilder::Railpack, 'bundle exec puma -C config/puma.rb', 2])
        ->and(array_map(fn (SourceDomain $domain): array => [$domain->hostname, $domain->generated, $domain->sourceRecords], $web->domains))->toBe([
            ['acme-web-0a1b2c3d4e5f.herokuapp.com', true, []],
            ['www.acme.dev', false, ['CNAME www.acme.dev sinuous-wildflower-4b2xyz9k1m0a3b4c5d6e7f8g.herokudns.com']],
        ])
        ->and(array_map(fn (SourceSchedule $task): array => [$task->name, $task->command, $task->cron], $web->tasks))->toBe([['clock', 'bundle exec rake reports:nightly', null]])
        ->and(array_map(fn (SourceUnsupported $unsupported): string => $unsupported->detail, $web->unsupported))->toBe(['The add-on papertrail:choklad keeps running at its provider; its config vars are copied.']);

    $worker = herokuService($inventory, HEROKU_WEB.'/worker');
    expect([$worker->kind, $worker->start, $worker->domains, $worker->tasks])->toBe([SourceServiceKind::Worker, 'bundle exec sidekiq -C config/sidekiq.yml', [], []]);
});

it('turns attached databases into references and review config vars into preview values', function (): void {
    [$inventory, $values] = herokuInventory();
    $web = herokuService($inventory, HEROKU_WEB.'/web');
    $variable = fn (string $key, bool $preview = false): SourceVariable => array_find($web->variables, fn (SourceVariable $variable): bool => $variable->key === $key && $variable->preview === $preview) ?? throw new RuntimeException($key);

    expect(array_map(fn (SourceVariableReference $reference): array => [$reference->part, $reference->target], $variable('DATABASE_URL')->references))->toBe([[ReferencePart::Url, HEROKU_PG]])
        ->and(array_map(fn (SourceVariableReference $reference): array => [$reference->part, $reference->target], $variable('REDIS_URL')->references))->toBe([[ReferencePart::Url, HEROKU_REDIS]])
        ->and($variable('PAPERTRAIL_API_TOKEN')->references)->toBe([])
        ->and($values->reveal($variable('RAILS_ENV')->value))->toBe('production')
        ->and($values->reveal($variable('RAILS_ENV', true)->value))->toBe('review')
        ->and($variable('STRIPE_SECRET_KEY', true)->secret)->toBeTrue();

    $postgres = herokuDatabase($inventory, HEROKU_PG);
    expect([$postgres->engine, $postgres->databases, $postgres->users[0]->name, $postgres->access->public, $postgres->access->unlock])->toBe([SourceDatabaseEngine::Postgres, ['d4f8a1b2c3e5'], 'u7hk2b9d1x', true, null])
        ->and($values->reveal($postgres->access->url))->toContain('ec2-34-201-12-34.compute-1.amazonaws.com:5432')
        ->and($postgres->hostnames)->toBe(['ec2-34-201-12-34.compute-1.amazonaws.com', 'ec2-34-201-12-34.compute-1.amazonaws.com:5432'])
        ->and(herokuDatabase($inventory, HEROKU_REDIS)->engine)->toBe(SourceDatabaseEngine::Redis);

    $private = herokuDatabase($inventory, HEROKU_PRIVATE_PG);
    expect([$private->access->public, $private->access->unlock])->toBe([false, DataUnlock::HerokuPgBackups])
        ->and($private->unsupported[0]->detail)->toContain('Private Space');

    $side = herokuService($inventory, HEROKU_SIDE.'/web');
    expect([$side->git?->provider, $side->git?->repository, $side->build?->builder])->toBe([HerokuReader::PROVIDER, 'side-project', SourceBuilder::Railpack])
        ->and($inventory->sourceHosts)->toContain('.herokuapp.com', '.herokudns.com', 'ec2-34-201-12-34.compute-1.amazonaws.com');
});

it('keeps every value in the vault', function (): void {
    [$inventory] = herokuInventory();

    RecordedSource::secrets(HEROKU_SECRETS)(json_encode($inventory->toArray(), JSON_THROW_ON_ERROR));
});

it('reads the Procfile, heroku.yml and app.json of a repository the team reaches', function (): void {
    [$inventory, $values] = herokuInventory(herokuFiles([
        'Procfile' => "web: bundle exec puma -C config/puma.rb\nworker: bundle exec sidekiq -C config/sidekiq.yml\nrelease: bin/rails db:migrate\n",
        'app.json' => (string) json_encode(['env' => ['RAILS_ENV' => 'production', 'DEMO_MODE' => ['value' => 'on'], 'SECRET_KEY_BASE' => ['generator' => 'secret']], 'scripts' => ['postdeploy' => 'bin/rails db:seed']]),
    ]));

    $web = herokuService($inventory, HEROKU_WEB.'/web');
    $previews = array_values(array_filter($web->variables, fn (SourceVariable $variable): bool => $variable->preview));

    expect($web->release)->toBe('bin/rails db:migrate')
        ->and(herokuService($inventory, HEROKU_WEB.'/worker')->release)->toBeNull()
        // The pipeline's review config vars win over app.json's defaults.
        ->and(array_map(fn (SourceVariable $variable): array => [$variable->key, $values->reveal($variable->value)], $previews))->toBe([['RAILS_ENV', 'review'], ['STRIPE_SECRET_KEY', 'sk_test_hk-review-51a2b3'], ['DEMO_MODE', 'on']])
        ->and($inventory->warnings)->toContain('app.json of acme-web has Heroku generate SECRET_KEY_BASE for review apps; launchroom’s previews keep the value production has.')
        ->and(implode(' ', $inventory->warnings))->toContain('runs postdeploy (`bin/rails db:seed`)');
});

it('builds the Dockerfile heroku.yml names and says when a file can’t be read', function (): void {
    [$inventory] = herokuInventory(herokuFiles([
        'heroku.yml' => "build:\n  docker:\n    web: docker/web.Dockerfile\nrelease:\n  command: [./bin/release]\nrun:\n  worker: bundle exec sidekiq\n",
        'app.json' => '{"env": ',
    ]));

    $web = herokuService($inventory, HEROKU_WEB.'/web');
    expect([$web->build?->builder, $web->build?->dockerfile, $web->release])->toBe([SourceBuilder::Dockerfile, 'docker/web.Dockerfile', './bin/release'])
        ->and(herokuService($inventory, HEROKU_WEB.'/worker')->build?->dockerfile)->toBe('docker/web.Dockerfile')
        ->and($inventory->warnings)->toContain('app.json isn’t valid, so launchroom doesn’t read it.');
});

it('reads the files of a repository the user picks', function (): void {
    GitProviderFake::setUp();
    Projects::useTestKek();
    $team = Team::factory()->create();
    $repository = GitProviderFake::repository(GitProviderFake::connection($team, GitProviderKind::GitLab), 42, 'jane/side-project');
    Http::fake([
        GitProviderFake::GITLAB.'/api/v4/projects/42/repository/files/Procfile/raw*' => Http::response("web: node server.js\nrelease: node migrate.js\n"),
        GitProviderFake::GITLAB.'/api/v4/projects/42/repository/files/*' => Http::response(['message' => '404 File Not Found'], 404),
    ]);

    $values = new SealedValues;
    $inventory = new SourceInventory(ImportSourceKind::Heroku, 'Heroku', now()->toIso8601String(), [new SourceProject(HEROKU_SIDE, 'side-project', [new SourceEnvironment(HEROKU_SIDE.':production', 'production', true, [
        new SourceService(HEROKU_SIDE.'/web', 'side-project', SourceServiceKind::App, git: new SourceGit(HerokuReader::PROVIDER, 'side-project'), start: 'node server.js'),
    ])])]);
    $source = ImportSource::factory()->kind(ImportSourceKind::Heroku)->create(['team_id' => $team->id]);
    $run = ImportRun::factory()->forSource($source)->status(ImportRunStatus::Planning)->create();
    $vault = resolve(ImportVault::class);
    $vault->storeInventory($run, $inventory);
    $vault->storeValues($run, $values);
    $run->save();

    resolve(ImportRepositoryFiles::class)->afterPick($run, HEROKU_SIDE.'/web', $repository->public_id);

    expect($vault->inventory($run->fresh())?->projects[0]->environments[0]->services[0]->release)->toBe('node migrate.js');

    // Another team's repository is never read.
    $other = GitProviderFake::repository(GitProviderFake::connection(Team::factory()->create(), GitProviderKind::GitLab, accountId: 8), 43, 'eve/other');
    $before = $vault->inventory($run->fresh());
    resolve(ImportRepositoryFiles::class)->afterPick($run->fresh(), HEROKU_SIDE.'/web', $other->public_id);
    expect($vault->inventory($run->fresh()))->toEqual($before);
});

it('plans the pipeline with its staging environment, links and the questions Heroku leaves open', function (): void {
    [$inventory, $values] = herokuInventory();

    $result = ImportPlanner::plan($inventory, $values, new ImportChoices, ImportInventories::context(['acme/acme-web']));
    $plan = $result->plan;

    $acme = array_find($plan->projects, fn ($project): bool => $project->name === 'acme');
    expect($acme)->not->toBeNull();

    $services = $acme->blueprint->services;
    expect(array_map(fn (BlueprintService $service): string => $service->key, $services))->toContain('acme-web')
        ->and(array_map(fn (PlannedEnvironment $environment): string => $environment->name, $plan->environments))->toContain('staging');

    $links = array_map(fn (InferredLink $link): array => [$link->kind, $link->to], $plan->links);
    expect($links)->toContain([LinkKind::Explicit, HEROKU_PG], [LinkKind::Explicit, HEROKU_REDIS]);

    $data = array_find($plan->data, fn ($item): bool => $item->source === HEROKU_PG && $item->environment === null);
    expect($data?->path)->toBe(DataPath::Url);

    $questions = array_map(fn (NeedsYouQuestion $question): array => [$question->type, $question->subject], $plan->questions);
    expect($questions)->toContain(
        [NeedsYouType::PickRepository, HEROKU_SIDE.'/web'],
        [NeedsYouType::CronSchedule, HEROKU_WEB.'/web:clock'],
        [NeedsYouType::ReachDatabase, HEROKU_PRIVATE_PG],
    );
    expect(array_find($plan->questions, fn (NeedsYouQuestion $question): bool => $question->type === NeedsYouType::ReachDatabase)?->unlock)->toBe(DataUnlock::HerokuPgBackups)
        ->and(array_find($plan->questions, fn (NeedsYouQuestion $question): bool => $question->type === NeedsYouType::CronSchedule)?->command)->toBe('bundle exec rake reports:nightly')
        // The app deploys by `git push heroku`: the question names Heroku, not a repository launchroom can't reach.
        ->and(array_find($plan->questions, fn (NeedsYouQuestion $question): bool => $question->type === NeedsYouType::PickRepository)?->detail)->toStartWith('Heroku doesn’t say which repository');

    RecordedSource::secrets(HEROKU_SECRETS)(json_encode($plan->toArray(), JSON_THROW_ON_ERROR));
});
