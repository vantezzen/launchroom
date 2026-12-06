<?php

declare(strict_types=1);

use App\Data\Templates\TemplateSummaryData;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\ServiceKind;
use App\Services\Templates\TemplateCatalog;
use App\Support\Compose\ComposeTranslation;
use App\Support\Git\PublicRepositoryUrl;
use App\Support\Templates\TemplateCompiler;
use App\Support\Templates\TemplateDefinition;
use App\Support\Templates\TemplateInvalid;

function tplEngines(): DatabaseEngines
{
    return resolve(DatabaseEngines::class);
}

function tplParse(string $yaml, string $id = 'demo'): TemplateDefinition
{
    return TemplateCompiler::parse($yaml, $id);
}

const TPL_DEMO = <<<'YAML'
schema: launchroom.template/v1
id: demo
name: Demo
tagline: A demo.
description: A demo template.
category: analytics
logo: umami
inputs:
  - {id: domain, label: Domain, type: domain, optional: true}
  - {id: email, label: Admin email, type: email}
services:
  web:
    image: ghcr.io/umami-software/umami:3.4.0@sha256:85909afc45bdcda1917394594a087421fdbb05610fded0fa9f6fb861abb2f367
    ports: ["3000"]
    environment:
      DATABASE_URL: ${service.db.url}
      DB_HOST: ${service.db.host}:${service.db.port}
      SECRET: ${generate:password:40}
      KEY: ${generate:base64:32}
      ID: ${generate:uuid}
      ADMIN: ${input.email}
      URL: ${self.public_url}
    depends_on: [db]
    x-launchroom: {name: Web, logo: umami, domain: "${input.domain}"}
  db:
    x-launchroom: {name: Postgres, database: {engine: postgres, version: "17"}}
YAML;

test('every shipped template is valid (make lint-templates)', function (): void {
    $results = resolve(TemplateCatalog::class)->lint();

    expect($results)->not->toBeEmpty()
        ->and(array_filter($results))->toBe([]);
});

test('the catalog lists every template with a picture of what it creates', function (): void {
    $summaries = resolve(TemplateCatalog::class)->summaries();
    $ids = array_map(static fn (TemplateSummaryData $summary): string => $summary->id, $summaries);

    expect($ids)->toContain('umami', 'uptime-kuma', 'n8n', 'ghost', 'gitea', 'versitygw', 'meilisearch', 'pocketbase', 'metabase', 'plausible', 'nextjs-postgres', 'laravel-mysql-redis', 'django-postgres-celery', 'rails-postgres-sidekiq', 'wordpress')
        ->and($ids[0])->toBe('django-postgres-celery');

    foreach ($summaries as $summary) {
        expect($summary->preview->services)->not->toBeEmpty()
            ->and(json_encode($summary->toArray()))->not->toContain('secret(');
    }
});

test('expressions become generators and references', function (): void {
    $blueprint = TemplateCompiler::compile(tplParse(TPL_DEMO), ['email' => 'ops@example.com', 'domain' => 'Stats.Example.com'], tplEngines())->blueprint;
    $web = $blueprint->service('web');
    $variables = [];

    foreach ($web->variables as $variable) {
        $variables[$variable->key] = [$variable->value, $variable->secret];
    }

    expect($variables)->toBe([
        'DATABASE_URL' => ['${{db.DATABASE_URL}}', false],
        'DB_HOST' => ['${{db.PGHOST}}:${{db.PGPORT}}', false],
        'SECRET' => ['${{ secret(40) }}', true],
        'KEY' => ['${{ secret(32, "base64") }}', true],
        'ID' => ['${{ uuid() }}', true],
        'ADMIN' => ['ops@example.com', false],
        'URL' => ['${{PUBLIC_URL}}', false],
    ])
        ->and($web->name)->toBe('Web')
        ->and($web->domain)->toBe('stats.example.com')
        ->and($blueprint->service('db')->kind)->toBe(ServiceKind::Database)
        ->and($blueprint->service('db')->name)->toBe('Postgres');
});

test('inputs are validated by type', function (array $inputs, string $problem): void {
    expect(fn (): ComposeTranslation => TemplateCompiler::compile(tplParse(TPL_DEMO), $inputs, tplEngines()))->toThrow(TemplateInvalid::class, $problem);
})->with([
    [[], 'Admin email is required'],
    [['email' => 'not-an-email'], 'enter an email address'],
    [['email' => 'a@b.co', 'domain' => 'under_score.example.com'], 'enter a domain'],
]);

