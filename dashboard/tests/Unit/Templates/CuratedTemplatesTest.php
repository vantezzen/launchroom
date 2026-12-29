<?php

declare(strict_types=1);

use App\Data\Blueprints\BlueprintFirewallException;
use App\Data\Blueprints\BlueprintService;
use App\Data\Blueprints\ProjectBlueprint;
use App\Data\Templates\TemplateSummaryData;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\DatabaseEngine;
use App\Enums\HealthcheckType;
use App\Enums\ServiceKind;
use App\Services\Templates\TemplateCatalog;
use App\Support\Templates\TemplateCompiler;

/**
 * The curated apps of the 2026-12 catalog round (docs/17 §3.2): each one
 * compiles to the topology its upstream needs, with its secrets generated,
 * its databases managed and its first sign-in pointing at a real variable.
 */
function curatedBlueprint(string $id, array $inputs = []): ProjectBlueprint
{
    $template = resolve(TemplateCatalog::class)->template($id);

    expect($template)->not->toBeNull();

    return TemplateCompiler::compile($template, $inputs, resolve(DatabaseEngines::class))->blueprint;
}

/**
 * @return array<string, array{0: string, 1: bool}>
 */
function curatedVariables(BlueprintService $service): array
{
    $variables = [];

    foreach ($service->variables as $variable) {
        $variables[$variable->key] = [$variable->value, $variable->secret];
    }

    return $variables;
}

test('the curated apps are in the catalog with a picture of what they create', function (): void {
    $ids = array_map(static fn (TemplateSummaryData $summary): string => $summary->id, resolve(TemplateCatalog::class)->summaries());

    expect($ids)->toContain('appwrite', 'anubis', 'appsmith', 'elasticsearch', 'glitchtip', 'grafana', 'keycloak', 'langfuse', 'nextcloud', 'odoo', 'prometheus', 'rabbitmq');
});

test('a first sign-in names a variable the template generates', function (string $id, array $inputs): void {
    $template = resolve(TemplateCatalog::class)->template($id);
    $blueprint = curatedBlueprint($id, $inputs);
    $variable = $template?->signIn?->passwordVariable;
    $found = array_filter($blueprint->services, static fn (BlueprintService $service): bool => array_key_exists((string) $variable, curatedVariables($service)));

    expect($variable)->not->toBeNull()
        ->and($found)->not->toBeEmpty();
})->with([
    ['grafana', []],
    ['rabbitmq', []],
    ['nextcloud', []],
    ['keycloak', []],
    ['odoo', []],
    ['elasticsearch', []],
]);

test('Langfuse runs its web app and worker on managed Postgres, ClickHouse and Redis with S3 storage beside them', function (): void {
    $blueprint = curatedBlueprint('langfuse', ['email' => 'owner@example.com']);
    $web = curatedVariables($blueprint->service('langfuse'));
    $worker = curatedVariables($blueprint->service('worker'));

    expect($blueprint->service('db')->database?->engine)->toBe(DatabaseEngine::Postgres)
        ->and($blueprint->service('events')->database?->engine)->toBe(DatabaseEngine::ClickHouse)
        ->and($blueprint->service('cache')->database?->engine)->toBe(DatabaseEngine::Redis)
        ->and($blueprint->service('langfuse')->public)->toBeTrue()
        ->and($blueprint->service('worker')->public)->toBeFalse()
        ->and($web['ENCRYPTION_KEY'])->toBe(['${{ secret(32, "hex") }}', true])
        ->and($web['CLICKHOUSE_MIGRATION_URL'][0])->toBe('clickhouse://${{events.CLICKHOUSE_HOST}}:${{events.CLICKHOUSE_NATIVE_PORT}}')
        ->and($web['CLICKHOUSE_CLUSTER_ENABLED'][0])->toBe('false')
        ->and($web['LANGFUSE_INIT_USER_EMAIL'][0])->toBe('owner@example.com')
        ->and($web['LANGFUSE_S3_EVENT_UPLOAD_SECRET_ACCESS_KEY'][0])->toBe('${{storage.ROOT_SECRET_KEY}}')
        ->and($worker['ENCRYPTION_KEY'][0])->toBe('${{langfuse.ENCRYPTION_KEY}}')
        ->and($worker['SALT'][0])->toBe('${{langfuse.SALT}}')
        ->and($blueprint->service('storage')->entrypoint)->toBe(['sh', '-c', 'mkdir -p /data/langfuse && exec versitygw --port :7070 posix /data']);
});

