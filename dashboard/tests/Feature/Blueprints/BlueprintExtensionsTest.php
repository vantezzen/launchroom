<?php

declare(strict_types=1);

use App\Actions\Blueprints\CreateProjectFromBlueprint;
use App\Data\Audit\AuditActor;
use App\Data\Blueprints\BlueprintBuild;
use App\Data\Blueprints\BlueprintDatabase;
use App\Data\Blueprints\BlueprintDomain;
use App\Data\Blueprints\BlueprintOrigin;
use App\Data\Blueprints\BlueprintService;
use App\Data\Blueprints\BlueprintVariable;
use App\Data\Blueprints\ProjectBlueprint;
use App\Data\Services\CronRequest;
use App\Data\Services\ScheduleSettings;
use App\Enums\DatabaseEngine;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\ServiceKind;
use App\Enums\TeamRole;
use App\Models\Domain;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\Variable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\GitHubFake;
use Tests\Support\Projects;

/*
| Blueprint extensions for imports (D134, docs/17 §1): crons with a
| schedule, several domains per service, a repository per app,
| preview-targeted variables and where a service came from.
*/

beforeEach(function (): void {
    GitHubFake::setUp();
    Projects::useTestKek();
    Queue::fake();
    $this->team = Team::factory()->create();
    $this->owner = memberOf($this->team, TeamRole::Owner);
});

test('a blueprint creates crons, several domains, per-app repositories, preview variables and the origin', function (): void {
    $installation = GitHubFake::installation(GitHubFake::app($this->team));
    $shop = GitHubFake::repository($installation, 555, 'octo-org/shop');
    $blog = GitHubFake::repository($installation, 556, 'octo-org/blog');

    $blueprint = new ProjectBlueprint('Imported shop', [
        new BlueprintService(key: 'db', name: 'db', kind: ServiceKind::Database, database: new BlueprintDatabase(DatabaseEngine::Postgres, '17')),
        new BlueprintService(
            key: 'web',
            name: 'web',
            kind: ServiceKind::App,
            build: new BlueprintBuild(repository: $shop->public_id, branch: 'main', builder: 'static', buildCommand: 'npm run build'),
            port: 3000,
            public: true,
            variables: [
                new BlueprintVariable('DATABASE_URL', '${{db.DATABASE_URL}}'),
                new BlueprintVariable('API_BASE', 'https://api.example.com'),
                new BlueprintVariable('API_BASE', 'https://staging-api.example.com', previews: true),
            ],
            releaseCommand: ['npm', 'run', 'migrate'],
            domains: [new BlueprintDomain('shop.example.com', www: true), new BlueprintDomain('old-shop.example.com', redirectTo: 'shop.example.com')],
            origin: new BlueprintOrigin(ImportSourceKind::Dokploy, 'prj-shop', 'app-web', 'https://dokploy.example.com'),
        ),
        new BlueprintService(key: 'blog', name: 'blog', kind: ServiceKind::App, build: new BlueprintBuild(context: 'site', repository: $blog->public_id, branch: 'trunk'), port: 4000),
        new BlueprintService(key: 'nightly', name: 'nightly', kind: ServiceKind::Cron, parent: 'web', startCommand: ['node', 'nightly.js'], schedule: new ScheduleSettings('30 3 * * *', 'Europe/Berlin', 600)),
        // A request-path cron (D139): no command, a path on its app.
        new BlueprintService(key: 'cleanup', name: 'cleanup', kind: ServiceKind::Cron, parent: 'web', schedule: new ScheduleSettings('0 * * * *', request: new CronRequest('/api/cron/cleanup'))),
    ]);

    $project = resolve(CreateProjectFromBlueprint::class)->handle($this->team, 'Imported shop', $blueprint, null, null, ['source' => 'import', 'platform' => 'dokploy'], $this->owner, AuditActor::user($this->owner));
    $services = Service::query()->where('project_id', $project->id)->get()->keyBy('slug');
    $instance = static fn (string $slug): ServiceInstance => ServiceInstance::query()->where('service_id', $services[$slug]->id)->sole();

    expect($services['nightly']->kind)->toBe(ServiceKind::Cron)
        ->and($services['nightly']->parent_service_id)->toBe($services['web']->id)
        ->and($instance('nightly')->deploy->schedule?->cron)->toBe('30 3 * * *')
        ->and($instance('nightly')->deploy->schedule?->timeZone)->toBe('Europe/Berlin')
        ->and($instance('nightly')->deploy->schedule?->timeoutSeconds)->toBe(600)
        ->and($instance('cleanup')->deploy->schedule?->request?->label())->toBe('GET /api/cron/cleanup')
        ->and($instance('cleanup')->deploy->startCommand)->toBeNull()
        ->and($instance('web')->deploy->releaseCommand)->toBe(['npm', 'run', 'migrate'])
        ->and($instance('web')->build->builder)->toBe('static')
        ->and($instance('web')->build->buildCommand)->toBe('npm run build')
        ->and($services['web']->source->fullName ?? null)->toBe('octo-org/shop')
        ->and($services['blog']->source->fullName ?? null)->toBe('octo-org/blog')
        ->and($services['blog']->source->rootDirectory ?? null)->toBe('site')
        ->and($services['web']->imported_from?->ref)->toBe('app-web')
        ->and($services['web']->imported_from?->source)->toBe(ImportSourceKind::Dokploy)
        ->and($services['db']->imported_from)->toBeNull();

    $domains = Domain::query()->where('service_instance_id', $instance('web')->id)->where('kind', 'custom')->orderBy('hostname')->get();
    expect($domains->map(fn (Domain $d): string => $d->hostname.'>'.($d->redirect_to ?? ''))->all())->toBe([
        'old-shop.example.com>shop.example.com', 'shop.example.com>', 'www.shop.example.com>shop.example.com',
    ]);

    $apiBase = Variable::query()->where('service_id', $services['web']->id)->where('key', 'API_BASE')->with('targets')->get();
    expect($apiBase)->toHaveCount(2)
        ->and($apiBase->map(fn (Variable $v): bool => $v->targets->sole()->all_previews)->sort()->values()->all())->toBe([false, true]);
});

test('a blueprint creates a cron of an image service that runs the same image (D152)', function (): void {
    $blueprint = new ProjectBlueprint('Wiki', [
        new BlueprintService(key: 'wiki', name: 'wiki', kind: ServiceKind::Image, image: 'ghcr.io/acme/wiki:2.4', port: 3000, public: true),
        new BlueprintService(key: 'cleanup', name: 'cleanup', kind: ServiceKind::Cron, parent: 'wiki', startCommand: ['node', 'jobs/cleanup.js'], schedule: new ScheduleSettings('*/15 * * * *')),
    ]);

    $project = resolve(CreateProjectFromBlueprint::class)->handle($this->team, 'Wiki', $blueprint, null, null, ['source' => 'template'], $this->owner, AuditActor::user($this->owner));
    $services = Service::query()->where('project_id', $project->id)->get()->keyBy('slug');
    $cron = ServiceInstance::query()->where('service_id', $services['cleanup']->id)->sole();

    expect($services['cleanup']->kind)->toBe(ServiceKind::Cron)
        ->and($services['cleanup']->parent_service_id)->toBe($services['wiki']->id)
        ->and($services['cleanup']->source->reference ?? null)->toBe('ghcr.io/acme/wiki:2.4')
        ->and($cron->deploy->startCommand)->toBe(['node', 'jobs/cleanup.js'])
        ->and($cron->deploy->schedule?->cron)->toBe('*/15 * * * *');
});
