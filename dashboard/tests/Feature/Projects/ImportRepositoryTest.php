<?php

declare(strict_types=1);

use App\Data\Services\GitSource;
use App\Enums\ConnectionStyle;
use App\Enums\DaemonTaskStatus;
use App\Enums\DatabaseEngine;
use App\Enums\Previews\ForkPolicy;
use App\Enums\ServiceKind;
use App\Enums\TeamRole;
use App\Enums\VariableType;
use App\Models\AuditEvent;
use App\Models\Connection;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Previews\PreviewSettings;
use App\Models\Project;
use App\Models\Service;
use App\Models\Team;
use App\Models\Variable;
use App\Queries\CurrentEnvironmentSpec;
use App\Services\Variables\SpecVariableResolver;
use App\Services\Variables\VariableStore;
use App\Support\Git\DeployBranch;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\GitHubFake;
use Tests\Support\Projects;

beforeEach(function (): void {
    GitHubFake::setUp();
    Projects::useTestKek();
    $this->team = Team::factory()->create();
    $this->developer = memberOf($this->team, TeamRole::Developer);
    $this->viewer = memberOf($this->team, TeamRole::Viewer);
    $this->repository = GitHubFake::repository(GitHubFake::installation(GitHubFake::app($this->team)), 555, 'octo-org/shop');

    Http::fake([
        'https://api.github.com/app/installations/100/access_tokens' => GitHubFake::tokenResponse(),
        'https://api.github.com/repos/octo-org/shop/git/trees/main*' => Http::response(['truncated' => false, 'tree' => [
            ['path' => 'package.json', 'type' => 'blob'],
            ['path' => 'apps', 'type' => 'tree'],
            ['path' => 'apps/web/package.json', 'type' => 'blob'],
            ['path' => 'apps/api/composer.json', 'type' => 'blob'],
            ['path' => 'apps/api/.env.example', 'type' => 'blob'],
            ['path' => 'apps/docs/package.json', 'type' => 'blob'],
            ['path' => 'packages/ui/package.json', 'type' => 'blob'],
        ]]),
        'https://api.github.com/repos/octo-org/shop/git/trees/gone*' => Http::response(['message' => 'Not Found'], 404),
        'https://api.github.com/repos/octo-org/shop/contents/apps/api/.env.example*' => Http::response("APP_KEY=\nDB_CONNECTION=pgsql\nDB_PASSWORD=secret-example\nREDIS_HOST=127.0.0.1\n"),
        'https://api.github.com/repos/octo-org/shop/commits/main' => Http::response(['sha' => str_repeat('a', 40), 'commit' => ['message' => 'Ship it']]),
    ]);
});

test('the import page is for people who can create projects', function (): void {
    $this->actingAs($this->viewer)->get(route('projects.import'))->assertForbidden();

    $this->actingAs($this->developer)->get(route('projects.import'))
        ->assertInertia(fn ($page) => $page
            ->component('projects/new')
            ->where('githubConnected', true)
            ->where('buildServerOnline', false)
            ->has('engines', count(DatabaseEngine::cases())));
});

test('inspecting finds the monorepo apps and the databases their .env.example asks for', function (): void {
    $url = fn (string $branch = 'main', ?string $repository = null): string => route('projects.import.inspect', ['repository' => $repository ?? $this->repository->public_id, 'branch' => $branch]);

    $this->actingAs($this->viewer)->getJson($url())->assertForbidden();

    $response = $this->actingAs($this->developer)->getJson($url())->assertOk()
        ->assertJsonPath('complete', true)
        ->assertJsonPath('apps.0.rootDirectory', 'apps/api')
        ->assertJsonPath('apps.0.runtime', 'php')
        ->assertJsonPath('apps.0.envKeys', ['APP_KEY', 'DB_CONNECTION', 'DB_PASSWORD', 'REDIS_HOST'])
        ->assertJsonPath('apps.1.rootDirectory', 'apps/docs')
        ->assertJsonPath('apps.1.selected', false)
        ->assertJsonPath('apps.2.rootDirectory', 'apps/web')
        ->assertJsonPath('databases.0.engine', 'postgres')
        ->assertJsonPath('databases.0.apps', ['apps/api'])
        ->assertJsonPath('databases.1.engine', 'redis');

    // Values never leave the server.
    expect($response->getContent())->not->toContain('secret-example');

    $this->actingAs($this->developer)->getJson($url('gone'))->assertUnprocessable();
    $this->actingAs($this->developer)->getJson($url('bad..branch'))->assertUnprocessable();

    $foreign = GitHubFake::repository(GitHubFake::installation(GitHubFake::app(Team::factory()->create(), 4343), 101), 777, 'evil/repo');
    $this->actingAs($this->developer)->getJson($url('main', $foreign->public_id))->assertNotFound();
});

