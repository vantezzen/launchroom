<?php

declare(strict_types=1);

use App\Data\Imports\DataAccess;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\PlannedDataItem;
use App\Data\Imports\PlannedLiteral;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceEnvironment;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceVariableReference;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\ReferencePart;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Support\Blueprints\BlueprintValidator;
use App\Support\Imports\ImportPlanner;
use App\Support\Imports\PlanResult;
use Tests\Support\ImportInventories;

/**
 * Persistent environments (D134, docs/25 §3.5): a lasting non-production
 * environment of a source project becomes a launchroom persistent
 * environment created from production, with only the values that differ
 * and its own data; pull request environments stay preview settings.
 */
function ipeRailway(ImportInventories $source, string $stagingKey = 'staging-key', bool $stagingPublic = true, ?string $stagingSecret = 'stage'): SourceProject
{
    $web = static fn (string $databaseUrl, string $apiKey, ?string $secret): SourceService => $source->app('svc-web', 'web', [
        $source->reference('DATABASE_URL', '${{Postgres.DATABASE_URL}}', $databaseUrl, [
            new SourceVariableReference('${{Postgres.DATABASE_URL}}', ReferencePart::Url, 'DATABASE_URL', 'svc-pg'),
        ]),
        ...$source->variables(['API_KEY' => $apiKey, 'LOG_LEVEL' => 'info', 'SESSION_SECRET' => $secret]),
    ], overrides: ['hostnames' => ['web.railway.internal']]);
    $postgres = static fn (string $url, bool $public): SourceDatabase => $source->postgres('svc-pg', 'Postgres', ['postgres.railway.internal'], databases: ['railway'], url: $url, public: $public, sizeBytes: 50_000_000);

    $production = new SourceEnvironment('env-prod', 'production', true,
        [$web('postgresql://postgres:p@postgres.railway.internal:5432/railway', 'prod-key', 'prod')],
        [$postgres('postgresql://postgres:prod-pass@roundhouse.proxy.rlwy.net:41234/railway', true)],
    );
    $staging = new SourceEnvironment('env-staging', 'staging', false,
        [$web('postgresql://postgres:s@postgres.railway.internal:5432/railway', $stagingKey, $stagingSecret)],
        [$postgres('postgresql://postgres:stage-pass@viaduct.proxy.rlwy.net:52345/railway', $stagingPublic)],
    );
    $pullRequest = new SourceEnvironment('env-pr-12', 'pr-12', false, [$web('postgresql://x@y/z', 'pr-key', 'pr')]);

    return new SourceProject('rw-1', 'acme-app', [$production, $staging, $pullRequest]);
}

function ipePlan(ImportInventories $source, array $projects, ?ImportChoices $choices = null, ImportSourceKind $kind = ImportSourceKind::Railway): PlanResult
{
    return ImportPlanner::plan(ImportInventories::inventory($kind, $projects), $source->values, $choices ?? new ImportChoices, ImportInventories::context());
}

test('a lasting staging environment becomes a persistent environment with only the values that differ', function (): void {
    $source = new ImportInventories;
    $result = ipePlan($source, [ipeRailway($source)]);
    $project = $result->plan->projects[0];

    expect($result->plan->environments)->toHaveCount(1);
    $staging = $result->plan->environments[0];

    expect($staging->name)->toBe('staging')
        ->and($staging->key)->toBe("env:{$project->key}:staging")
        ->and($staging->project)->toBe($project->key)
        ->and($staging->source)->toBe('env-staging')
        // DATABASE_URL is a reference in production (environment-relative), LOG_LEVEL is the same.
        ->and(array_map(static fn (PlannedLiteral $literal): string => $literal->name, $staging->literals))->toBe(['API_KEY', 'SESSION_SECRET'])
        ->and($staging->literals[0]->service)->toBe('web')
        ->and($result->values->reveal($staging->literals[0]->valueRef))->toBe('staging-key')
        ->and(BlueprintValidator::errors($project->blueprint))->toBe([]);

    // The plan stays value-free.
    expect(json_encode($result->plan))->not->toContain('staging-key')->not->toContain('stage-pass');
});

