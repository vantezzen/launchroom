<?php

declare(strict_types=1);

use App\Data\Blueprints\BlueprintNote;
use App\Data\Blueprints\BlueprintService;
use App\Data\Blueprints\BlueprintVariable;
use App\Data\Imports\DataAccess;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\ImportPlan;
use App\Data\Imports\ImportServerData;
use App\Data\Imports\InferredLink;
use App\Data\Imports\NeedsYouAnswer;
use App\Data\Imports\PlannedDataItem;
use App\Data\Imports\PlannedDomainItem;
use App\Data\Imports\PlannedProject;
use App\Data\Imports\SourceBackupFile;
use App\Data\Imports\SourceBackupStorage;
use App\Data\Imports\SourceCompose;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceImage;
use App\Data\Imports\SourceSchedule;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceVariableReference;
use App\Data\Imports\SourceVolume;
use App\Data\Services\CronRequest;
use App\Data\Services\CronRequestHeader;
use App\Enums\BlueprintNoteKind;
use App\Enums\DatabaseEngine;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\LinkKind;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Imports\NeedsYouType;
use App\Enums\Imports\NeedsYouWait;
use App\Enums\Imports\PlannedServiceStatus;
use App\Enums\Imports\ReferencePart;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\SourceVolumeKind;
use App\Enums\ServiceKind;
use App\Support\Blueprints\BlueprintValidator;
use App\Support\Imports\ImportPlanner;
use App\Support\Imports\PlanMaterializer;
use App\Support\Imports\PlannerContext;
use App\Support\Imports\PlanResult;
use Tests\Support\ImportInventories;

function ipPlan(ImportInventories $source, array $projects, ?ImportChoices $choices = null, ?PlannerContext $context = null, ImportSourceKind $kind = ImportSourceKind::Dokploy, array $sourceHosts = []): PlanResult
{
    return ImportPlanner::plan(ImportInventories::inventory($kind, $projects, $sourceHosts), $source->values, $choices ?? new ImportChoices, $context ?? ImportInventories::context());
}

function ipService(PlannedProject $project, string $key): BlueprintService
{
    return $project->blueprint->service($key) ?? throw new RuntimeException("No service {$key} in ".implode(', ', array_map(fn (BlueprintService $s): string => $s->key, $project->blueprint->services)));
}

/** @return array<string, string> key => value, with kept values put back */
function ipVariables(PlanResult $result, PlannedProject $project, string $key): array
{
    $values = [];

    foreach (PlanMaterializer::blueprint($project, $result->values)->service($key)?->variables ?? [] as $variable) {
        $values[$variable->key] = $variable->value;
    }

    return $values;
}

/**
 * Dokploy: shop, blog and admin all use one central Postgres (postgres-main
 * in the Infra project, logical database `app`) on the shared network.
 */
function ipDokployCentral(ImportInventories $source): array
{
    $url = 'postgresql://postgres:source-db-password@postgres-main-x1y2z3:5432/app';

    return [
        ImportInventories::project('prj-infra', 'Infra', databases: [
            $source->postgres('db-main', 'postgres-main', ['postgres-main-x1y2z3'], url: 'postgresql://postgres:source-db-password@203.0.113.7:5433/app', sizeBytes: 2_000_000_000),
        ]),
        ImportInventories::project('prj-shop', 'Shop', services: [
            $source->app('app-shop-web', 'web', $source->variables(['DATABASE_URL' => $url, 'APP_KEY' => 'base64:shop-key']), overrides: ['domains' => [new SourceDomain('shop.example.com'), new SourceDomain('shop-web-1.traefik.me', generated: true)]]),
            $source->app('app-shop-worker', 'worker', $source->variables(['DATABASE_URL' => $url]), overrides: ['kind' => SourceServiceKind::Worker, 'start' => 'node worker.js', 'port' => null]),
        ], otherEnvironments: ['staging']),
        ImportInventories::project('prj-blog', 'Blog', services: [
            $source->app('app-blog', 'blog', $source->variables([
                'DB_HOST' => 'postgres-main-x1y2z3', 'DB_PORT' => '5432', 'DB_USERNAME' => 'postgres', 'DB_PASSWORD' => 'source-db-password', 'DB_DATABASE' => 'app',
            ]), repository: 'octo/blog'),
        ]),
        ImportInventories::project('prj-admin', 'Admin', services: [
            $source->app('app-admin', 'admin', $source->variables(['DATABASE_URL' => 'postgres://postgres:source-db-password@postgres-main-x1y2z3:5432/app?sslmode=disable&application_name=admin']), repository: 'octo/admin'),
        ]),
    ];
}