test('Appwrite routes one address to its console, API and realtime, without the Docker socket', function (): void {
    $blueprint = curatedBlueprint('appwrite');
    $router = $blueprint->service('appwrite');
    $realtime = curatedVariables($blueprint->service('realtime'));
    $worker = curatedVariables($blueprint->service('worker'));
    $api = curatedVariables($blueprint->service('api'));

    $public = array_values(array_filter($blueprint->services, static fn (BlueprintService $service): bool => $service->public));

    expect(array_map(static fn (BlueprintService $service): string => $service->key, $public))->toBe(['appwrite'])
        ->and($router->files[0]->path)->toBe('/etc/nginx/templates/default.conf.template')
        ->and($router->files[0]->content)->toContain('proxy_pass $realtime;', 'set $api http://${API_HOST}:80;')
        ->and(curatedVariables($router)['API_HOST'][0])->toBe('${{api.PRIVATE_HOST}}')
        ->and($api['_APP_OPENSSL_KEY_V1'])->toBe(['${{ secret(32, "hex") }}', true])
        ->and($realtime['_APP_OPENSSL_KEY_V1'][0])->toBe('${{api._APP_OPENSSL_KEY_V1}}')
        ->and($worker['_APP_OPENSSL_KEY_V1'][0])->toBe('${{api._APP_OPENSSL_KEY_V1}}')
        ->and($worker['_APP_STORAGE_LIMIT'][0])->toBe('30000000')
        ->and($blueprint->service('worker')->entrypoint)->toBe(['worker'])
        ->and($blueprint->service('db')->database?->flavour?->value)->toBe('pgvector')
        ->and(json_encode($blueprint->toArray()))->not->toContain('docker.sock');
});

test('Grafana keeps its data in Postgres; Prometheus scrapes itself and offers its address to connections', function (): void {
    $grafana = curatedBlueprint('grafana');
    $prometheus = curatedBlueprint('prometheus')->service('prometheus');

    expect(curatedVariables($grafana->service('grafana'))['GF_DATABASE_TYPE'][0])->toBe('postgres')
        ->and(curatedVariables($grafana->service('grafana'))['GF_SECURITY_ADMIN_PASSWORD'][1])->toBeTrue()
        ->and($prometheus->files[0]->path)->toBe('/etc/prometheus/prometheus.yml')
        ->and($prometheus->files[0]->content)->toContain("targets: ['localhost:9090']")
        ->and($prometheus->provides[0]->key)->toBe('PROMETHEUS_URL')
        ->and($prometheus->volumes)->toBe(['/prometheus']);
});

test('RabbitMQ keeps its data across host names and hands connected apps an AMQP URL', function (): void {
    $rabbit = curatedBlueprint('rabbitmq')->service('rabbitmq');
    $variables = curatedVariables($rabbit);

    expect($variables['RABBITMQ_NODENAME'][0])->toBe('rabbit@localhost')
        ->and($variables['RABBITMQ_URL'][0])->toBe('amqp://${{RABBITMQ_DEFAULT_USER}}:${{RABBITMQ_DEFAULT_PASS}}@${{PRIVATE_HOST}}:5672')
        ->and($rabbit->provides[0]->key)->toBe('RABBITMQ_URL')
        ->and($rabbit->files[0]->content)->toContain('total_memory_available_override_value = 1GiB')
        ->and($rabbit->port)->toBe(15672);
});

test('Anubis proxies to the service the user names, with a stable signing key', function (): void {
    $anubis = curatedBlueprint('anubis', ['target' => 'http://web:3000'])->service('anubis');
    $variables = curatedVariables($anubis);

    expect($variables['TARGET'][0])->toBe('http://web:3000')
        ->and($variables['ED25519_PRIVATE_KEY_HEX'])->toBe(['${{ secret(32, "hex") }}', true])
        // Its health endpoint is on its metrics port (D137), not the proxy's.
        ->and($anubis->healthcheck?->type)->toBe(HealthcheckType::Http)
        ->and($anubis->healthcheck?->path)->toBe('/healthz')
        ->and($anubis->healthcheck?->port)->toBe(9090)
        ->and($anubis->port)->toBe(8923)
        ->and($anubis->kind)->toBe(ServiceKind::Image);
});

