<?php

declare(strict_types=1);

use App\Actions\Imports\AdvanceImportRuns;
use App\Actions\Imports\SkipImportItem;
use App\Data\Imports\SourceVariable;
use App\Enums\Imports\ImportRunStatus;
use App\Enums\TeamRole;
use App\Events\Broadcasts\ImportChanged;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportRunItem;
use App\Models\Imports\ImportSource;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Support\Imports\SealedValues;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Backups;
use Tests\Support\ImportRuns;
use Tests\Support\Projects;

/*
| The import pages and their props (docs/25 §6.3, §9): one address per run
| whose component follows its status, keys and counts only (never a value
| or a token), owners and admins only, other teams not found.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
});

/**
 * @return array{Team, Server, string, User, ImportRun}
 */
function ipgRunning(TestCase $test): array
{
    [$team, $server, $keypair, $owner] = ImportRuns::team();
    $run = ImportRuns::planning($team, $owner);
    $test->actingAs($owner)->post(route('imports.start', $run))->assertSessionHasNoErrors();

    return [$team, $server, $keypair, $owner, $run->refresh()];
}

test('the list and the new import page show the platforms and kept sources', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    ImportSource::factory()->create(['team_id' => $team->id, 'keep' => true, 'label' => 'Dokploy (acme)']);

    $this->actingAs($owner)->get(route('imports.create', ['source' => 'coolify']))->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->component('imports/new')
        ->where('selected', 'coolify')
        ->where('hasServer', true)
        ->where('canAllowPrivateNetwork', false)
        ->has('options', 12)
        ->where('options.0.label', 'Dokploy')
        ->where('options.0.group', 'panel')
        ->where('options.0.needsBaseUrl', true)
        ->where('options.0.prerequisite', null)
        ->where('options.1.prerequisite', 'Turn on API access in Coolify first: Settings, Advanced, API access.')
        ->where('teams.canImport', true)
        ->has('sources', 1));

    $this->get(route('imports.index'))->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->component('imports/index')->has('sources', 1)->has('runs', 0));
});

test('a planning run renders Choose and Review with the plan, counts and the start state', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    $run = ImportRuns::planning($team, $owner);

    $response = $this->actingAs($owner)->get(route('imports.show', [$run, 'step' => 'review']))->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->component('imports/plan')
        ->where('step', 'review')
        ->where('counts.projects', 1)
        ->where('counts.apps', 1)
        ->where('counts.databases', 1)
        ->where('counts.domains', 1)
        ->where('projects.0.name', 'Shop')
        ->where('projects.0.items.0.kind', 'image')
        ->where('projects.0.items.0.variables', 2)
        ->where('stats.projects', 1)
        ->where('stats.domains', 1)
        ->where('canStart', true)
        ->where('startBlocked', null)
        ->has('plan.projects', 1)
        ->has('previews.prj-shop.services', 2)
        ->has('servers', 1));

    expect($response->getContent())->not->toContain(ImportRuns::SECRET)->not->toContain('source-db-password');
});

test('choices recompute the plan and a pasted answer is kept only by ref', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    $values = new SealedValues;
    $project = ImportRuns::shop($values);
    $project->environments[0]->services[0]->variables[] = new SourceVariable('STRIPE_KEY', readable: false, secret: true);
    $run = ImportRuns::planning($team, $owner, [$project], values: $values);

    $this->actingAs($owner)->put(route('imports.choices', $run), ['everything' => false, 'projects' => [], 'names' => ['prj-shop' => 'Renamed']])->assertSessionHasNoErrors();
    expect($run->refresh()->plan?->projects)->toBe([]);
    $this->get(route('imports.show', $run))->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('canStart', false)->where('startBlocked', 'Choose at least one project to import.'));

    $this->put(route('imports.choices', $run), ['everything' => true, 'names' => ['prj-shop' => 'Renamed']])->assertSessionHasNoErrors();
    expect($run->refresh()->plan?->projects[0]->name)->toBe('Renamed');

    $this->post(route('imports.answers', $run), ['questionId' => 'value_unknown:app-web:STRIPE_KEY', 'choice' => 'provide_value', 'value' => 'sk_pasted_in_review'])->assertSessionHasNoErrors();
    $this->post(route('imports.answers', $run), ['questionId' => 'value_unknown:app-web:STRIPE_KEY', 'choice' => 'rename'])->assertSessionHasErrors('choice');
    $this->post(route('imports.answers', $run), ['questionId' => 'nope:x', 'choice' => 'leave'])->assertSessionHasErrors('questionId');

    $run->refresh();
    $page = $this->get(route('imports.show', $run));

    expect($run->plan?->question('value_unknown:app-web:STRIPE_KEY')?->isSettled())->toBeTrue()
        ->and($run->choices->answers[0]->valueRef)->toStartWith('v')
        ->and($run->plan?->projects[0]->name)->toBe('Renamed')
        ->and($page->getContent())->not->toContain('sk_pasted_in_review')
        ->and(json_encode(DB::table('import_runs')->get()))->not->toContain('sk_pasted_in_review');
});