test('a central database used by three source projects makes them one project, named after the largest', function (): void {
    $source = new ImportInventories;
    $result = ipPlan($source, ipDokployCentral($source));
    $plan = $result->plan;

    expect($plan->projects)->toHaveCount(1);
    $project = $plan->projects[0];

    expect($project->name)->toBe('Shop')
        ->and($project->key)->toBe('prj-shop')
        ->and($project->sourceProjects)->toBe(['prj-shop', 'prj-infra', 'prj-blog', 'prj-admin'])
        ->and($project->joinedBecause)->toBe('Shop, Infra, Blog and Admin become one project because they share postgres-main. launchroom has no connections between projects.')
        ->and(array_map(fn (BlueprintService $s): string => $s->kind->value.':'.$s->key, $project->blueprint->services))->toBe([
            'database:postgres-main', 'app:web', 'worker:worker', 'app:blog', 'app:admin',
        ])
        ->and(ipService($project, 'worker')->parent)->toBe('web')
        ->and(ipService($project, 'worker')->startCommand)->toBe(['node', 'worker.js'])
        ->and(ipService($project, 'web')->connections[0]->to)->toBe('postgres-main')
        ->and(ipService($project, 'web')->origin?->ref)->toBe('app-shop-web')
        ->and(ipService($project, 'web')->origin?->project)->toBe('prj-shop')
        ->and(BlueprintValidator::errors($project->blueprint))->toBe([]);

    // Variables become references to the managed database; the rest keep their values by ref.
    expect(ipVariables($result, $project, 'web'))->toBe(['DATABASE_URL' => '${{postgres-main.DATABASE_URL}}', 'APP_KEY' => 'base64:shop-key'])
        ->and(ipVariables($result, $project, 'blog'))->toBe([
            'DB_HOST' => '${{postgres-main.PGHOST}}', 'DB_PORT' => '${{postgres-main.PGPORT}}', 'DB_USERNAME' => '${{postgres-main.PGUSER}}',
            'DB_PASSWORD' => '${{postgres-main.PGPASSWORD}}', 'DB_DATABASE' => '${{postgres-main.PGDATABASE}}',
        ])
        ->and(ipVariables($result, $project, 'admin'))->toBe([
            'DATABASE_URL' => 'postgres://${{postgres-main.PGUSER}}:${{postgres-main.PGPASSWORD}}@${{postgres-main.PGHOST}}:${{postgres-main.PGPORT}}/${{postgres-main.PGDATABASE}}?application_name=admin',
        ]);

    expect(array_map(fn (InferredLink $link): string => "{$link->from}>{$link->to}:{$link->kind->value}", $plan->links))->toBe([
        'app-shop-web>db-main:hostname', 'app-shop-worker>db-main:hostname', 'app-blog>db-main:hostname', 'app-admin>db-main:hostname',
    ]);

    // One logical database: copied into the service's default database from the reachable URL.
    expect($plan->data)->toHaveCount(1)
        ->and($plan->data[0]->key)->toBe('data:db-main:app')
        ->and($plan->data[0]->path)->toBe(DataPath::Url)
        ->and($plan->data[0]->targetDatabase)->toBeNull()
        ->and($plan->data[0]->dumpEngine)->toBe('postgres')
        ->and($plan->data[0]->expectedBytes)->toBe(2_000_000_000)
        ->and($plan->data[0]->question)->toBeNull();

    // The platform's own address is dropped, the custom domain moves with a domain item.
    expect(ipService($project, 'web')->domains[0]->hostname)->toBe('shop.example.com')
        ->and(array_map(fn (PlannedDomainItem $item): string => $item->hostname, $plan->domains))->toBe(['shop.example.com'])
        ->and(collect($project->notes)->pluck('message')->all())->toContain('staging of Shop has nothing that is imported to production, so it isn’t created.')
        ->and($plan->canStart())->toBeTrue()
        ->and($project->fit->fits)->toBeTrue()
        ->and($project->fit->serverName)->toBe('fra-1');
});

test('two logical databases on one server become one database service with a named database each', function (): void {
    $source = new ImportInventories;
    $projects = [
        ImportInventories::project('prj-a', 'Alpha', services: [
            $source->app('app-a', 'alpha', $source->variables(['DATABASE_URL' => 'postgresql://postgres:source-db-password@pg-central:5432/app1'])),
        ], databases: [
            $source->postgres('db-central', 'pg-central', ['pg-central'], databases: ['app1', 'app2'], url: 'postgresql://postgres:source-db-password@198.51.100.4:5432/app1', extraUsers: ['reporting']),
        ]),
        ImportInventories::project('prj-b', 'Beta', services: [
            $source->app('app-b', 'beta', $source->variables(['DATABASE_URL' => 'postgresql://postgres:source-db-password@pg-central:5432/app2']), repository: 'octo/blog'),
        ]),
    ];
    $result = ipPlan($source, $projects);
    $project = $result->plan->projects[0];

    expect($result->plan->projects)->toHaveCount(1)
        ->and(array_map(fn (PlannedDataItem $item): array => [$item->key, $item->sourceDatabase, $item->targetDatabase], $result->plan->data))->toBe([
            ['data:db-central:app1', 'app1', 'app1'],
            ['data:db-central:app2', 'app2', 'app2'],
        ])
        ->and(ipVariables($result, $project, 'alpha')['DATABASE_URL'])->toBe('postgresql://${{pg-central.PGUSER}}:${{pg-central.PGPASSWORD}}@${{pg-central.PGHOST}}:${{pg-central.PGPORT}}/app1')
        ->and(ipVariables($result, $project, 'beta')['DATABASE_URL'])->toBe('postgresql://${{pg-central.PGUSER}}:${{pg-central.PGPASSWORD}}@${{pg-central.PGHOST}}:${{pg-central.PGPORT}}/app2')
        // The plan only says which value is used, never the value itself.
        ->and(ipService($project, 'beta')->variables[0]->value)->toBe('postgresql://${{pg-central.PGUSER}}:${{pg-central.PGPASSWORD}}@${{pg-central.PGHOST}}:${{pg-central.PGPORT}}/app2')
        ->and($result->values->reveal($result->plan->data[0]->urlRef))->toBe('postgresql://postgres:source-db-password@198.51.100.4:5432/app1')
        ->and($result->values->reveal($result->plan->data[1]->urlRef))->toBe('postgresql://postgres:source-db-password@198.51.100.4:5432/app2')
        ->and(collect(ipService($project, 'pg-central')->notes)->pluck('message')->all())->toContain('Extra logins aren’t recreated (postgres, reporting): one launchroom user owns every imported database.');
});