test('plan previews work before the project exists', function (): void {
    $url = route('projects.import.plan-preview', ['repository' => $this->repository->public_id, 'branch' => 'main', 'rootDirectory' => 'apps/web']);

    $this->actingAs($this->viewer)->getJson($url)->assertForbidden();
    $this->actingAs($this->developer)->getJson($url)->assertOk()->assertJson(['status' => 'unavailable']);

    Projects::server($this->team);
    $this->actingAs($this->developer)->getJson($url)->assertOk()->assertJson(['status' => 'pending']);

    $task = DaemonTask::query()->sole();
    expect($task->spec->repo->sha)->toBe(str_repeat('a', 40))
        ->and($task->spec->rootDir ?? null)->toBe('apps/web');

    // Ready: the plan's worker processes and the databases its code references.
    $task->forceFill(['status' => DaemonTaskStatus::Succeeded, 'result' => ['plan' => ['durationMs' => 1200, 'summary' => [
        'builder' => 'railpack', 'builderReason' => 'railpack', 'framework' => 'express', 'port' => 3000,
        'processes' => [['name' => 'worker', 'args' => ['node', 'worker.js']]],
        'envReferences' => ['DATABASE_URL', 'REDIS_URL', 'STRIPE_KEY'],
    ]]]])->save();
    $this->actingAs($this->developer)->getJson($url)->assertOk()
        ->assertJsonPath('status', 'ready')
        ->assertJsonPath('suggestions.processes', [['name' => 'worker', 'command' => ['node', 'worker.js']]])
        ->assertJsonPath('suggestions.databases.0', ['engine' => 'postgres', 'reason' => 'DATABASE_URL in the code', 'apps' => ['apps/web'], 'fallback' => false])
        ->assertJsonPath('suggestions.databases.1.engine', 'redis');

    // Laravel's config references every driver: no database guesses from
    // code, only Postgres in place of its SQLite default (when the app has
    // no database of that kind yet, OD22).
    $task->forceFill(['result' => ['plan' => ['durationMs' => 1200, 'summary' => [
        'builder' => 'railpack', 'builderReason' => 'preset', 'framework' => 'laravel',
        'processes' => [['name' => 'queue', 'args' => ['php', 'artisan', 'queue:work', '--tries=3']], ['name' => 'scheduler', 'args' => ['php', 'artisan', 'schedule:work']]],
        'envReferences' => ['DB_HOST', 'DB_DATABASE', 'REDIS_HOST'],
    ]]]])->save();
    $this->actingAs($this->developer)->getJson($url)->assertOk()
        ->assertJsonPath('suggestions.processes.1.name', 'scheduler')
        ->assertJsonPath('suggestions.databases', [['engine' => 'postgres', 'reason' => 'Laravel uses SQLite by default, and its file would be reset on every deploy', 'apps' => ['apps/web'], 'fallback' => true]]);
});

