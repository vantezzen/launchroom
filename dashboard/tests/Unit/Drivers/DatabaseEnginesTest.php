<?php

declare(strict_types=1);

use App\Data\Services\DatabaseSource;
use App\Drivers\DatabaseEngines\ConnectionPart;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\ConnectionStyle;
use App\Enums\DatabaseEngine;
use App\Enums\DatabaseFlavour;
use App\Enums\HealthcheckType;
use App\Enums\VariableType;
use App\Support\Images\ImageReference;
use App\Support\Variables\GeneratedValues;
use App\Support\Variables\VariableReferences;
use App\Support\Variables\VariableResolver;

test('every engine has digest-pinned images for its versions, a TCP probe and allowed capabilities', function (DatabaseEngine $engine): void {
    $driver = DatabaseEngines::fromConfig()->for($engine);

    expect($driver->defaultVersion())->toBe($driver->versions()[0])
        // Meilisearch answers /health over HTTP and exits on SIGINT as PID 1 (D161).
        ->and($driver->health()->type)->toBe($engine === DatabaseEngine::Meilisearch ? HealthcheckType::Http : HealthcheckType::Tcp)
        ->and(array_diff($driver->capabilities(), ['NET_BIND_SERVICE', 'CHOWN', 'SETUID', 'SETGID', 'DAC_OVERRIDE', 'FOWNER']))->toBe([])
        ->and($driver->stopSignal())->toBe(in_array($engine, [DatabaseEngine::Postgres, DatabaseEngine::Meilisearch], true) ? 'SIGINT' : 'SIGTERM')
        ->and($driver->stopTimeout())->toBe('60s');

    foreach ($driver->versions() as $version) {
        expect($driver->image($version)->isPinned())->toBeTrue()
            ->and($driver->image($version)->mirrored('127.0.0.1:5000/mirror'))->toMatch('/^127\.0\.0\.1:5000\/mirror\/docker\.io\/[a-z0-9\/._-]+@sha256:[a-f0-9]{64}$/');
    }
})->with(DatabaseEngine::cases());

test('postgres 18 mounts the parent of its versioned PGDATA', function (): void {
    $postgres = DatabaseEngines::fromConfig()->for(DatabaseEngine::Postgres);

    expect($postgres->volumeMountPath('18'))->toBe('/var/lib/postgresql')
        ->and($postgres->dataDirectory('18'))->toBe('/var/lib/postgresql/18/docker')
        ->and($postgres->volumeMountPath('17'))->toBe('/var/lib/postgresql/data')
        ->and($postgres->dataDirectory('17'))->toBe('/var/lib/postgresql/data')
        ->and($postgres->port())->toBe(5432);
});

test('generated credentials are long, URL-safe secrets, and exported variables resolve', function (DatabaseEngine $engine): void {
    $driver = DatabaseEngines::fromConfig()->for($engine);
    $values = ['PRIVATE_HOST' => 'db'];
    $secrets = 0;

    foreach ($driver->variables() as $variable) {
        expect(VariableReferences::invalid($variable->value))->toBe([]);
        $value = GeneratedValues::evaluate($variable->value, static fn (string $key): ?string => $values[$key] ?? null);

        if ($variable->type === VariableType::Secret) {
            $secrets++;
            expect($value)->toMatch('/^[A-Za-z0-9_-]{32,}$/');
        }

        $values[$variable->key] = $value;
    }

    $resolved = new VariableResolver(['db' => $values])->resolve('db');

    expect($secrets)->toBeGreaterThan(0);

    foreach ($driver->exportedKeys() as $key) {
        expect($resolved->get($key))->not->toBeNull($key);
    }
})->with(DatabaseEngine::cases());