test('Railway reference variables become launchroom references; a sealed value asks for its value', function (): void {
    $source = new ImportInventories;
    $pg = $source->postgres('svc-pg', 'Postgres', ['postgres.railway.internal', 'roundhouse.proxy.rlwy.net:41234'], databases: ['railway'], url: 'postgresql://postgres:source-db-password@roundhouse.proxy.rlwy.net:41234/railway', image: 'ghcr.io/railwayapp-templates/postgres-ssl:17');
    $web = $source->app('svc-web', 'web', [
        $source->reference('DATABASE_URL', '${{Postgres.DATABASE_URL}}', 'postgresql://postgres:source-db-password@postgres.railway.internal:5432/railway', [
            new SourceVariableReference('${{Postgres.DATABASE_URL}}', ReferencePart::Url, 'DATABASE_URL', 'svc-pg'),
        ]),
        $source->reference('API_URL', 'http://${{api.RAILWAY_PRIVATE_DOMAIN}}:8080', 'http://api.railway.internal:8080', [
            new SourceVariableReference('${{api.RAILWAY_PRIVATE_DOMAIN}}', ReferencePart::PrivateHost, 'RAILWAY_PRIVATE_DOMAIN', 'svc-api'),
        ]),
        $source->reference('SITE_NAME', '${{shared.SITE_NAME}}', 'Acme', [
            new SourceVariableReference('${{shared.SITE_NAME}}', ReferencePart::Value, 'SITE_NAME', shared: true),
        ]),
        ...$source->variables(['STRIPE_SECRET_KEY' => null], secret: true),
    ], overrides: ['domains' => [new SourceDomain('web-production-1.up.railway.app', generated: true)], 'hostnames' => ['web.railway.internal']]);
    $api = $source->app('svc-api', 'api', $source->variables(['PORT' => '8080']), overrides: ['hostnames' => ['api.railway.internal'], 'git' => new SourceGit('github', 'octo/shop', 'main', 'api')]);
    $nightly = $source->app('svc-nightly', 'nightly', [], overrides: ['kind' => SourceServiceKind::Cron, 'schedule' => '@daily', 'start' => 'node scripts/nightly.js', 'port' => null]);
    $project = ImportInventories::project('rw-1', 'acme-app', [$web, $api, $nightly], [$pg], $source->variables(['SITE_NAME' => 'Acme']));

    $result = ipPlan($source, [$project], kind: ImportSourceKind::Railway, sourceHosts: ['.railway.internal', '.proxy.rlwy.net']);
    $planned = $result->plan->projects[0];

    expect(ipVariables($result, $planned, 'web'))->toBe([
        'DATABASE_URL' => '${{postgres.DATABASE_URL}}',
        'API_URL' => 'http://${{api.PRIVATE_HOST}}:8080',
        'SITE_NAME' => '${{shared.SITE_NAME}}',
        'STRIPE_SECRET_KEY' => '',
    ])
        ->and(ipService($planned, 'web')->variables[3]->secret)->toBeTrue()
        ->and(array_map(fn (BlueprintVariable $v): string => $v->key, $planned->blueprint->sharedVariables))->toBe(['SITE_NAME'])
        ->and(ipService($planned, 'nightly')->kind)->toBe(ServiceKind::Cron)
        ->and(ipService($planned, 'nightly')->parent)->toBe('web')
        ->and(ipService($planned, 'nightly')->schedule?->cron)->toBe('0 0 * * *')
        ->and(ipService($planned, 'api')->build?->context)->toBe('api')
        ->and(ipService($planned, 'web')->public)->toBeTrue()
        ->and(collect($result->plan->links)->firstWhere('to', 'svc-pg')?->kind)->toBe(LinkKind::Explicit);

    $question = $result->plan->question('value_unknown:svc-web:STRIPE_SECRET_KEY');
    expect($question?->wait)->toBe(NeedsYouWait::Deploy)
        ->and($question?->variable)->toBe('STRIPE_SECRET_KEY')
        ->and($question?->isSettled())->toBeFalse()
        ->and($result->plan->canStart())->toBeTrue();

    // The pasted value is sealed into the vault first; the answer carries its ref.
    $pasted = $source->values->seal('sk_live_pasted');
    $answered = ipPlan($source, [$project], new ImportChoices(answers: [new NeedsYouAnswer($question->id, NeedsYouChoice::ProvideValue, valueRef: $pasted)]), kind: ImportSourceKind::Railway);

    expect(ipVariables($answered, $answered->plan->projects[0], 'web')['STRIPE_SECRET_KEY'])->toBe('sk_live_pasted')
        ->and($answered->plan->question($question->id)?->isSettled())->toBeTrue()
        ->and(json_encode($answered->plan))->not->toContain('sk_live_pasted');
});

test('a Coolify compose stack joins the standalone database it reaches', function (): void {
    $source = new ImportInventories;
    $compose = <<<'YAML'
        services:
          app:
            image: ghcr.io/acme/app:1.4.0
            environment:
              DATABASE_URL: ${DATABASE_URL}
              SECRET_KEY: ${SECRET_KEY}
            ports:
              - "3000"
          cache:
            image: redis:7
        YAML;
    $stack = new SourceService(
        ref: 'svc-stack',
        name: 'stack',
        kind: SourceServiceKind::Compose,
        compose: new SourceCompose($source->values->seal($compose)),
        domains: [new SourceDomain('app.example.com', composeService: 'app')],
        variables: $source->variables(['DATABASE_URL' => 'postgres://postgres:source-db-password@q8w7e6r5:5432/app', 'SECRET_KEY' => 'coolify-generated-secret']),
    );
    $db = $source->postgres('q8w7e6r5', 'main-db', ['q8w7e6r5'], public: false, unlock: DataUnlock::CoolifyMakePublic);
    $result = ipPlan($source, [
        ImportInventories::project('cl-1', 'Production apps', [$stack]),
        ImportInventories::project('cl-2', 'Databases', databases: [$db]),
    ], kind: ImportSourceKind::Coolify);
    $project = $result->plan->projects[0];

    expect($result->plan->projects)->toHaveCount(1)
        ->and(array_map(fn (BlueprintService $s): string => $s->kind->value.':'.$s->key, $project->blueprint->services))->toBe(['database:main-db', 'image:stack', 'database:cache'])
        ->and(ipService($project, 'stack')->domains[0]->hostname)->toBe('app.example.com')
        ->and(ipService($project, 'stack')->origin?->ref)->toBe('svc-stack#app');

    $shared = [];

    foreach (PlanMaterializer::blueprint($project, $result->values)->sharedVariables as $variable) {
        $shared[$variable->key] = $variable->value;
    }

    // The source's `postgres://` scheme is kept, so the URL is rebuilt from the parts.
    expect($shared)->toBe(['DATABASE_URL' => 'postgres://${{main-db.PGUSER}}:${{main-db.PGPASSWORD}}@${{main-db.PGHOST}}:${{main-db.PGPORT}}/${{main-db.PGDATABASE}}', 'SECRET_KEY' => 'coolify-generated-secret'])
        ->and(json_encode($result->plan))->not->toContain('coolify-generated-secret');

    // Not reachable from outside yet: the copy waits for the user to open it at the source.
    $question = $result->plan->question('reach_database:q8w7e6r5');
    expect($question?->unlock)->toBe(DataUnlock::CoolifyMakePublic)
        ->and($question?->choices)->toContain(NeedsYouChoice::CheckAgain)
        ->and($question?->wait)->toBe(NeedsYouWait::Copy)
        ->and($result->plan->data[0]->path)->toBe(DataPath::Upload)
        ->and($result->plan->data[0]->question)->toBe($question?->id);

    $empty = ipPlan($source, [
        ImportInventories::project('cl-1', 'Production apps', [$stack]),
        ImportInventories::project('cl-2', 'Databases', databases: [$db]),
    ], new ImportChoices(answers: [new NeedsYouAnswer('reach_database:q8w7e6r5', NeedsYouChoice::StartEmpty)]), kind: ImportSourceKind::Coolify);

    expect($empty->plan->data[0]->path)->toBe(DataPath::Empty)
        ->and($empty->plan->data[0]->question)->toBeNull();
});

