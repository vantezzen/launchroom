<?php

declare(strict_types=1);

/*
 * Waits until the application's default database connection accepts queries,
 * then (with a second timeout) until no migration is pending. One process that
 * asks again every second: starting artisan for each question kept a small
 * server busy while the web container was migrating.
 *
 * Boots the Laravel console kernel so it honours exactly the same config as the
 * app (DB_URL, DB_HOST, …) instead of re-implementing connection parsing.
 *
 * Usage: php wait-for-db.php [timeout-seconds [migrations-timeout-seconds]]   (run from the app root)
 */

$timeout = (int) ($argv[1] ?? 60);
$deadline = time() + $timeout;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$db = $app->make('db');
$lastError = '';

while (true) {
    try {
        $db->connection()->select('select 1');
        fwrite(STDOUT, "[launchroom] database is reachable\n");
        break;
    } catch (Throwable $e) {
        $lastError = $e->getMessage();
        $db->purge();
    }

    if (time() >= $deadline) {
        // The message comes from the driver and does not include the password.
        fwrite(STDERR, "[launchroom] database not reachable after {$timeout}s: {$lastError}\n");
        exit(1);
    }

    sleep(2);
}

$migrationsTimeout = (int) ($argv[2] ?? 0);

if ($migrationsTimeout === 0) {
    exit(0);
}

/** The same question as `artisan migrate:status --pending`. */
$pending = static function () use ($app): bool {
    $migrator = $app->make('migrator');
    $files = $migrator->getMigrationFiles([...$migrator->paths(), $app->databasePath('migrations')]);

    return ! $migrator->repositoryExists() || array_diff(array_keys($files), $migrator->getRepository()->getRan()) !== [];
};

$deadline = time() + $migrationsTimeout;
$announced = false;

while (true) {
    try {
        if (! $pending()) {
            exit(0);
        }
    } catch (Throwable) {
        $db->purge();
    }

    if (time() >= $deadline) {
        fwrite(STDOUT, "[launchroom] migrations are still pending after {$migrationsTimeout}s; starting anyway\n");
        exit(0);
    }

    if (! $announced) {
        fwrite(STDOUT, "[launchroom] waiting for the database migrations\n");
        $announced = true;
    }

    sleep(1);
}