test('importing creates the suggested processes the user kept as workers of their app', function (): void {
    Queue::fake();
    Projects::server($this->team);
    $app = ['name' => 'api', 'rootDirectory' => 'apps/api', 'port' => 8000, 'framework' => 'Laravel'];

    $this->actingAs($this->developer)->post(route('projects.import.store'), [
        'name' => 'Shop', 'repository' => $this->repository->public_id, 'branch' => 'main',
        'apps' => [[...$app, 'processes' => [['name' => 'queue', 'command' => 'php artisan queue:work']]]],
    ])->assertSessionHasErrors('apps.0.processes.0.command');

    $this->actingAs($this->developer)->post(route('projects.import.store'), [
        'name' => 'Shop', 'repository' => $this->repository->public_id, 'branch' => 'main',
        'apps' => [[...$app, 'processes' => [['name' => 'queue', 'command' => ['php', 'artisan', 'queue:work', '--tries=3']], ['name' => 'scheduler', 'command' => ['php', 'artisan', 'schedule:work']]]]],
    ])->assertRedirect();

    $project = Project::query()->sole();
    $api = Service::query()->where('project_id', $project->id)->where('name', 'api')->sole();
    $queue = Service::query()->where('project_id', $project->id)->where('name', 'queue')->sole();

    expect(Service::query()->where('project_id', $project->id)->pluck('kind', 'name')->map->value->all())->toEqual(['api' => 'app', 'queue' => 'worker', 'scheduler' => 'worker'])
        ->and($queue->parent_service_id)->toBe($api->id)
        ->and(AuditEvent::query()->where('action', 'project.imported')->sole()->meta)->toMatchArray(['apps' => 1, 'processes' => 2]);
});

