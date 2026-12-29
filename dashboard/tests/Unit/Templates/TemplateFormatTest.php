<?php

declare(strict_types=1);

use App\Data\Blueprints\BlueprintFirewallException;
use App\Data\Blueprints\BlueprintService;
use App\Data\Blueprints\ProjectBlueprint;
use App\Data\Templates\TemplateChangeData;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\HealthcheckType;
use App\Enums\ServiceKind;
use App\Support\Blueprints\BlueprintPreview;
use App\Support\Compose\ComposeTranslator;
use App\Support\Compose\TranslationOptions;
use App\Support\Security\FirewallExceptionRules;
use App\Support\Templates\TemplateCompiler;
use App\Support\Templates\TemplateDefinition;
use App\Support\Templates\TemplateDiff;
use App\Support\Templates\TemplateInvalid;

/*
| D137: firewall exceptions, health checks on another port, private ports
| (`expose` next to `ports`) and sizes for managed databases, for built-in
| and custom templates alike (the same strict compiler).
*/

/**
 * A custom template with these lines under `services:` (8 spaces in).
 */
function formatTemplate(string $services): string
{
    return <<<YAML
        schema: launchroom.template/v1
        id: fmt
        name: Format
        tagline: A template for the format tests.
        description: Checks the D137 additions.
        category: developer
        logo: docker
        services:
        {$services}
        YAML;
}

/**
 * @return list<string> lint problems as a custom (team) template
 */
function formatProblems(string $services): array
{
    return TemplateCompiler::lint(TemplateCompiler::parse(formatTemplate($services), 'fmt'), resolve(DatabaseEngines::class), curated: false);
}

function formatService(string $services, string $key): BlueprintService
{
    $blueprint = TemplateCompiler::compile(TemplateCompiler::parse(formatTemplate($services), 'fmt'), [], resolve(DatabaseEngines::class))->blueprint;

    return $blueprint->service($key) ?? throw new LogicException("no {$key}");
}

const FMT_FIREWALL = <<<'YAML'
        web:
            image: ghcr.io/acme/web:1.0
            ports: ['80']
            x-launchroom:
                firewall:
                    exceptions:
                        - rules: [911100, 920340]
                          path: /dav/
    YAML;

test('firewall exceptions become one exception per rule under the path, shown in the preview', function (): void {
    expect(formatProblems(FMT_FIREWALL))->toBe([]);

    $web = formatService(FMT_FIREWALL, 'web');
    $preview = BlueprintPreview::of(new ProjectBlueprint('x', [$web]));

    expect(array_map(static fn (BlueprintFirewallException $x): array => [$x->rule, $x->path], $web->firewallExceptions))->toBe([[911100, '/dav/'], [920340, '/dav/']])
        ->and($preview->services[0]->firewallExceptions[0]->message)->toBe('Method is not allowed by policy')
        ->and(FirewallExceptionRules::summary($web->firewallExceptions))->toBe(['Turns off 2 firewall rules under /dav/.']);
});

test('firewall exceptions are refused outside the rules and paths a template may use', function (string $exception, string $problem): void {
    $services = <<<YAML
            web:
                image: ghcr.io/acme/web:1.0
                ports: ['80']
                x-launchroom:
                    firewall:
                        exceptions:
                            - {$exception}
        YAML;

    expect(implode("\n", formatProblems($services)))->toContain($problem);
})->with([
    'anomaly evaluation rule' => ['{rules: [949110], path: /dav/}', 'isn’t a detection rule'],
    'unknown rule id' => ['{rules: [920999], path: /dav/}', 'isn’t a detection rule'],
    'rule as text' => ["{rules: ['911100'], path: /dav/}", 'Rules are numbers'],
    'whole service' => ['{rules: [911100], path: /}', 'must be a path prefix below /'],
    'dot segment' => ['{rules: [911100], path: /a/../b/}', 'must be a path prefix below /'],
    'double slash' => ['{rules: [911100], path: //dav/}', 'must be a path prefix below /'],
    'encoded path' => ['{rules: [911100], path: /d%61v/}', 'must be a path prefix below /'],
    'no path' => ['{rules: [911100]}', 'needs a path'],
    'a target' => ['{rules: [911100], path: /dav/, target: ARGS:q}', 'needs a path'],
    'too many rules in one entry' => ['{rules: [911100, 920340, 920640, 921150, 920170, 920180, 920190, 920100, 920120], path: /dav/}', 'needs a path'],
    'rules and content' => ['{rules: [911100], body: true, path: /dav/}', 'needs a path'],
    'content of the whole service' => ['{body: true, path: /}', 'must be exact'],
    'content of every address' => ["{body: true, path: '/*/envelope/'}", 'must be exact'],
    'content below a dot segment' => ['{body: true, path: /api/../login}', 'must be exact'],
    'half a wildcard' => ["{body: true, path: '/api/v*/envelope/'}", 'must be exact'],
]);