test('a value that still points at the source, or at something not imported, is a warning', function (): void {
    $source = new ImportInventories;
    $db = $source->postgres('db-old', 'legacy-db', ['legacy-db.railway.internal']);
    $web = $source->app('svc-web', 'web', $source->variables([
        'ANALYTICS_URL' => 'https://metrics.proxy.rlwy.net:4411/collect',
        'LEGACY_DATABASE_URL' => 'postgresql://postgres:source-db-password@legacy-db.railway.internal:5432/app',
    ]));
    $result = ipPlan($source, [ImportInventories::project('p', 'Web', [$web], [$db])], new ImportChoices(leaveOut: ['db-old']), kind: ImportSourceKind::Railway, sourceHosts: ['.railway.internal', '.proxy.rlwy.net']);
    $project = $result->plan->projects[0];

    expect(collect($project->notes)->where('kind', BlueprintNoteKind::Warning)->pluck('message')->all())->toBe([
        'ANALYTICS_URL of web still points at Railway (metrics.proxy.rlwy.net). Change it once that part is moved.',
        'LEGACY_DATABASE_URL of web points at legacy-db, which isn’t imported with it, so it keeps its old value.',
    ])
        ->and(ipVariables($result, $project, 'web')['LEGACY_DATABASE_URL'])->toBe('postgresql://postgres:source-db-password@legacy-db.railway.internal:5432/app')
        ->and(collect($result->plan->services)->firstWhere('ref', 'db-old')?->status)->toBe(PlannedServiceStatus::LeftOut);
});

test('an app using an IP with the database’s login is linked by its credentials', function (): void {
    $source = new ImportInventories;
    $db = $source->postgres('db-1', 'pg', ['pg-abc'], user: 'shop', password: 'p4ss');
    $app = $source->app('app-1', 'web', $source->variables(['DATABASE_URL' => 'postgresql://shop:p4ss@10.0.1.12:5432/app']));
    $result = ipPlan($source, [ImportInventories::project('a', 'A', [$app]), ImportInventories::project('b', 'B', databases: [$db])]);

    expect($result->plan->projects)->toHaveCount(1)
        ->and($result->plan->links[0]->kind)->toBe(LinkKind::Credentials)
        ->and(ipVariables($result, $result->plan->projects[0], 'web')['DATABASE_URL'])->toBe('${{pg.DATABASE_URL}}');
});

test('choosing projects pulls in the databases their apps use, and nothing else', function (): void {
    $source = new ImportInventories;
    $result = ipPlan($source, ipDokployCentral($source), new ImportChoices(everything: false, projects: ['prj-blog']));
    $project = $result->plan->projects[0];

    expect($result->plan->projects)->toHaveCount(1)
        ->and($project->name)->toBe('Blog')
        ->and(array_map(fn (BlueprintService $s): string => $s->key, $project->blueprint->services))->toBe(['postgres-main', 'blog'])
        ->and(collect($project->notes)->pluck('message')->all())->toContain('postgres-main comes along because blog uses it.')
        ->and(collect($result->plan->services)->firstWhere('ref', 'app-shop-web')?->status)->toBe(PlannedServiceStatus::LeftOut);
});

test('an earlier import is left out unless imported again', function (): void {
    $source = new ImportInventories;
    $projects = [ImportInventories::project('p', 'Shop', [$source->app('app-1', 'web')])];
    $context = ImportInventories::context(overrides: ['imported' => ['app-1']]);

    expect(ipPlan($source, $projects, context: $context)->plan->projects)->toBe([])
        ->and(ipPlan($source, $projects, context: $context)->plan->services[0]->status)->toBe(PlannedServiceStatus::AlreadyImported)
        ->and(ipPlan($source, $projects, new ImportChoices(importAgain: ['p']), $context)->plan->projects)->toHaveCount(1);
});

test('a taken project name uses the next free one until the user renames it', function (): void {
    $source = new ImportInventories;
    $projects = [ImportInventories::project('p', 'Shop', [$source->app('app-1', 'web')])];
    $context = ImportInventories::context(overrides: ['projectNames' => ['shop', 'Shop 2']]);
    $plan = ipPlan($source, $projects, context: $context)->plan;

    expect($plan->projects[0]->name)->toBe('Shop 3')
        ->and($plan->question('name_taken:p')?->suggestion)->toBe('Shop 3')
        ->and($plan->question('name_taken:p')?->isSettled())->toBeTrue()
        ->and(ipPlan($source, $projects, new ImportChoices(answers: [new NeedsYouAnswer('name_taken:p', NeedsYouChoice::Rename, text: 'Storefront')]), $context)->plan->projects[0]->name)->toBe('Storefront');
});

test('a domain in use elsewhere is left there unless moved', function (): void {
    $source = new ImportInventories;
    $projects = [ImportInventories::project('p', 'Shop', [$source->app('app-1', 'web', overrides: ['domains' => [new SourceDomain('example.com', www: true)]])])];
    $context = ImportInventories::context(overrides: ['hostnames' => ['example.com']]);

    expect(ipService(ipPlan($source, $projects, context: $context)->plan->projects[0], 'web')->domains)->toBe([])
        ->and(ipService(ipPlan($source, $projects)->plan->projects[0], 'web')->domains[0]->www)->toBeTrue()
        ->and(array_map(fn (PlannedDomainItem $item): string => $item->hostname, ipPlan($source, $projects)->plan->domains))->toBe(['example.com', 'www.example.com'])
        ->and(ipService(ipPlan($source, $projects, new ImportChoices(answers: [new NeedsYouAnswer('domain_taken:example.com', NeedsYouChoice::MoveHere)]), $context)->plan->projects[0], 'web')->domains)->toHaveCount(1);
});