test('connection variables are references to the provider, per framework style', function (): void {
    $postgres = DatabaseEngines::fromConfig()->for(DatabaseEngine::Postgres);

    expect($postgres->connectionVariables(ConnectionStyle::Url, 'db'))->toBe(['DATABASE_URL' => '${{db.DATABASE_URL}}'])
        ->and($postgres->connectionVariables(ConnectionStyle::Laravel, 'db'))->toMatchArray(['DB_CONNECTION' => 'pgsql', 'DB_HOST' => '${{db.PGHOST}}', 'DB_PASSWORD' => '${{db.PGPASSWORD}}'])
        ->and(DatabaseEngines::fromConfig()->for(DatabaseEngine::Redis)->connectionVariables(ConnectionStyle::Url, 'cache'))->toBe(['REDIS_URL' => '${{cache.REDIS_URL}}']);
});

test('MySQL keeps its variables; MariaDB has its own names and a mysql:// URL every client reads (D135)', function (): void {
    $engines = DatabaseEngines::fromConfig();
    $mysql = $engines->for(DatabaseEngine::MySql);
    $maria = $engines->for(DatabaseEngine::MariaDb);
    $keys = static fn ($driver): array => array_map(static fn ($variable): string => $variable->key, $driver->variables());
    $url = static fn ($driver): string => collect($driver->variables())->firstWhere('key', 'DATABASE_URL')->value;

    expect($keys($mysql))->toBe(['MYSQL_USER', 'MYSQL_PASSWORD', 'MYSQL_ROOT_PASSWORD', 'MYSQL_DATABASE', 'MYSQLHOST', 'MYSQLPORT', 'DATABASE_URL'])
        ->and($url($mysql))->toBe('mysql://${{MYSQL_USER}}:${{MYSQL_PASSWORD}}@${{PRIVATE_HOST}}:3306/${{MYSQL_DATABASE}}')
        ->and($mysql->connectionVariables(ConnectionStyle::Laravel, 'db'))->toBe([
            'DB_CONNECTION' => 'mysql', 'DB_HOST' => '${{db.MYSQLHOST}}', 'DB_PORT' => '${{db.MYSQLPORT}}',
            'DB_DATABASE' => '${{db.MYSQL_DATABASE}}', 'DB_USERNAME' => '${{db.MYSQL_USER}}', 'DB_PASSWORD' => '${{db.MYSQL_PASSWORD}}',
        ])
        ->and($mysql->connectionVariables(ConnectionStyle::Parts, 'db'))->toHaveKeys(['MYSQL_HOST', 'MYSQL_PORT', 'MYSQL_USER', 'MYSQL_PASSWORD', 'MYSQL_DATABASE'])
        ->and($keys($maria))->toBe(['MARIADB_USER', 'MARIADB_PASSWORD', 'MARIADB_ROOT_PASSWORD', 'MARIADB_DATABASE', 'MARIADB_HOST', 'MARIADB_PORT', 'MARIADB_AUTO_UPGRADE', 'DATABASE_URL'])
        ->and($url($maria))->toBe('mysql://${{MARIADB_USER}}:${{MARIADB_PASSWORD}}@${{PRIVATE_HOST}}:3306/${{MARIADB_DATABASE}}')
        ->and($maria->connectionVariables(ConnectionStyle::Laravel, 'db'))->toMatchArray(['DB_CONNECTION' => 'mysql', 'DB_HOST' => '${{db.MARIADB_HOST}}', 'DB_PASSWORD' => '${{db.MARIADB_PASSWORD}}'])
        ->and($maria->connectionVariables(ConnectionStyle::Parts, 'db'))->toBe([
            'MARIADB_HOST' => '${{db.MARIADB_HOST}}', 'MARIADB_PORT' => '${{db.MARIADB_PORT}}', 'MARIADB_USER' => '${{db.MARIADB_USER}}',
            'MARIADB_PASSWORD' => '${{db.MARIADB_PASSWORD}}', 'MARIADB_DATABASE' => '${{db.MARIADB_DATABASE}}',
        ])
        ->and($maria->versions())->toBe(['12.3', '11.8', '11.4'])
        ->and($maria->volumeMountPath('12.3'))->toBe('/var/lib/mysql')
        ->and($maria->importFormat()->urlSchemes)->toBe(['mariadb', 'mysql']);
});