test('the staging database copies its own data into the environment', function (): void {
    $source = new ImportInventories;
    $result = ipePlan($source, [ipeRailway($source)]);
    $staging = $result->plan->environments[0];

    $data = array_values(array_filter($result->plan->data, static fn (PlannedDataItem $item): bool => $item->environment === $staging->key));
    $production = array_values(array_filter($result->plan->data, static fn (PlannedDataItem $item): bool => $item->environment === null));

    expect($data)->toHaveCount(1)
        ->and($production)->toHaveCount(1)
        ->and($data[0]->key)->not->toBe($production[0]->key)
        ->and($data[0]->service)->toBe($production[0]->service)
        ->and($data[0]->path)->toBe(DataPath::Url)
        ->and($result->values->reveal($data[0]->urlRef))->toBe('postgresql://postgres:stage-pass@viaduct.proxy.rlwy.net:52345/railway')
        ->and($data[0]->question)->toBeNull();
});

test('a staging database launchroom can’t reach starts empty with a note, and unreadable values keep production’s', function (): void {
    $source = new ImportInventories;
    $result = ipePlan($source, [ipeRailway($source, stagingPublic: false, stagingSecret: null)]);
    $staging = $result->plan->environments[0];
    $data = array_values(array_filter($result->plan->data, static fn (PlannedDataItem $item): bool => $item->environment === $staging->key));
    $notes = collect($staging->notes)->pluck('message')->implode(' ');

    expect($data[0]->path)->toBe(DataPath::Empty)
        ->and($notes)->toContain('starts empty')
        ->and($notes)->toContain('SESSION_SECRET of web in staging can’t be read')
        ->and(array_map(static fn (PlannedLiteral $literal): string => $literal->name, $staging->literals))->toBe(['API_KEY']);
});

test('pull request environments stay preview settings and a left-out environment isn’t created', function (): void {
    $source = new ImportInventories;
    $result = ipePlan($source, [ipeRailway($source)]);
    $notes = collect($result->plan->projects[0]->notes)->pluck('message')->implode(' ');

    expect(collect($result->plan->environments)->pluck('source')->all())->toBe(['env-staging'])
        ->and($notes)->toContain('pr-12 of acme-app is a pull request’s environment');

    $leftOut = ipePlan($source, [ipeRailway($source)], new ImportChoices(leaveOut: ['env-staging']));

    expect($leftOut->plan->environments)->toBe([])
        ->and(array_filter($leftOut->plan->data, static fn (PlannedDataItem $item): bool => $item->environment !== null))->toBe([]);
});

test('a source marking an environment ephemeral keeps it out whatever its name', function (): void {
    $source = new ImportInventories;
    $project = ipeRailway($source);
    $project->environments[1]->ephemeral = true;

    expect(ipePlan($source, [$project])->plan->environments)->toBe([]);
});

test('items of another environment are matched to production by name when the source gives them other refs', function (): void {
    $source = new ImportInventories;
    $db = static fn (string $ref, string $url): SourceDatabase => new SourceDatabase(ref: $ref, name: 'acme-db', engine: SourceDatabaseEngine::Postgres, version: '16', hostnames: [$ref], databases: ['acme'], access: new DataAccess(url: $source->seal($url), public: true));
    $production = new SourceEnvironment('co-prod', 'production', true,
        [$source->app('co-web', 'acme-web', $source->variables(['DATABASE_URL' => 'postgres://u:p@co-db:5432/acme', 'FEATURE' => 'off']))],
        [$db('co-db', 'postgres://u:p@203.0.113.9:5432/acme')],
    );
    $staging = new SourceEnvironment('co-staging', 'staging', false,
        [$source->app('co-web-staging', 'acme-web', $source->variables(['DATABASE_URL' => 'postgres://u:p@co-db-staging:5432/acme', 'FEATURE' => 'on']))],
        [$db('co-db-staging', 'postgres://u:p@203.0.113.9:5433/acme')],
    );

    $result = ipePlan($source, [new SourceProject('co-acme', 'acme', [$production, $staging])], kind: ImportSourceKind::Coolify);
    $environment = $result->plan->environments[0];

    expect(array_map(static fn (PlannedLiteral $literal): string => $literal->name, $environment->literals))->toBe(['FEATURE'])
        ->and(array_values(array_filter($result->plan->data, static fn (PlannedDataItem $item): bool => $item->environment === $environment->key))[0]->source)->toBe('co-db-staging');
});

test('the plan with environments is deterministic', function (): void {
    $source = new ImportInventories;
    $project = ipeRailway($source);

    expect(json_encode(ipePlan($source, [$project])->plan))->toBe(json_encode(ipePlan($source, [$project])->plan));
});
