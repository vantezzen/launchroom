<?php

declare(strict_types=1);

use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Support\Env;
use Pdo\Pgsql;

/*
 * The web container keeps its database connections between requests and sends
 * a query in one step (config/database.php). Losing either goes unnoticed:
 * everything still works, with a login per request.
 */

function connectionWith(string $persistent): PDO
{
    Env::getRepository()->set('DB_PERSISTENT', $persistent);

    try {
        /** @var array{connections: array{pgsql: array{options: array<int, mixed>}}} $config */
        $config = require config_path('database.php');
    } finally {
        Env::getRepository()->clear('DB_PERSISTENT');
    }

    return resolve(ConnectionFactory::class)
        ->make(['options' => $config['connections']['pgsql']['options']] + (array) config('database.connections.pgsql'), 'options-test')
        ->getPdo();
}

it('keeps connections in the web container only', function (string $persistent, bool $kept): void {
    $pdo = connectionWith($persistent);

    expect($pdo->getAttribute(PDO::ATTR_PERSISTENT))->toBe($kept)
        ->and((bool) $pdo->getAttribute(Pgsql::ATTR_DISABLE_PREPARES))->toBeTrue();
})->with([['true', true], ['false', false]]);