test('a running run renders the run page with its rows and actions, without any value', function (): void {
    [, , , $owner, $run] = ipgRunning($this);

    $response = $this->get(route('imports.show', $run))->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->component('imports/run')
        ->where('run.status', 'running')
        ->where('progress.projectsTotal', 1)
        ->where('projects.0.name', 'Shop')
        ->where('projects.0.project.kind', 'project')
        ->where('projects.0.project.step', 'prepare')
        ->has('projects.0.databases', 1)
        ->where('projects.0.databases.0.skipWarning', SkipImportItem::DATABASE_WARNING)
        ->where('projects.0.domains.0.label', 'shop.example.com')
        // Skip is offered where the run stopped on a row, not on rows still running or to come.
        ->where('projects.0.project.canSkip', false)
        ->where('done', null));

    expect($response->getContent())->not->toContain(ImportRuns::SECRET)->not->toContain('source-db-password');
    $this->get(route('imports.cutover', $run))->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->component('imports/cutover')
        ->where('domains.0.hostname', 'shop.example.com')
        ->where('domains.0.state', 'at_source')
        ->where('domains.0.records.0.type', 'A')
        ->where('domains.0.records.0.value', '203.0.113.7')
        ->where('databases.0.canRun', false));
});

test('an ended run shows the done summary, never greener than its worst row', function (): void {
    [, , , $owner, $run] = ipgRunning($this);
    $this->post(route('imports.cancel', $run));

    $this->get(route('imports.show', $run))->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->component('imports/run')
        ->where('done.title', 'Import cancelled')
        ->where('done.tokenDeleted', true)
        ->where('done.revokeHint', 'Delete the API key in Dokploy: Settings → Profile → API/CLI.'));
});

test('the sidebar shows the running import to people who may import', function (): void {
    [$team, , , $owner, $run] = ipgRunning($this);
    $developer = memberOf($team, TeamRole::Developer);

    $this->actingAs($owner)->get(route('imports.index'))->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->where('import.id', $run->public_id)
        ->where('import.label', 'Importing from '.$run->source_label)
        ->where('import.projectsTotal', 1));
    $this->actingAs($developer)->followingRedirects()->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('import', null)->where('teams.canImport', false));
});