test('templates that the allow-list wouldn’t run are invalid', function (string $from, string $to, string $problem): void {
    $problems = TemplateCompiler::lint(tplParse(str_replace($from, $to, TPL_DEMO)), tplEngines());

    expect(implode("\n", $problems))->toContain($problem);
})->with([
    'unpinned image' => ['@sha256:85909afc45bdcda1917394594a087421fdbb05610fded0fa9f6fb861abb2f367', '', 'pinned by digest'],
    'refused key' => ['    depends_on: [db]', "    depends_on: [db]\n    privileged: true", 'privileged is refused'],
    'ignored key' => ['    depends_on: [db]', "    depends_on: [db]\n    restart: always", 'always restarts'],
    'unknown expression' => ['${generate:uuid}', '${generate:nonsense}', 'isn’t a template expression'],
    'unknown service' => ['${service.db.url}', '${service.cache.url}', 'isn’t a template expression'],
    'expression in a command' => ['    depends_on: [db]', "    depends_on: [db]\n    command: [\"run\", \"\${generate:password:20}\"]", 'only allowed in environment values'],
    'unknown logo' => ['logo: umami', 'logo: brandnew', 'isn’t a known glyph'],
    'unused input' => ['ADMIN: ${input.email}', 'ADMIN: x', 'never used'],
]);

test('the file must follow the schema', function (string $from, string $to, string $problem): void {
    expect(fn (): TemplateDefinition => tplParse(str_replace($from, $to, TPL_DEMO)))->toThrow(TemplateInvalid::class, $problem);
})->with([
    ['schema: launchroom.template/v1', 'schema: other', 'schema must be'],
    ['id: demo', 'id: other', 'id must be'],
    ['category: analytics', 'category: games', 'Unknown category'],
    ['tagline: A demo.', 'slogan: A demo.', 'Unknown key'],
    ['category: analytics', "category: analytics\nrepositories: [https://github.com/Acme/App.git]", 'repositories.0 must be a canonical'],
    ['category: analytics', "category: analytics\nrepositories: [http://github.com/acme/app]", 'repositories.0 must be a canonical'],
    ['category: analytics', 'category: analytics'."\nrepositories: https://github.com/acme/app", 'repositories must be a list'],
    ['category: analytics', "category: analytics\nstarter: https://github.com/Acme/App.git", 'starter must be a canonical'],
    ['category: analytics', "category: analytics\nstarter: https://github.com/acme/app", 'starter only applies to templates with a repository input'],
    ['category: analytics', "category: analytics\nsignIn: {user: admin}", 'signIn needs a user and either'],
    ['category: analytics', "category: analytics\nsignIn: {user: admin, password: a, passwordVariable: B}", 'signIn needs a user and either'],
    ['category: analytics', "category: analytics\nsignIn: {user: 'two words', password: a}", 'signIn needs a user and either'],
    ['category: analytics', "category: analytics\nsignIn: {user: admin, passwordVariable: 'not-a-key'}", 'signIn needs a user and either'],
]);

test('a template says how to sign in the first time, as data instead of prose (U27)', function (): void {
    $summaries = collect(resolve(TemplateCatalog::class)->summaries());
    $umami = $summaries->firstWhere('id', 'umami');
    $listmonk = $summaries->firstWhere('id', 'listmonk');

    expect($umami?->signIn?->user)->toBe('admin')
        ->and($umami?->signIn?->password)->toBe('umami')
        ->and($umami?->description)->not->toContain('admin')
        ->and($listmonk?->signIn?->passwordVariable)->toBe('LISTMONK_ADMIN_PASSWORD')
        ->and($listmonk?->signIn?->password)->toBeNull()
        ->and($summaries->firstWhere('id', 'ghost')?->signIn)->toBeNull()
        ->and(tplParse(str_replace('category: analytics', "category: analytics\nsignIn: {user: admin, password: umami}", TPL_DEMO))->signIn?->password)->toBe('umami');
});

test('stacks can name a public starter repository to deploy without your own code', function (): void {
    $summary = collect(resolve(TemplateCatalog::class)->summaries())->firstWhere('id', 'laravel-mysql-redis');

    expect($summary)->toBeInstanceOf(TemplateSummaryData::class)
        ->and($summary->needsRepository)->toBeTrue()
        ->and($summary->starter)->toBe('https://github.com/laravel/laravel')
        ->and(collect(resolve(TemplateCatalog::class)->summaries())->firstWhere('id', 'umami')?->starter)->toBeNull();
});

test('a template names its upstream repositories, matched however the URL is pasted (D70)', function (): void {
    $template = tplParse(str_replace('category: analytics', "category: analytics\nrepositories: [https://github.com/acme/demo, https://codeberg.org/acme/demo]", TPL_DEMO));
    $catalog = resolve(TemplateCatalog::class);

    expect($template->repositories)->toBe(['https://github.com/acme/demo', 'https://codeberg.org/acme/demo'])
        ->and($catalog->forRepository(PublicRepositoryUrl::parse('https://www.github.com/Umami-Software/Umami.git/'))?->id)->toBe('umami')
        ->and($catalog->forRepository(PublicRepositoryUrl::parse('github.com/plausible/analytics/tree/master'))?->id)->toBe('plausible')
        ->and($catalog->forRepository(PublicRepositoryUrl::parse('github.com/acme/shop')))->toBeNull();
});