test('redis-compatible engines never put the password in argv', function (DatabaseEngine $engine): void {
    $args = DatabaseEngines::fromConfig()->for($engine)->args('8') ?? [];

    expect(implode(' ', $args))->toContain('$REDIS_PASSWORD')
        ->and(implode(' ', $args))->toContain('docker-entrypoint.sh');
})->with([DatabaseEngine::Redis, DatabaseEngine::Valkey]);

test('unknown versions are refused', function (): void {
    expect(fn (): ImageReference => DatabaseEngines::fromConfig()->for(DatabaseEngine::Postgres)->image('9'))->toThrow(InvalidArgumentException::class);
});

test('each engine states what it can do (docs/14 §7, §10, §12; docs/08 §15)', function (): void {
    $engines = DatabaseEngines::fromConfig();
    $matrix = [];

    foreach (DatabaseEngine::cases() as $engine) {
        $driver = $engines->for($engine);
        $matrix[$engine->value] = [
            'import' => $driver->importFormat()?->formats,
            'restore' => $driver->restorable(),
            'pitr' => $driver->pointInTimeRecoveryFrom(),
            'access' => $driver->remoteAccess()?->value,
            'client' => $driver->client(),
            'export' => $driver->exportFileExtension(),
            'php' => $driver->phpExtension(),
        ];
    }

    expect($matrix)->toBe([
        'postgres' => ['import' => ['postgres_custom', 'postgres_sql'], 'restore' => true, 'pitr' => 15, 'access' => 'postgres', 'client' => 'psql', 'export' => 'dump', 'php' => 'pdo_pgsql'],
        // launchroomd gzips MySQL exports (backup.exportFormat).
        'mysql' => ['import' => ['mysql_sql'], 'restore' => true, 'pitr' => null, 'access' => null, 'client' => 'mysql', 'export' => 'sql.gz', 'php' => 'pdo_mysql'],
        'mariadb' => ['import' => ['mysql_sql'], 'restore' => true, 'pitr' => null, 'access' => null, 'client' => 'mariadb', 'export' => 'sql.gz', 'php' => 'pdo_mysql'],
        'redis' => ['import' => ['redis_rdb'], 'restore' => true, 'pitr' => null, 'access' => 'redis', 'client' => 'redis-cli', 'export' => 'rdb', 'php' => 'redis'],
        'valkey' => ['import' => ['redis_rdb'], 'restore' => true, 'pitr' => null, 'access' => 'redis', 'client' => 'valkey-cli', 'export' => 'rdb', 'php' => 'redis'],
        'mongodb' => ['import' => ['mongodb_archive'], 'restore' => true, 'pitr' => null, 'access' => null, 'client' => null, 'export' => 'archive', 'php' => 'mongodb'],
        'clickhouse' => ['import' => null, 'restore' => true, 'pitr' => null, 'access' => null, 'client' => null, 'export' => 'zip', 'php' => null],
        'meilisearch' => ['import' => ['meilisearch_dump'], 'restore' => true, 'pitr' => null, 'access' => null, 'client' => null, 'export' => 'dump', 'php' => null],
    ]);
});

test('MySQL runs without the performance schema, which takes half of its memory (D194)', function (): void {
    $engines = DatabaseEngines::fromConfig();

    expect($engines->for(DatabaseEngine::MySql)->args('9.7'))->toBe(['mysqld', '--performance-schema=OFF'])
        ->and($engines->for(DatabaseEngine::MariaDb)->args('12.3'))->toBeNull();
});

test('every connection part an engine exports is one of its exported variables', function (DatabaseEngine $engine): void {
    $driver = DatabaseEngines::fromConfig()->for($engine);

    foreach (ConnectionPart::cases() as $part) {
        $key = $driver->exportedKey($part);
        expect($key === null || in_array($key, $driver->exportedKeys(), true))->toBeTrue("{$engine->value} {$part->value}");
    }

    expect($driver->exportedKey(ConnectionPart::Url))->not->toBeNull()
        ->and($driver->exportedKey(ConnectionPart::Host))->not->toBeNull()
        ->and($driver->exportedKey(ConnectionPart::Password))->not->toBeNull();

    foreach (array_keys($driver->imageEnvAliases()) as $part) {
        expect($driver->exportedKey(ConnectionPart::from($part)))->not->toBeNull();
    }
})->with(DatabaseEngine::cases());

