<?php

declare(strict_types=1);

use App\Data\Blueprints\BlueprintBuild;
use App\Data\Blueprints\BlueprintDatabase;
use App\Data\Blueprints\BlueprintDomain;
use App\Data\Blueprints\BlueprintService;
use App\Data\Blueprints\BlueprintVariable;
use App\Data\Blueprints\ProjectBlueprint;
use App\Data\Services\CronRequest;
use App\Data\Services\ScheduleSettings;
use App\Enums\DatabaseEngine;
use App\Enums\ServiceKind;
use App\Support\Blueprints\BlueprintValidator;

function beProject(BlueprintService ...$extra): ProjectBlueprint
{
    return new ProjectBlueprint('shop', [
        new BlueprintService(key: 'web', name: 'web', kind: ServiceKind::App, build: new BlueprintBuild, port: 3000),
        ...$extra,
    ]);
}

function beCron(?ScheduleSettings $schedule, ?string $parent = 'web', ?array $command = ['php', 'artisan', 'schedule:run']): BlueprintService
{
    return new BlueprintService(key: 'nightly', name: 'nightly', kind: ServiceKind::Cron, parent: $parent, startCommand: $command, schedule: $schedule);
}

test('a cron needs an app or image as its parent, a command or a path, and a valid schedule', function (): void {
    expect(BlueprintValidator::errors(beProject(beCron(new ScheduleSettings('0 3 * * *', 'Europe/Berlin', 900)))))->toBe([])
        ->and(BlueprintValidator::errors(beProject(beCron(null))))->toBe(['nightly: a cron service needs an app or image service as its parent, a schedule and a start command or a path to request.'])
        ->and(BlueprintValidator::errors(beProject(beCron(new ScheduleSettings('0 3 * *')))))->toContain('nightly: Use five fields separated by single spaces: minute hour day month weekday, for example "0 3 * * *".')
        ->and(BlueprintValidator::errors(beProject(beCron(new ScheduleSettings('0 3 * * *', 'Mars/Olympus')))))->toHaveCount(1)
        ->and(BlueprintValidator::errors(beProject(beCron(new ScheduleSettings('0 3 * * *', timeoutSeconds: 10)))))->toBe(['nightly: a run timeout is between 60 seconds and 24 hours.'])
        ->and(BlueprintValidator::errors(beProject(beCron(new ScheduleSettings('0 3 * * *'), parent: null))))->toHaveCount(1)
        ->and(BlueprintValidator::errors(beProject(new BlueprintService(key: 'queue', name: 'queue', kind: ServiceKind::Worker, parent: 'web', startCommand: ['php', 'artisan', 'queue:work'], schedule: new ScheduleSettings('* * * * *')))))
        ->toBe(['queue: a worker service needs an app as its parent and a start command, and no schedule.']);
});

test('a cron may run the image of an image service, a worker may not, and neither one of a database (D152)', function (): void {
    $blueprint = static fn (BlueprintService $process): ProjectBlueprint => new ProjectBlueprint('wiki', [
        new BlueprintService(key: 'wiki', name: 'wiki', kind: ServiceKind::Image, image: 'ghcr.io/acme/wiki:2.4', port: 3000),
        new BlueprintService(key: 'db', name: 'db', kind: ServiceKind::Database, database: new BlueprintDatabase(DatabaseEngine::Postgres, '18')),
        $process,
    ]);

    expect(BlueprintValidator::errors($blueprint(beCron(new ScheduleSettings('*/5 * * * *'), parent: 'wiki', command: ['node', 'jobs/cleanup.js']))))->toBe([])
        ->and(BlueprintValidator::errors($blueprint(beCron(new ScheduleSettings('0 * * * *', request: new CronRequest('/cron')), parent: 'wiki', command: null))))->toBe([])
        ->and(BlueprintValidator::errors($blueprint(beCron(new ScheduleSettings('0 3 * * *'), parent: 'db'))))->toHaveCount(1)
        ->and(BlueprintValidator::errors($blueprint(new BlueprintService(key: 'queue', name: 'queue', kind: ServiceKind::Worker, parent: 'wiki', startCommand: ['node', 'worker.js']))))
        ->toBe(['queue: a worker service needs an app as its parent and a start command, and no schedule.']);
});

