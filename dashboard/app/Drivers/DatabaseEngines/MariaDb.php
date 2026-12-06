<?php

declare(strict_types=1);

namespace App\Drivers\DatabaseEngines;

use App\Enums\DatabaseEngine;

/**
 * MariaDB as its own engine (D135): the official mariadb image, its own
 * client and mariadb-dump, MARIADB_* env names. MySQL dumps don't restore
 * into it and its dumps don't restore into MySQL (collations like
 * utf8mb4_uca1400_ai_ci exist only here).
 */
final readonly class MariaDb extends MySqlCompatible
{
    public function engine(): DatabaseEngine
    {
        return DatabaseEngine::MariaDb;
    }

    public function imageEnvAliases(): array
    {
        return [
            'user' => ['MARIADB_USER', 'MYSQL_USER'],
            'password' => ['MARIADB_PASSWORD', 'MYSQL_PASSWORD', 'MARIADB_ROOT_PASSWORD', 'MYSQL_ROOT_PASSWORD'],
            'database' => ['MARIADB_DATABASE', 'MYSQL_DATABASE'],
        ];
    }

    public function client(): string
    {
        return 'mariadb';
    }

    public function importFormat(): DumpImport
    {
        return new DumpImport(
            engine: $this->engine(),
            formats: ['mysql_sql'],
            formatsHint: 'mariadb-dump SQL, optionally gzipped (.sql, .sql.gz)',
            urlSchemes: ['mariadb', 'mysql'],
            urlExample: 'mariadb://user:password@db.example.com:3306/app',
            sqlFormat: 'mysql_sql',
        );
    }

    protected function keys(): array
    {
        return [
            'user' => 'MARIADB_USER', 'password' => 'MARIADB_PASSWORD', 'root' => 'MARIADB_ROOT_PASSWORD',
            'database' => 'MARIADB_DATABASE', 'host' => 'MARIADB_HOST', 'port' => 'MARIADB_PORT',
        ];
    }

    protected function partsPrefix(): string
    {
        return 'MARIADB';
    }

    protected function extraVariables(): array
    {
        // The image runs mariadb-upgrade when the data directory is from an
        // older version, so a version change in settings needs no manual step.
        return [new DriverVariable('MARIADB_AUTO_UPGRADE', '1')];
    }
}