test('scheduled commands of an app become its crons; one without a schedule asks for it', function (): void {
    $source = new ImportInventories;
    $app = $source->app('app-1', 'web', overrides: ['tasks' => [
        new SourceSchedule('cleanup', 'php artisan model:prune && php artisan cache:prune', 'daily', 'Europe/Berlin', 'bash', 600),
        new SourceSchedule('report', 'php artisan report'),
        new SourceSchedule('paused', 'php artisan old', '* * * * *', enabled: false),
    ]]);
    $result = ipPlan($source, [ImportInventories::project('p', 'Shop', [$app])]);
    $project = $result->plan->projects[0];

    expect(ipService($project, 'web-cleanup')->startCommand)->toBe(['bash', '-c', 'php artisan model:prune && php artisan cache:prune'])
        ->and(ipService($project, 'web-cleanup')->schedule?->cron)->toBe('0 0 * * *')
        ->and(ipService($project, 'web-cleanup')->schedule?->timeZone)->toBe('Europe/Berlin')
        ->and(ipService($project, 'web-cleanup')->schedule?->timeoutSeconds)->toBe(600)
        ->and($project->blueprint->service('web-report'))->toBeNull()
        ->and($result->plan->question('cron_schedule:app-1:report')?->wait)->toBe(NeedsYouWait::Start)
        ->and($result->plan->canStart())->toBeFalse();

    $answered = ipPlan($source, [ImportInventories::project('p', 'Shop', [$app])], new ImportChoices(answers: [new NeedsYouAnswer('cron_schedule:app-1:report', NeedsYouChoice::SetSchedule, text: '30 6 * * 1')]));

    expect(ipService($answered->plan->projects[0], 'web-report')->schedule?->cron)->toBe('30 6 * * 1')
        ->and($answered->plan->canStart())->toBeTrue();
});

test('a schedule that requests a path becomes a request-path cron of the app (D139)', function (): void {
    $source = new ImportInventories;
    $secret = new CronRequest('/api/cron/cleanup', headers: [new CronRequestHeader(CronRequest::BEARER_SECRET_HEADER, CronRequest::BEARER_SECRET_VALUE)]);
    $app = $source->app('app-1', 'web', overrides: ['tasks' => [
        new SourceSchedule('cleanup', 'GET /api/cron/cleanup', '0 5 * * *', request: $secret),
        new SourceSchedule('broken', 'GET //elsewhere', '0 5 * * *', request: new CronRequest('//elsewhere')),
    ]]);
    $result = ipPlan($source, [ImportInventories::project('p', 'Shop', [$app])]);
    $project = $result->plan->projects[0];
    $cron = ipService($project, 'web-cleanup');

    expect($cron->kind)->toBe(ServiceKind::Cron)
        ->and($cron->parent)->toBe('web')
        ->and($cron->startCommand)->toBeNull()
        ->and($cron->schedule?->cron)->toBe('0 5 * * *')
        ->and($cron->schedule?->request?->path)->toBe('/api/cron/cleanup')
        ->and($cron->schedule?->request?->sendsCronSecret())->toBeTrue()
        ->and($project->blueprint->service('web-broken'))->toBeNull()
        ->and(BlueprintValidator::errors(PlanMaterializer::blueprint($project, $result->values)))->toBe([]);
});

test('volumes start empty with an upload offered; file mounts become config files kept by ref', function (): void {
    $source = new ImportInventories;
    $app = $source->app('app-1', 'web', overrides: ['volumes' => [
        new SourceVolume('uploads', '/app/storage', sizeBytes: 5_000_000),
        new SourceVolume('config', '/app/config.yml', SourceVolumeKind::File, $source->values->seal("token: file-secret\n")),
    ]]);
    $result = ipPlan($source, [ImportInventories::project('p', 'Shop', [$app])]);
    $project = $result->plan->projects[0];

    expect(ipService($project, 'web')->volumes)->toBe(['/app/storage'])
        ->and(ipService($project, 'web')->files[0]->content)->toBe('')
        ->and(PlanMaterializer::blueprint($project, $result->values)->service('web')?->files[0]->content)->toBe("token: file-secret\n")
        ->and($result->plan->volumes[0]->mountPath)->toBe('/app/storage')
        ->and($result->plan->question('volume_data:app-1:/app/storage')?->wait)->toBe(NeedsYouWait::Deploy);
});

test('a repository the team can’t reach is asked for before the run starts', function (): void {
    $source = new ImportInventories;
    $projects = [ImportInventories::project('p', 'Shop', [$source->app('app-1', 'web', repository: 'someone/private')])];
    $plan = ipPlan($source, $projects)->plan;

    expect($plan->question('pick_repository:app-1')?->repository)->toBe('someone/private')
        ->and($plan->services[0]->status)->toBe(PlannedServiceStatus::NeedsYou)
        ->and($plan->canStart())->toBeFalse()
        ->and(ipService(ipPlan($source, $projects, new ImportChoices(answers: [new NeedsYouAnswer('pick_repository:app-1', NeedsYouChoice::PickRepository, repositoryId: 'gir_01JB7Z6X9Q3T8M5N2P4R6S8V0W')]))->plan->projects[0], 'web')->build?->repository)->toBe('gir_01JB7Z6X9Q3T8M5N2P4R6S8V0W');
});

test('databases map to managed engines, flavours and versions with notes', function (): void {
    $source = new ImportInventories;
    $projects = [ImportInventories::project('p', 'Data', databases: [
        $source->postgres('db-vec', 'vectors', ['vec'], image: 'pgvector/pgvector:pg16', version: '16'),
        $source->postgres('db-maria', 'maria', ['maria'], engine: SourceDatabaseEngine::MariaDb, version: '11.4'),
        $source->postgres('db-ts', 'metrics', ['ts'], image: 'timescale/timescaledb:latest-pg17'),
        new SourceDatabase('db-cache', 'cache', SourceDatabaseEngine::Redis),
        new SourceDatabase('db-sqlite', 'local', SourceDatabaseEngine::Sqlite),
    ])];
    $result = ipPlan($source, $projects);
    $project = $result->plan->projects[0];

    expect(ipService($project, 'vectors')->database?->flavour?->value)->toBe('pgvector')
        ->and(ipService($project, 'vectors')->database?->version)->toBe('16')
        ->and(ipService($project, 'maria')->database?->engine)->toBe(DatabaseEngine::MariaDb)
        ->and(ipService($project, 'maria')->database?->version)->toBe('11.4')
        ->and(collect(ipService($project, 'maria')->notes)->pluck('message')->all())->not->toContain('MariaDB becomes managed mariadb.')
        ->and(collect(ipService($project, 'cache')->notes)->pluck('message')->all())->toBe(['Used as a cache, so it starts empty.'])
        ->and($result->plan->question('unsupported_extension:db-ts')?->extension)->toBe('timescaledb')
        ->and(collect($result->plan->services)->firstWhere('ref', 'db-sqlite')?->status)->toBe(PlannedServiceStatus::CantImport)
        ->and(array_map(fn (PlannedDataItem $item): string => $item->dumpEngine, $result->plan->data))->toBe(['postgres', 'mariadb', 'postgres']);

    $kept = ipPlan($source, $projects, new ImportChoices(answers: [new NeedsYouAnswer('unsupported_extension:db-ts', NeedsYouChoice::KeepAtSource)]));
    expect($kept->plan->projects[0]->blueprint->service('metrics'))->toBeNull()
        ->and(collect($kept->plan->services)->firstWhere('ref', 'db-ts')?->status)->toBe(PlannedServiceStatus::LeftOut);
});