test('a project can be created before variables are configured and deployed', function (): void {
    Queue::fake();
    $this->actingAs($this->developer)->post(route('projects.import.store'), [
        'name' => 'Shop', 'repository' => $this->repository->public_id, 'branch' => 'main',
        'apps' => [['name' => 'web', 'port' => 3000]], 'deploy' => false,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $project = Project::query()->sole();
    expect($project->services()->count())->toBe(1)
        ->and(Deployment::query()->count())->toBe(0)
        ->and($project->production()->sole()->last_applied_revision_id)->toBeNull();
});

test('importing creates the project, services and connections, then deploys right away', function (): void {
    Queue::fake();
    Projects::server($this->team);
    $payload = [
        'name' => 'Shop',
        'repository' => $this->repository->public_id,
        'branch' => 'main',
        'apps' => [
            ['name' => 'api', 'rootDirectory' => 'apps/api', 'port' => 8000, 'framework' => 'Laravel'],
            ['name' => 'web', 'rootDirectory' => 'apps/web', 'port' => 3000, 'framework' => 'Next.js'],
        ],
        'databases' => [
            ['engine' => 'postgres', 'name' => 'postgres', 'connectTo' => ['apps/api']],
            ['engine' => 'redis', 'name' => 'redis', 'connectTo' => ['apps/api', 'apps/web']],
        ],
    ];

    $this->actingAs($this->viewer)->post(route('projects.import.store'), $payload)->assertForbidden();
    $this->actingAs($this->developer)->post(route('projects.import.store'), [...$payload, 'apps' => [$payload['apps'][0], $payload['apps'][0]]])
        ->assertSessionHasErrors('apps');
    expect(Project::query()->count())->toBe(0);

    $response = $this->actingAs($this->developer)->post(route('projects.import.store'), $payload);

    $project = Project::query()->sole();
    $production = $project->production()->sole();
    $response->assertRedirect(route('projects.canvas', [$project, $production]));

    $services = Service::query()->where('project_id', $project->id)->pluck('kind', 'name')->map->value->all();
    $api = Service::query()->where('project_id', $project->id)->where('name', 'api')->sole();

    expect($services)->toEqual(['api' => 'app', 'web' => 'app', 'postgres' => 'database', 'redis' => 'database'])
        ->and($api->source->toArray()['rootDirectory'] ?? null)->toBe('apps/api')
        ->and($production->triggers->branch)->toBe('main')
        ->and(Connection::query()->where('project_id', $project->id)->count())->toBe(3)
        ->and(Connection::query()->where('from_service_id', $api->id)->pluck('style')->unique()->all())->toEqual([ConnectionStyle::Laravel])
        // The first deploy is not staged: a revision and deployments exist.
        ->and($production->refresh()->last_applied_revision_id)->not->toBeNull()
        ->and(Deployment::query()->where('environment_id', $production->id)->count())->toBe(4)
        ->and(AuditEvent::query()->where('action', 'project.imported')->sole()->meta)->toMatchArray(['repository' => 'octo-org/shop', 'apps' => 2]);
});

test('a database connects to an app in the repository root (sent as an empty folder)', function (): void {
    Queue::fake();
    Projects::server($this->team);

    // The exact shape the New project page sends: the root app has no folder,
    // and the empty string reaches the action as null (ConvertEmptyStringsToNull).
    $this->actingAs($this->developer)->post(route('projects.import.store'), [
        'name' => 'laravel-demo', 'repository' => $this->repository->public_id, 'branch' => 'main', 'deploy' => true,
        'apps' => [['name' => 'laravel-demo', 'rootDirectory' => null, 'port' => null, 'framework' => null, 'processes' => []]],
        'databases' => [['engine' => 'postgres', 'name' => 'postgres', 'connectTo' => ['']]],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $project = Project::query()->sole();
    $app = Service::query()->where('project_id', $project->id)->where('name', 'laravel-demo')->sole();

    expect(Connection::query()->where('project_id', $project->id)->where('from_service_id', $app->id)->count())->toBe(1);
});

test('.env.example values filled in on import become variables of the app, secret by choice, never flashed', function (): void {
    Queue::fake();
    $payload = [
        'name' => 'Shop', 'repository' => $this->repository->public_id, 'branch' => 'main', 'deploy' => false,
        'apps' => [['name' => 'web', 'port' => 3000, 'variables' => [
            ['key' => 'APP_NAME', 'value' => 'Shop', 'secret' => false],
            ['key' => 'STRIPE_SECRET_KEY', 'value' => 'sk_test_123', 'secret' => true],
            // Browser-inlined keys are never secret, whatever the switch said.
            ['key' => 'NEXT_PUBLIC_STRIPE_KEY', 'value' => 'pk_test_123', 'secret' => true],
            // Empty inputs stay unset.
            ['key' => 'MAIL_HOST', 'value' => '', 'secret' => false],
        ]]],
    ];

    $this->actingAs($this->developer)->post(route('projects.import.store'), [...$payload, 'apps' => [[...$payload['apps'][0], 'variables' => [['key' => 'not a name', 'value' => 'leak-me', 'secret' => true]]]]])
        ->assertSessionHasErrors('apps.0.variables.0.key');
    expect(json_encode(session()->getOldInput()))->not->toContain('leak-me')
        ->and(Project::query()->count())->toBe(0);

    $this->actingAs($this->developer)->post(route('projects.import.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();

    $web = Service::query()->where('name', 'web')->sole();
    $variables = Variable::query()->where('service_id', $web->id)->orderBy('key')->get()->keyBy('key');
    $store = resolve(VariableStore::class);

    expect($variables->keys()->all())->toBe(['APP_NAME', 'NEXT_PUBLIC_STRIPE_KEY', 'STRIPE_SECRET_KEY'])
        ->and($variables['APP_NAME']->type)->toBe(VariableType::Config)
        ->and($variables['STRIPE_SECRET_KEY']->type)->toBe(VariableType::Secret)
        ->and($variables['NEXT_PUBLIC_STRIPE_KEY']->type)->toBe(VariableType::Config)
        ->and($store->plaintext($web->project, $variables['STRIPE_SECRET_KEY']))->toBe('sk_test_123');
});

test('outside services the .env.example names become nodes the app references (D162)', function (): void {
    Queue::fake();
    Http::fake(['api.stripe.com/*' => Http::response(['object' => 'balance'], 200)]);
    $live = 'sk_live_51ImportedKeyNeverShown0000000000';

    $this->actingAs($this->developer)->post(route('projects.import.store'), [
        'name' => 'Shop', 'repository' => $this->repository->public_id, 'branch' => 'main', 'deploy' => false,
        'apps' => [['name' => 'web', 'port' => 3000, 'externals' => ['stripe', 'sentry'], 'variables' => [
            ['key' => 'STRIPE_SECRET_KEY', 'value' => $live, 'secret' => true],
            ['key' => 'APP_NAME', 'value' => 'Shop', 'secret' => false],
        ]]],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $web = Service::query()->where('name', 'web')->sole();
    $stripe = Service::query()->where('kind', ServiceKind::External->value)->where('slug', 'stripe')->sole();
    $sentry = Service::query()->where('kind', ServiceKind::External->value)->where('slug', 'sentry')->sole();
    $store = resolve(VariableStore::class);
    $own = Variable::query()->where('service_id', $web->id)->whereNull('connection_id')->get()->keyBy('key');
    $nodeKey = Variable::query()->where('service_id', $stripe->id)->where('key', 'STRIPE_SECRET_KEY')->sole();

    expect($store->plaintext($web->project, $own['STRIPE_SECRET_KEY']))->toBe('${{stripe.STRIPE_SECRET_KEY}}')
        ->and($store->plaintext($web->project, $nodeKey))->toBe($live)
        // Sentry had no value on the page: an empty node, connected all the same.
        ->and(Variable::query()->where('service_id', $sentry->id)->exists())->toBeFalse()
        ->and(Connection::query()->where('from_service_id', $web->id)->whereIn('to_service_id', [$stripe->id, $sentry->id])->count())->toBe(2);
});

test('the secret switch on import starts where VariableType suggests it', function (): void {
    /** @var list<array{key: string, secret: bool}> $vectors */
    $vectors = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/secret-key-vectors.json'), true, flags: JSON_THROW_ON_ERROR);

    foreach ($vectors as $vector) {
        expect(VariableType::suggestFor($vector['key']) === VariableType::Secret)->toBe($vector['secret'], $vector['key']);
    }
});

test('an app with nothing to add imports with the empty lists the import page sends', function (): void {
    Queue::fake();

    $this->actingAs($this->developer)->post(route('projects.import.store'), [
        'name' => 'Plain', 'repository' => $this->repository->public_id, 'branch' => 'main', 'deploy' => false,
        'apps' => [['name' => 'web', 'rootDirectory' => null, 'port' => 3000, 'framework' => null, 'externals' => [], 'variables' => [], 'processes' => []]],
        'databases' => [],
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect(Service::query()->where('name', 'web')->exists())->toBeTrue();
});

test('an import error names the field and the position of its app', function (): void {
    // The import page shows these beside its button, since no field does (FormErrors).
    $this->actingAs($this->developer)->post(route('projects.import.store'), [
        'name' => 'Shop', 'repository' => $this->repository->public_id, 'branch' => 'main', 'deploy' => false,
        'apps' => [
            ['name' => 'web', 'port' => 3000],
            ['name' => 'api', 'port' => 8000, 'externals' => array_fill(0, 13, 'stripe')],
        ],
    ])->assertSessionHasErrors(['apps.1.externals']);

    expect(Project::query()->exists())->toBeFalse();
});

test('commands, a cron job and its schedule are created with the app', function (): void {
    Queue::fake();
    $app = ['name' => 'web', 'port' => 3000, 'installCommand' => 'npm ci', 'buildCommand' => 'npm run build:web', 'startCommand' => ['node', 'server.js']];
    $schedule = ['cron' => '0 3 * * *', 'timeZone' => 'Europe/Berlin'];
    $payload = fn (array $process): array => [
        'name' => 'Shop', 'repository' => $this->repository->public_id, 'branch' => 'main', 'deploy' => false,
        'apps' => [[...$app, 'processes' => [$process]]],
    ];

    $this->actingAs($this->developer)->post(route('projects.import.store'), $payload(['name' => 'queue', 'command' => ['node', 'queue.js'], 'schedule' => $schedule]))
        ->assertSessionHasErrors('apps.0.processes.0.schedule');
    expect(Project::query()->exists())->toBeFalse();

    $this->actingAs($this->developer)->post(route('projects.import.store'), $payload(['name' => 'nightly', 'command' => ['node', 'nightly.js'], 'kind' => 'cron', 'schedule' => $schedule]))
        ->assertRedirect()->assertSessionHasNoErrors();

    $web = Service::query()->where('name', 'web')->sole()->instances()->sole();
    $nightly = Service::query()->where('name', 'nightly')->sole();

    expect($web->build->installCommand)->toBe('npm ci')
        ->and($web->build->buildCommand)->toBe('npm run build:web')
        ->and($web->deploy->startCommand)->toBe(['node', 'server.js'])
        ->and($web->deploy->port)->toBe(3000)
        ->and($nightly->kind)->toBe(ServiceKind::Cron)
        ->and($nightly->instances()->sole()->deploy->schedule?->cron)->toBe('0 3 * * *')
        ->and($nightly->instances()->sole()->deploy->schedule?->timeZone)->toBe('Europe/Berlin');
});

test('without deploys on push no push matches, and a manual deploy still builds the picked branch', function (): void {
    Queue::fake();

    $this->actingAs($this->developer)->post(route('projects.import.store'), [
        'name' => 'Shop', 'repository' => $this->repository->public_id, 'branch' => 'develop', 'deploy' => false, 'deployOnPush' => false,
        'apps' => [['name' => 'web', 'port' => 3000, 'processes' => [['name' => 'queue', 'command' => ['node', 'queue.js']]]]],
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect(Project::query()->sole()->production()->sole()->triggers->branch)->toBeNull();

    foreach (['web', 'queue'] as $name) {
        $instance = Service::query()->where('name', $name)->sole()->instances()->sole();
        $source = $instance->service->source;

        expect(DeployBranch::pushPattern($instance))->toBeNull()
            ->and($source)->toBeInstanceOf(GitSource::class)
            ->and(DeployBranch::for($instance, $source))->toBe('develop');
    }
});

test('previews are off unless asked for, and start with the default settings', function (): void {
    Queue::fake();
    $payload = ['repository' => $this->repository->public_id, 'branch' => 'main', 'deploy' => false, 'apps' => [['name' => 'web', 'port' => 3000]]];

    $this->actingAs($this->developer)->post(route('projects.import.store'), ['name' => 'Off', ...$payload])->assertSessionHasNoErrors();
    expect(PreviewSettings::forProject(Project::query()->where('name', 'Off')->sole())->refresh()->enabled)->toBeFalse();

    $this->actingAs($this->developer)->post(route('projects.import.store'), ['name' => 'On', ...$payload, 'previews' => true])->assertSessionHasNoErrors();
    $settings = PreviewSettings::forProject(Project::query()->where('name', 'On')->sole());

    expect($settings->enabled)->toBeTrue()
        ->and($settings->max_concurrent)->toBe(3)
        ->and($settings->protection)->toBeTrue()
        ->and($settings->allow_production_clone)->toBeFalse()
        ->and($settings->fork_policy)->toBe(ForkPolicy::Off);
});

test('a pasted key that a database connection also sets wins, and values can reference the new database', function (): void {
    Queue::fake();

    $this->actingAs($this->developer)->post(route('projects.import.store'), [
        'name' => 'Shop', 'repository' => $this->repository->public_id, 'branch' => 'main', 'deploy' => false,
        'apps' => [['name' => 'web', 'port' => 3000, 'variables' => [
            ['key' => 'DATABASE_URL', 'value' => 'postgres://shop:hunter22@db.example.com/shop', 'secret' => true],
            ['key' => 'REPORTS_URL', 'value' => '${{postgres.DATABASE_URL}}', 'secret' => false],
        ]]],
        'databases' => [['engine' => 'postgres', 'name' => 'postgres', 'connectTo' => [null]]],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $web = Service::query()->where('name', 'web')->sole();
    $rows = Variable::query()->where('service_id', $web->id)->where('key', 'DATABASE_URL')->get();

    // Both rows exist; docs/06 §3.1 resolves the app's own one.
    expect($rows)->toHaveCount(2)
        ->and($rows->whereNull('connection_id'))->toHaveCount(1);

    $project = $web->project;
    $spec = resolve(CurrentEnvironmentSpec::class)->get($project->production()->sole());
    $resolved = resolve(SpecVariableResolver::class)->resolve($project, $spec, $spec->services[$web->public_id])->all();
    expect($resolved['DATABASE_URL'])->toBe('postgres://shop:hunter22@db.example.com/shop');
});
