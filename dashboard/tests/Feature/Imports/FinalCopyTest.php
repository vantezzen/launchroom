<?php

declare(strict_types=1);

use App\Actions\Deployments\SweepDeployments;
use App\Actions\Imports\AdvanceImportRuns;
use App\Actions\Servers\RenderNodeState;
use App\Data\Domains\DnsCheckData;
use App\Enums\DaemonFeature;
use App\Enums\DomainKind;
use App\Enums\Domains\DnsCheckStatus;
use App\Models\DaemonTask;
use App\Models\Domain;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Placement;
use App\Models\Server;
use App\Models\User;
use App\Services\Holds\LatestCopyHolds;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\TestCase;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Backups;
use Tests\Support\ImportRuns;
use Tests\Support\Projects;

/*
| The final copy of an import (D145, docs/25 §6.5): the first copy is
| measured and the cutover page says how long Copy latest data takes; a
| Postgres source above the threshold copies with several jobs on servers
| with finalCopy; while Copy latest data holds the apps, their domains that
| point at launchroom answer with the edge's maintenance page.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
});

function fcTick(): void
{
    resolve(AdvanceImportRuns::class)->handle();
}

function fcDatabase(ImportRun $run): ImportRunItem
{
    return ImportRunItem::query()->where('import_run_id', $run->id)->where('kind', 'database')->sole();
}

/**
 * Starts the run and copies its database: the reach step reports
 * $sourceBytes, the copy $copy (merged into a successful result).
 *
 * @param  array<string, mixed>  $copy
 */
function fcCopy(TestCase $test, Server $server, ImportRun $run, User $owner, int $sourceBytes, array $copy = []): DaemonTask
{
    $test->actingAs($owner)->post(route('imports.start', $run))->assertSessionHasNoErrors();
    Projects::report($server);
    Projects::report($server);
    fcTick();

    ImportRuns::succeed($server, ImportRuns::lease($server), ['mode' => 'inspect', 'empty' => true, 'sourceBytes' => $sourceBytes]);
    $task = ImportRuns::lease($server);
    ImportRuns::succeed($server, $task, ['mode' => 'import', 'tables' => 12, 'sizeBytes' => 9_500_000, ...$copy]);
    ImportRuns::succeed($server, ImportRuns::lease($server), ['mode' => 'inspect', 'tables' => 12]);

    return $task;
}

function fcDeploy(TestCase $test, Server $server): void
{
    for ($i = 0; $i < 4; $i++) {
        Projects::report($server);
        $test->travel(31)->seconds();
        resolve(SweepDeployments::class)->handle();
        fcTick();
    }
}

function fcFeatures(Server $server, DaemonFeature ...$more): void
{
    $server->forceFill(['daemon_features' => [DaemonFeature::DataTransfer->value, DaemonFeature::ProjectImports->value, DaemonFeature::ServiceStop->value, ...array_map(static fn (DaemonFeature $f): string => $f->value, $more)]])->save();
}

test('the first copy is measured and the cutover page says how long the final copy takes', function (): void {
    [$team, $server, , $owner] = ImportRuns::team();
    $run = ImportRuns::planning($team, $owner, keep: true);
    $gib = 1024 ** 3;
    fcCopy($this, $server, $run, $owner, 5 * $gib, ['durationMs' => 361_000, 'sizeBytes' => (int) (4.2 * $gib), 'rows' => 1_312_000, 'jobs' => 2]);
    $state = fcDatabase($run)->state;

    expect($state->firstCopyMs)->toBe(361_000)
        ->and($state->firstCopyRows)->toBe(1_312_000)
        ->and($state->firstCopyJobs)->toBe(2);

    $this->actingAs($owner)->get(route('imports.cutover', $run))->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->where('databases.0.estimate', 'The first copy took 6 min for 4.2 GB (1.3 million rows), so the final copy takes about as long.')
        ->where('databases.0.consequence', 'Its apps here show a maintenance page until the copy is in. Writes made on '.$run->source_label.' after the copy starts are lost, so stop the app there first.'));
});