test('a project that doesn’t fit any server asks for one, naming both numbers', function (): void {
    $source = new ImportInventories;
    $projects = [ImportInventories::project('p', 'Big', [$source->app('app-1', 'web')], [$source->postgres('db', 'pg', ['pg'], sizeBytes: 50 * 1024 ** 3)])];
    $plan = ipPlan($source, $projects, context: ImportInventories::context(overrides: ['servers' => [new ImportServerData('srv_01JB7Z6X9Q3T8M5N2P4R6S8V0W', 'small-1', 4000, 20_000)]]))->plan;

    expect($plan->projects[0]->fit->fits)->toBeFalse()
        ->and($plan->projects[0]->fit->problems)->toBe(['Needs about 61 GB of disk for its data; small-1 has 19.5 GB free.'])
        ->and($plan->question('choose_server:p')?->type)->toBe(NeedsYouType::ChooseServer)
        ->and($plan->canStart())->toBeFalse();
});

test('the plan is deterministic and every blueprint it emits is valid', function (): void {
    $source = new ImportInventories;
    $projects = ipDokployCentral($source);

    $first = ipPlan($source, $projects);
    $second = ipPlan($source, $projects);

    expect(json_encode($first->plan))->toBe(json_encode($second->plan))
        ->and($first->values->refs())->toBe($second->values->refs());

    foreach ($first->plan->projects as $project) {
        expect(BlueprintValidator::errors(PlanMaterializer::blueprint($project, $first->values)))->toBe([]);
    }

    expect(ImportPlan::from(json_decode((string) json_encode($first->plan), true))->toArray())->toBe($first->plan->toArray());
});

test('a logical database whose name isn’t an identifier is copied into a derived one, and its apps follow', function (): void {
    $source = new ImportInventories;
    $projects = [ImportInventories::project('p', 'Shop', [
        $source->app('app-shop', 'shop', $source->variables(['DATABASE_URL' => 'postgresql://postgres:source-db-password@pg:5432/shop-prod'])),
        $source->app('app-tpl', 'legacy', $source->variables(['DATABASE_URL' => 'postgresql://postgres:source-db-password@pg:5432/template1']), repository: 'octo/blog'),
    ], [$source->postgres('db', 'pg', ['pg'], databases: ['shop-prod', 'shop_prod', 'template1'], url: 'postgresql://postgres:source-db-password@203.0.113.7:5432/shop-prod')])];
    $result = ipPlan($source, $projects);
    $project = $result->plan->projects[0];

    expect(array_map(fn (PlannedDataItem $item): array => [$item->sourceDatabase, $item->targetDatabase], $result->plan->data))->toBe([
        ['shop-prod', 'shop_prod'],
        ['shop_prod', 'shop_prod_2'],
        ['template1', 'template1_db'],
    ])
        ->and(ipVariables($result, $project, 'shop')['DATABASE_URL'])->toBe('postgresql://${{pg.PGUSER}}:${{pg.PGPASSWORD}}@${{pg.PGHOST}}:${{pg.PGPORT}}/shop_prod')
        ->and(ipVariables($result, $project, 'legacy')['DATABASE_URL'])->toBe('postgresql://${{pg.PGUSER}}:${{pg.PGPASSWORD}}@${{pg.PGHOST}}:${{pg.PGPORT}}/template1_db')
        ->and(collect($project->notes)->pluck('message')->all())->toContain('shop-prod on pg is copied into shop_prod: database names here use letters, digits and underscores.')
        ->and($result->values->reveal($result->plan->data[0]->urlRef))->toBe('postgresql://postgres:source-db-password@203.0.113.7:5432/shop-prod');
});

test('a database the source does not open to the internet is copied from its newest backup without asking', function (): void {
    $source = new ImportInventories;
    $db = $source->postgres('db-shop', 'shop-db', ['shop-db-abc'], databases: ['shop'], url: 'postgresql://shop:pw@shop-db-abc:5432/shop', public: false, unlock: DataUnlock::DokployExternalPort);
    $storage = new SourceBackupStorage('http://s3.example.com', 'backups', $source->values->seal('AK'), $source->values->seal('SK'));
    $db->access = new DataAccess(url: $db->access->url, public: false, unlock: DataUnlock::DokployExternalPort, backups: [new SourceBackupFile('shop/2026-12-05.sql.gz', $storage, 9457, '2026-12-05T02:00:00Z', 'shop')]);
    $result = ipPlan($source, [ImportInventories::project('prj-shop', 'Shop', databases: [$db])]);

    expect($result->plan->data[0]->path)->toBe(DataPath::BackupFile)
        ->and($result->plan->data[0]->backup?->objectKey)->toBe('shop/2026-12-05.sql.gz')
        ->and($result->plan->question('reach_database:db-shop'))->toBeNull()
        ->and(array_map(fn (BlueprintNote $note): string => $note->message, $result->plan->projects[0]->notes))->toContain('shop-db (shop) isn’t open to the internet at Dokploy, so its data comes from its newest backup of 5 Dec 2026, 02:00 UTC.');
});

test('a database inside a Compose stack asks for a dump or an empty start instead of starting empty silently', function (): void {
    $source = new ImportInventories;
    $compose = <<<'YAML'
        services:
          app:
            image: traefik/whoami:v1.11.0
            ports:
              - "80"
          db:
            image: postgres:17-alpine
            environment:
              POSTGRES_DB: tools
        YAML;
    $stack = new SourceService(ref: 'cmp-tools', name: 'tools-stack', kind: SourceServiceKind::Compose, compose: new SourceCompose($source->values->seal($compose)));
    $result = ipPlan($source, [ImportInventories::project('prj-tools', 'tools', [$stack])]);
    $question = $result->plan->question('reach_database:cmp-tools#db');

    expect($question?->choices)->toBe([NeedsYouChoice::Upload, NeedsYouChoice::StartEmpty])
        ->and($question?->wait)->toBe(NeedsYouWait::Copy)
        ->and(array_map(fn (PlannedDataItem $item): array => [$item->service, $item->path, $item->dumpEngine, $item->question], $result->plan->data))->toBe([['db', DataPath::Upload, 'postgres', 'reach_database:cmp-tools#db']]);

    $empty = ipPlan($source, [ImportInventories::project('prj-tools', 'tools', [$stack])], new ImportChoices(answers: [new NeedsYouAnswer('reach_database:cmp-tools#db', NeedsYouChoice::StartEmpty)]));
    expect($empty->plan->data[0]->path)->toBe(DataPath::Empty)->and($empty->plan->data[0]->question)->toBeNull();
});