test('import majors follow each engine\'s numbering', function (): void {
    $postgres = DatabaseEngines::fromConfig()->for(DatabaseEngine::Postgres)->importFormat();
    $mysql = DatabaseEngines::fromConfig()->for(DatabaseEngine::MySql)->importFormat();

    expect($postgres?->major('17.2'))->toBe('17')
        ->and($postgres?->major('9.6.24'))->toBe('9.6')
        ->and($mysql?->major('8.4.1'))->toBe('8.4');
});

test('Postgres flavours have digest-pinned images for their versions, offered beside the plain engine (D132)', function (DatabaseFlavour $flavour): void {
    $engines = DatabaseEngines::fromConfig();
    $versions = $engines->versions(DatabaseEngine::Postgres, $flavour);

    expect($versions)->not->toBe([])
        ->and(array_diff($versions, $engines->versions(DatabaseEngine::Postgres)))->toBe([]);

    foreach ($versions as $version) {
        $image = $engines->image(new DatabaseSource(DatabaseEngine::Postgres, $version, $flavour));
        expect($image->isPinned())->toBeTrue()
            ->and($image->canonical())->not->toBe($engines->for(DatabaseEngine::Postgres)->image($version)->canonical());
    }

    $option = collect($engines->options())->firstWhere('engine', DatabaseEngine::Postgres);
    expect(collect($option->flavours)->pluck('flavour')->all())->toContain($flavour)
        ->and(collect($engines->options())->firstWhere('engine', DatabaseEngine::MySql)->flavours)->toBe([]);
})->with([DatabaseFlavour::Pgvector, DatabaseFlavour::Postgis]);

test('the cache flavour runs Valkey’s own image with cache settings and isn’t offered in Add database (D155)', function (): void {
    $engines = DatabaseEngines::fromConfig();
    $source = new DatabaseSource(DatabaseEngine::Valkey, $engines->for(DatabaseEngine::Valkey)->defaultVersion(), DatabaseFlavour::Cache);

    expect($engines->versions(DatabaseEngine::Valkey, DatabaseFlavour::Cache))->toBe($engines->versions(DatabaseEngine::Valkey))
        ->and($engines->versions(DatabaseEngine::Postgres, DatabaseFlavour::Cache))->toBe([])
        ->and($engines->image($source)->canonical())->toBe($engines->for(DatabaseEngine::Valkey)->image($source->version)->canonical())
        ->and(implode(' ', $engines->startCommand($source) ?? []))->toContain('--maxmemory 64mb --maxmemory-policy allkeys-lru --save \'\' --appendonly no')
        ->and(implode(' ', $engines->startCommand(new DatabaseSource(DatabaseEngine::Valkey, $source->version)) ?? []))->toContain('--appendonly yes')
        ->and($source->label())->toBe("Valkey {$source->version} cache")
        ->and(collect($engines->options())->firstWhere('engine', DatabaseEngine::Valkey)->flavours)->toBe([]);
});

test('a plain database source keeps its stored shape and a flavoured one names its flavour', function (): void {
    expect(new DatabaseSource(DatabaseEngine::Postgres, '17')->toArray())->toBe(['engine' => 'postgres', 'version' => '17'])
        ->and(new DatabaseSource(DatabaseEngine::Postgres, '17', DatabaseFlavour::Pgvector)->toArray())->toBe(['engine' => 'postgres', 'version' => '17', 'flavour' => 'pgvector'])
        ->and(new DatabaseSource(DatabaseEngine::Postgres, '17', DatabaseFlavour::Postgis)->label())->toBe('PostgreSQL 17 with PostGIS')
        ->and(fn (): ImageReference => DatabaseEngines::fromConfig()->image(new DatabaseSource(DatabaseEngine::MySql, '8.4', DatabaseFlavour::Pgvector)))->toThrow(InvalidArgumentException::class);
});