test('owners and admins import; developers and viewers are refused; other teams find nothing', function (TeamRole $role, bool $allowed): void {
    [$team, , , $owner, $run] = ipgRunning($this);
    $item = ImportRunItem::query()->where('import_run_id', $run->id)->orderBy('position')->firstOrFail();
    $member = $role === TeamRole::Owner ? $owner : memberOf($team, $role);
    $status = $allowed ? 200 : 403;

    $this->actingAs($member)->get(route('imports.index'))->assertStatus($status);
    $this->get(route('imports.create'))->assertStatus($status);
    $this->get(route('imports.show', $run))->assertStatus($status);
    $this->get(route('imports.cutover', $run))->assertStatus($status);

    if (! $allowed) {
        $this->put(route('imports.choices', $run), ['everything' => true])->assertForbidden();
        $this->post(route('imports.answers', $run), ['questionId' => 'x', 'choice' => 'leave'])->assertForbidden();
        $this->post(route('imports.start', $run))->assertForbidden();
        $this->post(route('imports.discover', $run))->assertForbidden();
        $this->post(route('imports.cancel', $run))->assertForbidden();
        $this->post(route('imports.items.retry', [$run, $item]))->assertForbidden();
        $this->post(route('imports.items.skip', [$run, $item]))->assertForbidden();
        $this->post(route('imports.items.copy-latest', [$run, $item]), ['sourceStopped' => true])->assertForbidden();
        $this->post(route('imports.items.check', [$run, $item]))->assertForbidden();
        expect($run->refresh()->status->isOpen())->toBeTrue();
    }

    $stranger = memberOf(Team::factory()->create(), TeamRole::Owner);
    $this->actingAs($stranger)->get(route('imports.show', $run))->assertNotFound();
    $this->post(route('imports.cancel', $run))->assertNotFound();
    $this->post(route('imports.items.retry', [$run, $item]))->assertNotFound();
})->with([
    'owner' => [TeamRole::Owner, true],
    'admin' => [TeamRole::Admin, true],
    'developer' => [TeamRole::Developer, false],
    'viewer' => [TeamRole::Viewer, false],
]);

test('an item of another run of the same team is not found under this run', function (): void {
    [$team, , , $owner, $run] = ipgRunning($this);
    $other = ImportRuns::planning($team, $owner);
    $foreign = ImportRunItem::factory()->create(['team_id' => $team->id, 'import_run_id' => $other->id]);

    $this->actingAs($owner)->post(route('imports.items.retry', [$run, $foreign]))->assertNotFound();
});

test('run changes are broadcast to the team’s imports channel as nudges, never with a value', function (): void {
    Event::fake([ImportChanged::class]);
    Log::spy();
    [, $server, , $owner, $run] = ipgRunning($this);
    Projects::report($server);
    Projects::report($server);
    resolve(AdvanceImportRuns::class)->handle();

    Event::assertDispatched(ImportChanged::class, function (ImportChanged $event) use ($run): bool {
        $payload = json_encode($event->broadcastWith(), JSON_THROW_ON_ERROR);

        return $event->runId === $run->public_id
            && $event->broadcastOn()[0]->name === 'private-imports.'.$run->team()->value('public_id')
            && ! str_contains($payload, ImportRuns::SECRET)
            && ! str_contains($payload, 'source-db-password');
    });

    Log::shouldNotHaveReceived('info', [Mockery::on(static fn ($message): bool => str_contains((string) $message, ImportRuns::SECRET))]);
});

test('only people who may import join the imports channel', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    $developer = memberOf($team, TeamRole::Developer);
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
        'broadcasting.connections.reverb.options.host' => 'localhost',
    ]);
    Broadcast::forgetDrivers();
    require base_path('routes/channels.php');
    $auth = ['socket_id' => '1234.5678', 'channel_name' => "private-imports.{$team->public_id}"];

    $this->actingAs($owner)->post('/broadcasting/auth', $auth)->assertOk()->assertJsonStructure(['auth']);
    $this->actingAs($developer)->post('/broadcasting/auth', $auth)->assertForbidden();
    // Other teams' ids don't resolve: not found, like any team-scoped binding.
    $this->actingAs(memberOf(Team::factory()->create(), TeamRole::Owner))->post('/broadcasting/auth', $auth)->assertNotFound();
});

test('a discovering run renders the reading page', function (): void {
    [$team, , , $owner] = ImportRuns::team();
    $source = ImportSource::factory()->create(['team_id' => $team->id]);
    $run = ImportRun::factory()->forSource($source)->create(['discovery' => ['phase' => 'services', 'done' => 3, 'total' => 8]]);

    $this->actingAs($owner)->get(route('imports.show', $run))->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->component('imports/discover')
        ->where('run.status', ImportRunStatus::Discovering->value)
        ->where('phase', 'services')
        ->where('done', 3)
        ->where('total', 8)
        ->where('reconnect', false)
        ->where('option.kind', 'dokploy'));
});