test('a database or worker can’t bring firewall exceptions, and a service brings at most 16', function (): void {
    $database = <<<'YAML'
            db:
                x-launchroom:
                    database: {engine: postgres, version: '17'}
                    firewall:
                        exceptions:
                            - {rules: [911100], path: /dav/}
        YAML;
    $paths = implode("\n", array_map(static fn (int $i): string => "                        - {rules: [911100], path: /p{$i}/}", range(1, 17)));
    $many = <<<YAML
            web:
                image: ghcr.io/acme/web:1.0
                ports: ['80']
                x-launchroom:
                    firewall:
                        exceptions:
        {$paths}
        YAML;

    expect(implode("\n", formatProblems($database)))->toContain('Only app and image services have firewall exceptions')
        ->and(implode("\n", formatProblems($many)))->toContain('at most 16 firewall exceptions');
});

test('a health check URL on another port checks that port; nc -z gives a TCP check of its port', function (): void {
    $services = <<<'YAML'
            web:
                image: ghcr.io/acme/web:1.0
                ports: ['8080']
                healthcheck:
                    test: ['CMD', 'curl', '-f', 'http://localhost:9000/health/ready']
            broker:
                image: ghcr.io/acme/broker:1.0
                ports: ['15672']
                expose: ['5672']
                healthcheck:
                    test: ['CMD', 'nc', '-z', '-w', '3', 'localhost', '5672']
            same:
                image: ghcr.io/acme/same:1.0
                ports: ['3000']
                healthcheck:
                    test: ['CMD', 'wget', '-qO-', 'http://localhost:3000/up']
        YAML;

    expect(formatProblems($services))->toBe([]);

    $web = formatService($services, 'web');
    $broker = formatService($services, 'broker');
    $same = formatService($services, 'same');

    expect([$web->healthcheck?->type, $web->healthcheck?->path, $web->healthcheck?->port, $web->port])->toBe([HealthcheckType::Http, '/health/ready', 9000, 8080])
        ->and([$broker->healthcheck?->type, $broker->healthcheck?->port, $broker->port])->toBe([HealthcheckType::Tcp, 5672, 15672])
        ->and([$same->healthcheck?->path, $same->healthcheck?->port])->toBe(['/up', null]);
});

test('expose next to ports declares private ports, at most 8; databases still refuse ports', function (): void {
    $services = <<<'YAML'
            broker:
                image: ghcr.io/acme/broker:1.0
                ports: ['15672']
                expose: ['5672', '15692']
        YAML;

    expect(formatProblems($services))->toBe([])
        ->and(formatService($services, 'broker')->privatePorts)->toBe([5672, 15692]);

    $nine = "            many:\n                image: ghcr.io/acme/many:1.0\n                ports: ['80']\n                expose: [".implode(', ', array_map(static fn (int $p): string => "'{$p}'", range(6001, 6009)))."]\n";
    $database = <<<'YAML'
            db:
                expose: ['5432']
                x-launchroom:
                    database: {engine: postgres, version: '17'}
        YAML;

    expect(implode("\n", formatProblems($nine)))->toContain('at most 8 private ports')
        ->and(implode("\n", formatProblems($database)))->toContain('Databases stay private');
});

test('a Compose import keeps a second port private instead of ignoring it', function (): void {
    $translation = ComposeTranslator::translate(<<<'YAML'
        services:
          rabbit:
            image: rabbitmq:4-management
            ports: ['15672:15672', '5672:5672']
        YAML, new TranslationOptions(engines: resolve(DatabaseEngines::class)));
    $rabbit = $translation->blueprint->service('rabbit');

    expect($rabbit?->port)->toBe(15672)
        ->and($rabbit?->privatePorts)->toBe([5672]);
});

test('a managed database takes a CPU and memory size within the limits people can set, never replicas', function (): void {
    $services = <<<'YAML'
            events:
                deploy:
                    resources:
                        limits: {cpus: '2', memory: 4g}
                x-launchroom:
                    database: {engine: clickhouse, version: '26.8'}
            cache:
                mem_limit: 256m
                x-launchroom:
                    database: {engine: redis, version: '7'}
        YAML;

    expect(formatProblems($services))->toBe([]);

    $events = formatService($services, 'events');

    expect([$events->scaling?->cpus, $events->scaling?->memoryMb, $events->scaling?->replicas])->toBe([2.0, 4096, null])
        ->and(formatService($services, 'cache')->scaling?->memoryMb)->toBe(256)
        ->and(BlueprintPreview::of(new ProjectBlueprint('x', [$events]))->memoryMb)->toBe(4096);

    $replicas = <<<'YAML'
            db:
                deploy: {replicas: 2}
                x-launchroom:
                    database: {engine: postgres, version: '17'}
        YAML;
    $placement = <<<'YAML'
            db:
                deploy: {placement: {constraints: []}}
                x-launchroom:
                    database: {engine: postgres, version: '17'}
        YAML;

    expect(implode("\n", formatProblems($replicas)))->toContain('runs one replica')
        ->and(implode("\n", formatProblems($placement)))->toContain('deploy.placement is ignored');
});