test('Nextcloud and Odoo get their managed databases; Elasticsearch stays private behind Kibana', function (): void {
    $nextcloud = curatedBlueprint('nextcloud');
    $odoo = curatedBlueprint('odoo');
    $elastic = curatedBlueprint('elasticsearch');

    expect(curatedVariables($nextcloud->service('nextcloud'))['REDIS_HOST'][0])->toBe('${{cache.REDIS_HOST}}')
        ->and($nextcloud->service('cache')->database?->engine)->toBe(DatabaseEngine::Valkey)
        ->and(curatedVariables($odoo->service('odoo'))['PGHOST'][0])->toBe('${{db.PGHOST}}')
        ->and($odoo->service('odoo')->startCommand[2] ?? '')->toContain('-i base --stop-after-init', '--no-database-list')
        ->and($elastic->service('elasticsearch')->public)->toBeFalse()
        ->and($elastic->service('kibana')->public)->toBeTrue()
        ->and(curatedVariables($elastic->service('kibana'))['KIBANA_ELASTIC_PASSWORD'][0])->toBe('${{elasticsearch.ELASTIC_PASSWORD}}');
});

test('Keycloak is ready when its management port says so (D137)', function (): void {
    $keycloak = curatedBlueprint('keycloak')->service('keycloak');

    expect($keycloak->healthcheck?->type)->toBe(HealthcheckType::Http)
        ->and($keycloak->healthcheck?->path)->toBe('/health/ready')
        ->and($keycloak->healthcheck?->port)->toBe(9000)
        ->and($keycloak->port)->toBe(8080)
        ->and(curatedVariables($keycloak)['KC_HEALTH_ENABLED'][0])->toBe('true')
        // The management port never gets a domain.
        ->and($keycloak->privatePorts)->toBe([]);
});

test('RabbitMQ declares AMQP as a private port next to its management UI (D137)', function (): void {
    $rabbit = curatedBlueprint('rabbitmq')->service('rabbitmq');

    expect($rabbit->port)->toBe(15672)
        ->and($rabbit->public)->toBeTrue()
        ->and($rabbit->privatePorts)->toBe([5672]);
});

test('Nextcloud brings the two WebDAV firewall exceptions under /remote.php/ (D137, D138)', function (): void {
    $nextcloud = curatedBlueprint('nextcloud')->service('nextcloud');

    // Binary uploads are raw bodies since D138: the missing content type
    // rules (920340, 920640) no longer fire on a PUT without a type.
    expect(array_map(static fn (BlueprintFirewallException $x): array => [$x->rule, $x->path], $nextcloud->firewallExceptions))->toBe([
        [911100, '/remote.php/'],
        [921150, '/remote.php/'],
    ]);
});

test('Gitea turns off the rule against file names in addresses, for package.json in a repository (D188)', function (): void {
    $gitea = curatedBlueprint('gitea')->service('gitea');

    expect(array_map(static fn (BlueprintFirewallException $x): array => [$x->rule, $x->path], $gitea->firewallExceptions))->toBe([[930130, '/']]);
});

test('GlitchTip leaves only the content of error reports uninspected (D190)', function (): void {
    $glitchtip = curatedBlueprint('glitchtip')->service('glitchtip');

    expect(array_map(static fn (BlueprintFirewallException $x): array => [$x->rule, $x->path], $glitchtip->firewallExceptions))->toBe([[null, '/api/*/envelope/']]);
});

test('Langfuse sizes its ClickHouse and Plausible gets more than the default (D137)', function (): void {
    $events = curatedBlueprint('langfuse', ['email' => 'admin@example.com'])->service('events');
    $plausible = curatedBlueprint('plausible')->service('events');

    expect($events->kind)->toBe(ServiceKind::Database)
        ->and($events->scaling?->memoryMb)->toBe(4096)
        ->and($events->scaling?->cpus)->toBe(2.0)
        ->and($events->scaling?->replicas)->toBeNull()
        ->and($plausible->scaling?->memoryMb)->toBe(1024);
});

test('GlitchTip runs as one service on managed Postgres, closes sign-up after the first account and leaves email off (D183)', function (): void {
    $blueprint = curatedBlueprint('glitchtip');
    $service = $blueprint->service('glitchtip');
    $variables = curatedVariables($service);

    expect($blueprint->services)->toHaveCount(2)
        ->and($blueprint->service('db')->database?->engine)->toBe(DatabaseEngine::Postgres)
        ->and($service->public)->toBeTrue()
        ->and($service->healthcheck?->path)->toBe('/_health/')
        ->and($variables['SECRET_KEY'])->toBe(['${{ secret(32, "hex") }}', true])
        ->and($variables['GLITCHTIP_DOMAIN'][0])->toBe('${{PUBLIC_URL}}')
        ->and($variables['ENABLE_USER_REGISTRATION'][0])->toBe('False')
        // Unset would mean redis://redis:6379.
        ->and($variables['VALKEY_URL'][0])->toBe('')
        // Any EMAIL_ variable, also an empty one, turns GlitchTip's email on.
        ->and(array_filter(array_keys($variables), static fn (string $key): bool => str_starts_with($key, 'EMAIL_')))->toBe([]);
});