test('domains are valid hostnames, unique, redirect only within the service and get www once', function (): void {
    $web = static fn (array $domains, ?string $domain = null): ProjectBlueprint => new ProjectBlueprint('shop', [
        new BlueprintService(key: 'web', name: 'web', kind: ServiceKind::Image, image: 'nginx:1.27', port: 80, domain: $domain, domains: $domains),
    ]);

    expect(BlueprintValidator::errors($web([new BlueprintDomain('example.com', www: true), new BlueprintDomain('old.example.com', redirectTo: 'example.com')])))->toBe([])
        ->and(BlueprintValidator::errors($web([new BlueprintDomain('example.com')], 'example.com')))->toBe(['example.com is added twice.'])
        ->and(BlueprintValidator::errors($web([new BlueprintDomain('old.example.com', redirectTo: 'elsewhere.com')])))->toBe(['web: old.example.com can only redirect to another domain of the same service.'])
        ->and(BlueprintValidator::errors($web([new BlueprintDomain('example.com', www: true), new BlueprintDomain('www.example.com')])))->toBe(['web: example.com gets its www redirect only once.'])
        ->and(BlueprintValidator::errors($web([new BlueprintDomain('not a domain')])))->toBe(['web: “not a domain” isn’t a valid domain.'])
        ->and(BlueprintValidator::errors($web(array_map(static fn (int $i): BlueprintDomain => new BlueprintDomain("d{$i}.example.com"), range(1, 21)))))->toBe(['web: a service has at most 20 domains.']);
});

test('only web services get domains', function (): void {
    $blueprint = beProject(new BlueprintService(key: 'queue', name: 'queue', kind: ServiceKind::Worker, parent: 'web', startCommand: ['work'], domains: [new BlueprintDomain('q.example.com')]));

    expect(BlueprintValidator::errors($blueprint))->toBe(['queue: only app and image services have domains.']);
});

test('a key may have one production and one preview value', function (): void {
    $variables = static fn (array $list): ProjectBlueprint => new ProjectBlueprint('shop', [
        new BlueprintService(key: 'web', name: 'web', kind: ServiceKind::Image, image: 'nginx:1.27', variables: $list),
    ]);

    expect(BlueprintValidator::errors($variables([new BlueprintVariable('API', 'a'), new BlueprintVariable('API', 'b', previews: true)])))->toBe([])
        ->and(BlueprintValidator::errors($variables([new BlueprintVariable('API', 'a', previews: true), new BlueprintVariable('API', 'b', previews: true)])))->toBe(['web: the variable API is defined twice.']);
});

test('an app’s own repository, branch, builder and stage are checked', function (): void {
    $app = static fn (BlueprintBuild $build): ProjectBlueprint => new ProjectBlueprint('shop', [new BlueprintService(key: 'web', name: 'web', kind: ServiceKind::App, build: $build)]);

    expect(BlueprintValidator::errors($app(new BlueprintBuild(target: 'prod', repository: 'ghr_01JB7Z6X9Q3T8M5N2P4R6S8V0W', branch: 'main', builder: 'static'))))->toBe([])
        ->and(BlueprintValidator::errors($app(new BlueprintBuild(repository: 'octo/shop'))))->toBe(['web: the repository must be one of the team’s repositories.'])
        ->and(BlueprintValidator::errors($app(new BlueprintBuild(branch: 'bad..branch'))))->toBe(['web: “bad..branch” isn’t a valid branch name.'])
        ->and(BlueprintValidator::errors($app(new BlueprintBuild(builder: 'nixpacks'))))->toBe(['web: the builder must be one of auto, dockerfile, railpack, static.'])
        ->and(BlueprintValidator::errors($app(new BlueprintBuild(target: 'Bad Stage'))))->toBe(['web: “Bad Stage” isn’t a valid build stage.']);
});

test('a release command is argv and databases have none', function (): void {
    expect(BlueprintValidator::errors(new ProjectBlueprint('shop', [new BlueprintService(key: 'web', name: 'web', kind: ServiceKind::Image, image: 'nginx:1.27', releaseCommand: [])])))->toBe(['web: the release command must be argv of at most 256 words.']);
});