test('a Postgres source above the threshold copies with several jobs on servers that can', function (int $sourceBytes, bool $feature, bool $parallel): void {
    [$team, $server, , $owner] = ImportRuns::team();
    config()->set('launchroom.imports.parallel_copy_min_bytes', 50_000_000);

    if ($feature) {
        fcFeatures($server, DaemonFeature::FinalCopy);
    }

    $spec = fcCopy($this, $server, ImportRuns::planning($team, $owner), $owner, $sourceBytes)->spec;

    expect($spec->parallel ?? false)->toBe($parallel)
        ->and($spec->resources->cpus)->toEqual($parallel ? 2 : 1);
})->with([
    'large, finalCopy' => [60_000_000, true, true],
    'small, finalCopy' => [40_000_000, true, false],
    'large, an older launchroomd' => [60_000_000, false, false],
]);

test('while copy latest data holds the apps, their domains that point here show the maintenance page', function (): void {
    [$team, $server, , $owner] = ImportRuns::team();
    fcFeatures($server, DaemonFeature::FinalCopy);
    $run = ImportRuns::planning($team, $owner, keep: true);
    fcCopy($this, $server, $run, $owner, 9_000_000);
    fcDeploy($this, $server);
    $domain = Domain::query()->where('hostname', 'shop.example.com')->sole();
    $routeOf = static fn (string $host): ?array => collect(Projects::domainRoutes($server->refresh()))->first(static fn (array $route): bool => in_array($host, $route['hosts'], true));

    $this->actingAs($owner)->post(route('imports.items.copy-latest', [$run, fcDatabase($run)]), ['sourceStopped' => true])->assertSessionHasNoErrors();
    $held = LatestCopyHolds::heldBy(fcDatabase($run));
    resolve(RenderNodeState::class)->handle($server->refresh());

    // Still at the old platform: nothing here. The launchroom address shows the page.
    $generated = Domain::query()->whereIn('service_instance_id', $held)->where('kind', DomainKind::Generated->value)->first();
    expect($routeOf('shop.example.com'))->toBeNull();

    if ($generated instanceof Domain) {
        expect($routeOf($generated->hostname))->toMatchArray(['maintenance' => true, 'upstreams' => []]);
    }

    // Pointing here: the maintenance page, also while the copy runs.
    $domain->forceFill(['verification' => new DnsCheckData(DnsCheckStatus::Ok, 'shop.example.com', ['203.0.113.10'], ['203.0.113.10'], null, 'Points here.', CarbonImmutable::now()->toIso8601ZuluString())])->save();
    $apps = Placement::query()->whereIn('service_instance_id', $held)->pluck('workload_id')->mapWithKeys(static fn (string $id): array => [$id => 'exited'])->all();
    Projects::report($server, phases: $apps);
    fcTick();
    resolve(RenderNodeState::class)->handle($server->refresh());
    expect($routeOf('shop.example.com'))->toMatchArray(['maintenance' => true, 'upstreams' => []])
        ->and($routeOf('shop.example.com'))->not->toHaveKey('stopped');

    // An edge without finalCopy renders no maintenance route.
    fcFeatures($server);
    resolve(RenderNodeState::class)->handle($server->refresh());
    expect($routeOf('shop.example.com'))->toBeNull();

    // The copy ended: the hold and the page end.
    fcFeatures($server, DaemonFeature::FinalCopy);
    ImportRuns::succeed($server, ImportRuns::lease($server), ['mode' => 'import', 'tables' => 12, 'sizeBytes' => 9_900_000]);
    resolve(RenderNodeState::class)->handle($server->refresh());
    expect(LatestCopyHolds::instanceIds())->toBe([])
        ->and($routeOf('shop.example.com')['maintenance'] ?? false)->toBeFalse();
});