test('a template can leave the content of one address uninspected (D190)', function (): void {
    $services = str_replace('rules: [911100, 920340]', 'body: true', str_replace('/dav/', "'/api/*/envelope/'", FMT_FIREWALL));
    expect(formatProblems($services))->toBe([]);
    $web = formatService($services, 'web');

    expect(array_map(static fn (BlueprintFirewallException $x): array => [$x->rule, $x->path], $web->firewallExceptions))->toBe([[null, '/api/*/envelope/']])
        ->and(FirewallExceptionRules::summary($web->firewallExceptions))->toBe(['Doesn’t inspect the content of requests to /api/*/envelope/.']);
});

test('an update that changes firewall exceptions names them on their own', function (): void {
    $old = TemplateCompiler::parse(formatTemplate(FMT_FIREWALL), 'fmt');
    $new = TemplateCompiler::parse(formatTemplate(str_replace('[911100, 920340]', '[911100, 920340, 920640]', FMT_FIREWALL)), 'fmt');
    $changes = TemplateDiff::between($old, $new);

    expect(array_map(static fn (TemplateChangeData $change): string => $change->subject, $changes))->toBe(['Firewall exceptions of web'])
        ->and($changes[0]->detail)->toBe('911100, 920340 under /dav/ → 911100, 920340, 920640 under /dav/');
});

test('a template process with a schedule is a cron, also of an image service (D152)', function (): void {
    $services = <<<'YAML'
            web:
                image: ghcr.io/acme/wiki:2.4
                ports: ['3000']
            cleanup:
                image: ghcr.io/acme/wiki:2.4
                command: ['node', 'jobs/cleanup.js']
                x-launchroom:
                    parent: web
                    schedule: '@hourly'
            report:
                image: ghcr.io/acme/wiki:2.4
                command: ['node', 'jobs/report.js']
                x-launchroom:
                    parent: web
                    schedule: {cron: '0 6 * * 1', timeZone: Europe/Berlin, timeoutSeconds: 600}
        YAML;

    $cleanup = formatService($services, 'cleanup');
    $report = formatService($services, 'report');

    expect(formatProblems($services))->toBe([])
        ->and($cleanup->kind)->toBe(ServiceKind::Cron)
        ->and($cleanup->parent)->toBe('web')
        ->and($cleanup->startCommand)->toBe(['node', 'jobs/cleanup.js'])
        ->and($cleanup->schedule?->cron)->toBe('0 * * * *')
        ->and($cleanup->image)->toBeNull()
        ->and($report->schedule?->timeZone)->toBe('Europe/Berlin')
        ->and($report->schedule?->timeoutSeconds)->toBe(600)
        ->and(implode("\n", formatProblems(str_replace("'@hourly'", "'0 25 * * *'", $services))))->toContain('cleanup: Its schedule is not valid: hour 25 is outside 0-23.');
});

test('a first step has a title, an optional text and leads to the app or its logs (D185)', function (): void {
    $parse = static fn (string $step): TemplateDefinition => TemplateCompiler::parse(formatTemplate(FMT_FIREWALL)."\n".$step, 'fmt');

    expect($parse('firstStep: {title: Create your admin account, open: "/_/#/setup"}')->firstStep?->open)->toBe('/_/#/setup')
        ->and($parse("firstStep:\n  title: Create your admin account\n  text: |\n    Open the link\n    from the logs.\n  open: logs")->firstStep?->text)->toBe('Open the link from the logs.')
        ->and($parse('website: https://example.com')->firstStep)->toBeNull();

    foreach (['//evil.example', 'https://evil.example', '/a?b=c', '/a b', 'javascript:alert(1)'] as $open) {
        expect(fn (): TemplateDefinition => $parse('firstStep: {title: Go, open: "'.$open.'"}'))->toThrow(TemplateInvalid::class);
    }

    expect(fn (): TemplateDefinition => $parse('firstStep: {text: No title}'))->toThrow(TemplateInvalid::class)
        ->and(fn (): TemplateDefinition => $parse('firstStep: {title: Go, url: /x}'))->toThrow(TemplateInvalid::class);
});