test('a stack service without a published port takes the port its domain routes to', function (): void {
    $source = new ImportInventories;
    $compose = <<<'YAML'
        services:
          app:
            image: traefik/whoami:v1.11.0
        YAML;
    $stack = new SourceService(ref: 'cmp-tools', name: 'tools-stack', kind: SourceServiceKind::Compose, compose: new SourceCompose($source->values->seal($compose)),
        domains: [new SourceDomain('status.example.com', port: 80, composeService: 'app')]);
    $project = ipPlan($source, [ImportInventories::project('prj-tools', 'tools', [$stack])])->plan->projects[0];

    expect(ipService($project, 'tools-stack')->port)->toBe(80)
        ->and(ipService($project, 'tools-stack')->public)->toBeTrue();
});

/** A Redis-like database with a connection URL (P3D). */
function ipRedis(ImportInventories $source, string $ref, string $name, ?string $url, bool $public = true, bool $persistent = false, SourceDatabaseEngine $engine = SourceDatabaseEngine::Redis, ?DataUnlock $unlock = null): SourceDatabase
{
    return new SourceDatabase(
        ref: $ref,
        name: $name,
        engine: $engine,
        hostnames: [$ref],
        access: new DataAccess(url: $source->seal($url), public: $public, unlock: $unlock),
        sizeBytes: 4096,
        persistent: $persistent,
    );
}

test('a cache launchroom can reach starts empty unless its keys are asked for', function (): void {
    $source = new ImportInventories;
    $projects = [ImportInventories::project('p', 'Shop', databases: [
        ipRedis($source, 'db-cache', 'shop-cache', 'redis://default:cache-pw@203.0.113.9:6380'),
        ipRedis($source, 'db-kv', 'kv', 'redis://default:kv-pw@203.0.113.10:6379', engine: SourceDatabaseEngine::KeyDb),
        ipRedis($source, 'db-closed', 'closed', 'redis://default:pw@closed-abc:6379', public: false, unlock: DataUnlock::DokployExternalPort),
    ])];
    $result = ipPlan($source, $projects);
    $question = $result->plan->question('redis_data:db-cache');

    expect($question?->choices)->toBe([NeedsYouChoice::StartEmpty, NeedsYouChoice::Copy])
        ->and($question?->wait)->toBe(NeedsYouWait::Nothing)
        ->and($question?->isSettled())->toBeTrue()
        ->and($result->plan->question('redis_data:db-closed'))->toBeNull()
        ->and($result->plan->data)->toBe([])
        ->and($result->plan->canStart())->toBeTrue()
        ->and(collect(ipService($result->plan->projects[0], 'closed')->notes)->pluck('message')->all())->toBe(['Used as a cache, so it starts empty.']);

    $copied = ipPlan($source, $projects, new ImportChoices(answers: [
        new NeedsYouAnswer('redis_data:db-cache', NeedsYouChoice::Copy),
        new NeedsYouAnswer('redis_data:db-kv', NeedsYouChoice::Copy),
    ]));

    expect(array_map(fn (PlannedDataItem $item): array => [$item->key, $item->dumpEngine, $item->path, $item->targetDatabase, $item->question], $copied->plan->data))->toBe([
        ['data:db-cache:_', 'redis', DataPath::Url, null, null],
        ['data:db-kv:_', 'valkey', DataPath::Url, null, null],
    ])
        ->and($copied->values->reveal($copied->plan->data[0]->urlRef))->toBe('redis://default:cache-pw@203.0.113.9:6380')
        ->and(collect(ipService($copied->plan->projects[0], 'shop-cache')->notes)->pluck('message')->all())->not->toContain('Used as a cache, so it starts empty.');
});

test('a Redis that keeps its data asks: copy it when reachable, else upload an RDB file', function (): void {
    $source = new ImportInventories;
    $projects = [ImportInventories::project('p', 'Queue', databases: [
        ipRedis($source, 'db-queue', 'queue', 'rediss://default:q-pw@203.0.113.11:6379', persistent: true),
        ipRedis($source, 'db-jobs', 'jobs', 'redis://default:j-pw@jobs-abc:6379', public: false, persistent: true, unlock: DataUnlock::DokployExternalPort),
    ])];
    $result = ipPlan($source, $projects);
    $queue = $result->plan->question('persistent_redis:db-queue');
    $jobs = $result->plan->question('persistent_redis:db-jobs');

    expect($queue?->choices)->toBe([NeedsYouChoice::Copy, NeedsYouChoice::StartEmpty, NeedsYouChoice::KeepAtSource])
        ->and($jobs?->choices)->toBe([NeedsYouChoice::Upload, NeedsYouChoice::StartEmpty, NeedsYouChoice::KeepAtSource])
        ->and($jobs?->unlock)->toBe(DataUnlock::DokployExternalPort)
        ->and($result->plan->canStart())->toBeFalse()
        ->and(array_map(fn (PlannedDataItem $item): array => [$item->source, $item->path, $item->question], $result->plan->data))->toBe([
            ['db-queue', DataPath::Url, 'persistent_redis:db-queue'],
            ['db-jobs', DataPath::Upload, 'persistent_redis:db-jobs'],
        ]);

    // Reachable data is copied without an answer, like any database the
    // source opens; only the unreachable one needs the user.
    expect($queue?->default)->toBe(NeedsYouChoice::Copy)
        ->and($queue?->isSettled())->toBeTrue()
        ->and($jobs?->default)->toBeNull()
        ->and($jobs?->isSettled())->toBeFalse();

    $onlyJobs = ipPlan($source, $projects, new ImportChoices(answers: [new NeedsYouAnswer('persistent_redis:db-jobs', NeedsYouChoice::StartEmpty)]));
    expect($onlyJobs->plan->canStart())->toBeTrue()
        ->and($onlyJobs->plan->question('persistent_redis:db-queue')?->choice())->toBe(NeedsYouChoice::Copy);

    $answered = ipPlan($source, $projects, new ImportChoices(answers: [
        new NeedsYouAnswer('persistent_redis:db-queue', NeedsYouChoice::Copy),
        new NeedsYouAnswer('persistent_redis:db-jobs', NeedsYouChoice::StartEmpty),
    ]));

    expect($answered->plan->canStart())->toBeTrue()
        ->and(array_map(fn (PlannedDataItem $item): array => [$item->source, $item->dumpEngine, $item->path, $item->question], $answered->plan->data))->toBe([['db-queue', 'redis', DataPath::Url, null]])
        ->and(collect(ipService($answered->plan->projects[0], 'jobs')->notes)->pluck('message')->all())->toContain('It starts empty.');

    $uploaded = ipPlan($source, $projects, new ImportChoices(answers: [
        new NeedsYouAnswer('persistent_redis:db-queue', NeedsYouChoice::KeepAtSource),
        new NeedsYouAnswer('persistent_redis:db-jobs', NeedsYouChoice::Upload),
    ]));

    expect(collect($uploaded->plan->services)->firstWhere('ref', 'db-queue')?->status)->toBe(PlannedServiceStatus::LeftOut)
        ->and(array_map(fn (PlannedDataItem $item): array => [$item->source, $item->path], $uploaded->plan->data))->toBe([['db-jobs', DataPath::Upload]]);
});

