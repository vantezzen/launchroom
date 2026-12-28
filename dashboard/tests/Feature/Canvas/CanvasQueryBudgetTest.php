<?php

declare(strict_types=1);

use App\Actions\Connections\CreateConnection;
use App\Data\Audit\AuditActor;
use App\Enums\ConnectionMode;
use App\Enums\ConnectionStyle;
use App\Enums\TeamRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Team;
use Illuminate\Support\Facades\DB;
use Tests\Support\Projects;

/*
 * Query budgets of the canvas and the service panel (docs/10 §2.5): the
 * count must not grow with the number of services (no N+1), stays under a
 * fixed budget, and opening a service (`only: ['panel']`) doesn't rebuild
 * the canvas. Raise a budget only with a reason.
 */

beforeEach(function (): void {
    Projects::useTestKek();
    $this->team = Team::factory()->create();
    $this->developer = memberOf($this->team, TeamRole::Developer);
    Projects::server($this->team);
    $this->project = Projects::create($this->team);
    $this->production = $this->project->production()->sole();
    $this->web = Projects::image($this->project, 'web');
    $this->postgres = Projects::postgres($this->project);
    resolve(CreateConnection::class)->handle($this->web, $this->postgres, ConnectionMode::Private, ConnectionStyle::Url, null, AuditActor::system());
});

/**
 * @return list<string>
 */
function canvasQueries(Closure $request): array
{
    // Warm up first: the first request of a test creates singletons (instance settings).
    $request();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $request();
    DB::disableQueryLog();

    return array_values(array_map(static fn (array $query): string => $query['query'], DB::getQueryLog()));
}

/**
 * Headers of an Inertia partial reload of the canvas page.
 *
 * @return array<string, string>
 */
function panelReloadHeaders(): array
{
    return [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) resolve(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => 'projects/canvas',
        'X-Inertia-Partial-Data' => 'panel',
    ];
}

/**
 * How often the environment's current spec was built (CurrentEnvironmentSpec
 * reads the project's variables exactly once per build).
 *
 * @param  list<string>  $queries
 */
function specBuilds(array $queries): int
{
    return count(array_filter($queries, static fn (string $sql): bool => str_starts_with($sql, 'select * from "variables" where "project_id" = ?')));
}

function addServices(mixed $test): void
{
    foreach (['api', 'worker', 'admin'] as $name) {
        $service = Projects::image($test->project, $name);
        resolve(CreateConnection::class)->handle($service, $test->postgres, ConnectionMode::Private, ConnectionStyle::Url, null, AuditActor::system());
    }

    Projects::postgres($test->project, 'analytics');
}

test('the canvas runs a fixed number of queries', function (): void {
    $url = route('projects.canvas', [$this->project, $this->production]);
    $before = canvasQueries(fn () => $this->actingAs($this->developer)->get($url)->assertOk());

    addServices($this);

    $after = canvasQueries(fn () => $this->actingAs($this->developer)->get($url)->assertOk()->assertInertia(fn ($page) => $page->has('nodes', 6)));

    // 49 since the nodes' security updates and last test restore (D120);
    // 50 since Add database checks the team's server platforms for PostGIS (D132);
    // 51 since Copy latest data holds the apps of an imported database (D134.3, one more hold source);
    // 52 since database upgrades hold the apps of the database (D148, one more hold source);
    // 53 since "Site is live" looks for a first deployment to celebrate (D166);
    // 55 since a storage move holds its service (one more hold source) and the sidebar shows storage that needs attention (D170);
    // +1: network storage that gets another address holds its services (one more hold source, D170);
    // +3: the first deployment card looks for services that never went live, with their newest deployments (D185).
    expect(count($after))->toBe(count($before))
        ->and(count($after))->toBeLessThanOrEqual(61)
        ->and(specBuilds($after))->toBe(1);
});

test('the service panel runs a fixed number of queries and builds the environment spec once', function (string $tab): void {
    $url = $tab === 'settings'
        ? route('projects.services.section', [$this->project, $this->production, $this->web, 'general'])
        : route('projects.services.show', [$this->project, $this->production, $this->web, $tab]);
    $before = canvasQueries(fn () => $this->actingAs($this->developer)->get($url)->assertOk());

    addServices($this);

    $after = canvasQueries(fn () => $this->actingAs($this->developer)->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('panel.tab', $tab)));

    // Settings: 70 since the shell's open-alert count and server line (D87), one query each on every page;
    // 71 since an image service's update check (D106); +2 for hibernation (D115): the services' groups and the header's Wake now;
    // +1 for the nodes' security updates and last test restore (D120); +1 for Add database's
    // PostGIS platform check (D132); settings +4 more for the service's deploy hooks (D124) and routing options (D127);
    // +1 for the Copy latest data hold source (D134.3); +1 for the database upgrade hold source (D148);
    // settings -1: the domains' DNS records, the edge list and the rate limit's servers to update
    // share one query of the team's edges (D147, D151; they were three);
    // +1: an image service counts its crons for Stop/Restart "Include its crons" (D152);
    // +1: "Site is live" looks for a first deployment to celebrate (D166);
    // +2: the storage move hold source and the sidebar's storage signal (D170);
    // +2: the storage address hold source, and Stop asks whether its network storage answers (D170);
    // +3: the canvas behind the panel looks for a first deployment to show (D185).
    expect(count($after))->toBe(count($before))
        ->and(count($after))->toBeLessThanOrEqual($tab === 'settings' ? 91 : 72)
        ->and(specBuilds($after))->toBe(1);
})->with(['deployments', 'logs', 'settings']);

test('opening a service reloads the panel without rebuilding the canvas', function (): void {
    addServices($this);
    $url = route('projects.services.show', [$this->project, $this->production, $this->web, 'deployments']);

    $queries = canvasQueries(fn () => $this->actingAs($this->developer)
        ->withHeaders(panelReloadHeaders())
        ->get($url)
        ->assertOk()
        ->assertJsonPath('props.panel.serviceId', $this->web->public_id)
        ->assertJsonMissingPath('props.nodes')
        ->assertJsonMissingPath('props.projects'));

    $canvasOnly = array_filter($queries, static fn (string $sql): bool => str_contains($sql, '"canvas_layouts"') || str_contains($sql, '"icon_path"'));

    expect($canvasOnly)->toBe([])
        ->and(specBuilds($queries))->toBe(1)
        ->and(count($queries))->toBeLessThanOrEqual(26);
});
