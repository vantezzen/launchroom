<?php

declare(strict_types=1);

namespace App\Drivers\DatabaseEngines;

use App\Enums\DatabaseEngine;

final readonly class MySql extends MySqlCompatible
{
    public function engine(): DatabaseEngine
    {
        return DatabaseEngine::MySql;
    }

    public function imageEnvAliases(): array
    {
        return [
            'user' => ['MYSQL_USER', 'MARIADB_USER'],
            'password' => ['MYSQL_PASSWORD', 'MARIADB_PASSWORD', 'MYSQL_ROOT_PASSWORD', 'MARIADB_ROOT_PASSWORD'],
            'database' => ['MYSQL_DATABASE', 'MARIADB_DATABASE'],
        ];
    }

    /**
     * Without the performance schema (MariaDB's default too) an idle MySQL
     * 9.7 needs 190 MB instead of 430 MB of its 512 MB, where restoring a
     * backup of 44 MB ran out of memory (D194).
     */
    public function args(string $version): array
    {
        return ['mysqld', '--performance-schema=OFF'];
    }

    public function client(): string
    {
        return 'mysql';
    }

    public function importFormat(): DumpImport
    {
        return new DumpImport(
            engine: $this->engine(),
            formats: ['mysql_sql'],
            formatsHint: 'mysqldump or mariadb-dump SQL, optionally gzipped (.sql, .sql.gz)',
            urlSchemes: ['mysql', 'mariadb'],
            urlExample: 'mysql://user:password@db.example.com:3306/app',
            sqlFormat: 'mysql_sql',
        );
    }

    protected function keys(): array
    {
        return [
            'user' => 'MYSQL_USER', 'password' => 'MYSQL_PASSWORD', 'root' => 'MYSQL_ROOT_PASSWORD',
            'database' => 'MYSQL_DATABASE', 'host' => 'MYSQLHOST', 'port' => 'MYSQLPORT',
        ];
    }

    protected function partsPrefix(): string
    {
        return 'MYSQL';
    }
}