test('a Heroku Key-Value Store is copied without checking its self-signed certificate', function (): void {
    $source = new ImportInventories;
    $projects = [ImportInventories::project('p', 'App', databases: [
        ipRedis($source, 'addon-kv', 'redis-curved-12345', 'rediss://:kv-secret@ec2-203-0-113-12.compute-1.amazonaws.com:7480'),
    ])];
    $result = ipPlan($source, $projects, new ImportChoices(answers: [new NeedsYouAnswer('redis_data:addon-kv', NeedsYouChoice::Copy)]), kind: ImportSourceKind::Heroku);

    expect($result->values->reveal($result->plan->data[0]->urlRef))->toBe('rediss://:kv-secret@ec2-203-0-113-12.compute-1.amazonaws.com:7480?ssl_cert_reqs=none');
});

test('scheduled commands of an image app become crons of the image service (D152)', function (): void {
    $source = new ImportInventories;
    $wiki = new SourceService('svc-wiki', 'wiki', SourceServiceKind::Image, image: new SourceImage('ghcr.io/acme/wiki:2.4'), port: 3000, tasks: [
        new SourceSchedule('cleanup', 'node jobs/cleanup.js --days 30', '*/15 * * * *'),
        new SourceSchedule('ping', 'GET /api/cron', '0 * * * *', request: new CronRequest('/api/cron')),
    ], hostnames: ['svc-wiki']);
    $result = ipPlan($source, [ImportInventories::project('p', 'Wiki', [$wiki])]);
    $project = $result->plan->projects[0];
    $cron = ipService($project, 'wiki-cleanup');

    expect(ipService($project, 'wiki')->kind)->toBe(ServiceKind::Image)
        ->and($cron->kind)->toBe(ServiceKind::Cron)
        ->and($cron->parent)->toBe('wiki')
        ->and($cron->startCommand)->toBe(['sh', '-c', 'node jobs/cleanup.js --days 30'])
        ->and($cron->schedule?->cron)->toBe('*/15 * * * *')
        ->and(ipService($project, 'wiki-ping')->schedule?->request?->path)->toBe('/api/cron')
        ->and(BlueprintValidator::errors(PlanMaterializer::blueprint($project, $result->values)))->toBe([]);
});

test('a cron service running the image of an image service becomes its cron; one with no such service runs all the time (D152)', function (): void {
    $source = new ImportInventories;
    $wiki = new SourceService('svc-wiki', 'wiki', SourceServiceKind::Image, image: new SourceImage('ghcr.io/acme/wiki:2.4'), port: 3000, hostnames: ['svc-wiki']);
    $cleanup = new SourceService('svc-cleanup', 'cleanup', SourceServiceKind::Cron, image: new SourceImage('ghcr.io/acme/wiki:2.4'), start: 'node jobs/cleanup.js', schedule: '@daily', dependsOn: ['svc-wiki']);
    $backup = new SourceService('svc-backup', 'backup', SourceServiceKind::Cron, image: new SourceImage('ghcr.io/acme/backup:1'), start: 'backup run', schedule: '@daily', dependsOn: ['svc-wiki']);
    $result = ipPlan($source, [ImportInventories::project('p', 'Wiki', [$wiki, $cleanup, $backup])]);
    $project = $result->plan->projects[0];

    expect(ipService($project, 'cleanup')->kind)->toBe(ServiceKind::Cron)
        ->and(ipService($project, 'cleanup')->parent)->toBe('wiki')
        ->and(ipService($project, 'cleanup')->startCommand)->toBe(['node', 'jobs/cleanup.js'])
        ->and(ipService($project, 'cleanup')->schedule?->cron)->toBe('0 0 * * *')
        ->and(ipService($project, 'backup')->kind)->toBe(ServiceKind::Image)
        ->and(BlueprintValidator::errors(PlanMaterializer::blueprint($project, $result->values)))->toBe([]);
});

test('a kept value with credentials in its URL is a secret, whatever its key is called', function (): void {
    $source = new ImportInventories;
    $result = ipPlan($source, [
        ImportInventories::project('prj-shop', 'Shop', services: [
            $source->app('app-web', 'web', $source->variables([
                'AMQP_URL' => 'amqp://app:S3cr3t@mq.example.com:5672/app',
                'FILES_URL' => 'ftp://:only-a-password@files.example.com',
                'SMTP_URL' => 'smtp://mailer:pa%2Fss@mail.example.com',
                'API_URL' => 'https://api.example.com/v1',
                'NEXT_PUBLIC_SITE' => 'https://user:pw@example.com',
            ])),
        ]),
    ]);

    $secret = [];

    foreach (ipService($result->plan->projects[0], 'web')->variables as $variable) {
        $secret[$variable->key] = $variable->secret;
    }

    expect($secret)->toMatchArray([
        'AMQP_URL' => true,
        'FILES_URL' => true,
        'SMTP_URL' => true,
        'API_URL' => false,
        // Browser-inlined keys can never be secrets (docs/06 §3.3).
        'NEXT_PUBLIC_SITE' => false,
    ]);
});
