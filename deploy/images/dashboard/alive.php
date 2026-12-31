<?php

declare(strict_types=1);

/*
 * The healthchecks of the horizon and scheduler containers
 * (deploy/control-plane/compose.yml), without starting Laravel: the same
 * questions as `artisan horizon:status` and `artisan
 * launchroom:scheduler:alive`, which kept a one-core server busy for a third
 * of a second each time. Exit 0: alive.
 *
 *   horizon    a master supervisor wrote its state in the last 14 seconds
 *              and none is paused (Horizon's own limits);
 *   scheduler  the schedule's heartbeat is under 3 minutes old
 *              (App\Services\Scheduling\SchedulerHeartbeat).
 *
 * Connection and key names come from the configuration the container's
 * entrypoint cached. tests/Feature/Instance/AliveCheckTest.php runs this file
 * against what Horizon and the heartbeat really write.
 *
 * Usage: php -n -d extension=redis alive.php horizon|scheduler [config-file]
 */

$fail = static function (string $why): never {
    echo $why, "\n";
    exit(1);
};

$config = @include $argv[2] ?? '/var/www/html/bootstrap/cache/config.php';

if (! is_array($config)) {
    $fail('The configuration is not cached yet: the container is still starting.');
}

$connect = static function (string $name) use ($config): Redis {
    $server = $config['database']['redis'][$name];
    $redis = new Redis;
    $redis->connect((string) $server['host'], (int) $server['port'], 3.0, null, 0, 3.0);

    if (($server['password'] ?? '') !== '') {
        $redis->auth(($server['username'] ?? '') === '' ? $server['password'] : [$server['username'], $server['password']]);
    }

    $redis->select((int) $server['database']);

    return $redis;
};

try {
    if (($argv[1] ?? '') === 'horizon') {
        $prefix = $config['horizon']['prefix'];
        $redis = $connect($config['horizon']['use']);
        $masters = $redis->zRevRangeByScore($prefix.'masters', '+inf', (string) (time() - 14));

        if (! is_array($masters) || $masters === []) {
            $fail('Horizon is inactive.');
        }

        foreach ($masters as $master) {
            if ($redis->hGet($prefix.'master:'.$master, 'status') === 'paused') {
                $fail('Horizon is paused.');
            }
        }

        exit(0);
    }

    $store = $config['cache']['stores'][$config['cache']['default']];
    $beat = $connect($store['connection'])->get($config['database']['redis']['options']['prefix'].$config['cache']['prefix'].'launchroom:scheduler:heartbeat');
    $beat = is_string($beat) ? unserialize($beat, ['allowed_classes' => false]) : null;

    if (! is_int($beat['at'] ?? null)) {
        $fail('The scheduler has not written a heartbeat yet.');
    }

    if ($beat['at'] <= time() - 180) {
        $fail('The scheduler\'s last heartbeat was '.(time() - $beat['at']).' seconds ago.');
    }
} catch (RedisException) {
    // Never the message: it can name the server's credentials.
    $fail('Valkey does not answer.');
}
