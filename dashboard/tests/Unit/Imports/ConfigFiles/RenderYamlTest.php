<?php

declare(strict_types=1);

use App\Support\Imports\ConfigFiles\ConfigFileInvalid;
use App\Support\Imports\ConfigFiles\RenderYaml;
use App\Support\Imports\ConfigFiles\RenderYamlDatabase;
use App\Support\Imports\ConfigFiles\RenderYamlService;

/*
| docs/25 §2.2: a Render Blueprint (render.yaml), parsed purely with hard
| limits, for the references and preview values Render's API doesn't hand
| out.
*/

const RENDER_BLUEPRINT = <<<'YAML'
    previews:
      generation: automatic
    services:
      - type: web
        name: shop-web
        runtime: node
        repo: https://github.com/acme/shop
        branch: main
        buildCommand: npm ci && npm run build
        startCommand: npm start
        preDeployCommand: npm run migrate
        numInstances: 2
        healthCheckPath: /healthz
        disk:
          name: uploads
          mountPath: /var/data/uploads
          sizeGB: 10
        domains:
          - shop.acme.dev
        envVars:
          - key: DATABASE_URL
            fromDatabase:
              name: shop-db
              property: connectionString
          - key: REDIS_URL
            fromService:
              type: keyvalue
              name: shop-cache
              property: connectionString
          - key: SEARCH_HOST
            fromService:
              type: pserv
              name: shop-search
              property: hostport
          - key: MEILI_KEY
            fromService:
              type: pserv
              name: shop-search
              envVarKey: MEILI_MASTER_KEY
          - key: SESSION_SECRET
            generateValue: true
          - key: STRIPE_KEY
            sync: false
          - key: APP_ENV
            value: production
            previewValue: preview
          - fromGroup: shop-shared
          - key: not valid
            value: x
      - type: pserv
        name: shop-search
        runtime: docker
        dockerfilePath: ./search/Dockerfile
        dockerContext: ./search
        scaling:
          minInstances: 1
          maxInstances: 3
    databases:
      - name: shop-db
        databaseName: shop
        user: shop
        postgresMajorVersion: "16"
        ipAllowList:
          - source: 198.51.100.0/24
            description: office
    envVarGroups:
      - name: shop-shared
        envVars:
          - key: SUPPORT_EMAIL
            value: help@acme.dev
    projects:
      - name: tools
        environments:
          - name: production
            services:
              - type: cron
                name: tools-report
                runtime: python
                schedule: "0 3 * * *"
                startCommand: python report.py
            databases:
              - name: tools-db
    YAML;

test('a Blueprint lists services, databases and groups, also inside projects', function (): void {
    $blueprint = RenderYaml::parse(RENDER_BLUEPRINT);

    expect(array_map(static fn (RenderYamlService $service): string => $service->name, $blueprint->services))->toBe(['shop-web', 'shop-search', 'tools-report'])
        ->and(array_map(static fn (RenderYamlDatabase $database): string => $database->name, $blueprint->databases))->toBe(['shop-db', 'tools-db'])
        ->and(array_keys($blueprint->groups))->toBe(['shop-shared'])
        ->and($blueprint->previews)->toBe('automatic');

    $web = $blueprint->service('shop-web');
    expect([$web?->type, $web?->runtime, $web?->buildCommand, $web?->startCommand, $web?->preDeployCommand, $web?->instances, $web?->healthCheckPath, $web?->diskPath, $web?->domains])
        ->toBe(['web', 'node', 'npm ci && npm run build', 'npm start', 'npm run migrate', 2, '/healthz', '/var/data/uploads', ['shop.acme.dev']])
        ->and($web?->groups())->toBe(['shop-shared'])
        ->and($blueprint->service('shop-search')?->autoscaling)->toBe(3)
        ->and($blueprint->service('tools-report')?->environment)->toBe('production')
        ->and($blueprint->service('tools-report')?->project)->toBe('tools')
        ->and($blueprint->database('shop-db')?->allowList)->toBe(['198.51.100.0/24'])
        ->and($blueprint->database('tools-db')?->allowList)->toBeNull();
});

test('variables say what they read', function (): void {
    $web = RenderYaml::parse(RENDER_BLUEPRINT)->service('shop-web');

    expect([$web?->variable('DATABASE_URL')?->fromDatabase, $web?->variable('DATABASE_URL')?->property])->toBe(['shop-db', 'connectionString'])
        ->and([$web?->variable('REDIS_URL')?->fromService, $web?->variable('REDIS_URL')?->fromServiceType])->toBe(['shop-cache', 'keyvalue'])
        ->and($web?->variable('SEARCH_HOST')?->property)->toBe('hostport')
        ->and($web?->variable('MEILI_KEY')?->envVarKey)->toBe('MEILI_MASTER_KEY')
        ->and($web?->variable('SESSION_SECRET')?->generated)->toBeTrue()
        ->and($web?->variable('STRIPE_KEY')?->prompted)->toBeTrue()
        ->and([$web?->variable('APP_ENV')?->value, $web?->variable('APP_ENV')?->previewValue])->toBe(['production', 'preview'])
        ->and($web?->variable('not valid'))->toBeNull();
});

test('Blueprint values never show up when it is dumped', function (): void {
    expect(print_r(RenderYaml::parse(RENDER_BLUEPRINT), true))->not->toContain('help@acme.dev');
});

test('a Blueprint refuses invalid YAML, PHP tags and too much', function (string $text): void {
    expect(fn (): RenderYaml => RenderYaml::parse($text))->toThrow(ConfigFileInvalid::class);
})->with([
    'invalid' => ["services:\n  - name: [\n"],
    'a list' => ["- name: a\n"],
    'a PHP constant' => ["services: !php/const PHP_VERSION\n"],
    'too large' => ['services: [{name: "'.str_repeat('a', RenderYaml::MAX_BYTES).'"}]'],
    'too deep' => [str_repeat('[', 40).str_repeat(']', 40)],
]);

test('at most 200 services are read', function (): void {
    $yaml = "services:\n".implode('', array_map(static fn (int $n): string => "  - name: s{$n}\n    type: worker\n", range(1, 210)));

    expect(RenderYaml::parse($yaml)->services)->toHaveCount(RenderYaml::MAX_SERVICES);
});
