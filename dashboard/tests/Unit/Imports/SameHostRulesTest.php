<?php

declare(strict_types=1);

use App\Data\Imports\DataAccess;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceVolume;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceDatabaseEngine;
use App\Enums\Imports\SourceVolumeKind;
use App\Support\Imports\ConnectionString;
use App\Support\Imports\SameHostRules;

/*
| What a same-server copy reads (D142): a container or swarm service name
| and its port, the Docker volume of a volume; never an address.
*/

function shrDatabase(array $hostnames, SourceDatabaseEngine $engine = SourceDatabaseEngine::Postgres): SourceDatabase
{
    return new SourceDatabase(ref: 'db', name: 'db', engine: $engine, hostnames: $hostnames, access: new DataAccess);
}

test('the container name comes from the hostnames, the port from the URL or the engine', function (): void {
    $internal = ConnectionString::parse('postgresql://shop:pw@shop-db-1:5433/shop');
    $public = ConnectionString::parse('postgresql://shop:pw@203.0.113.5:40001/shop');

    expect(SameHostRules::target(shrDatabase(['shop-db-1', 'db.example.com', '203.0.113.5:40001']), $internal, ImportSourceKind::DockerHost, 'srv_x')?->toArray())
        ->toBe(['server' => 'srv_x', 'name' => 'shop-db-1', 'port' => 5433])
        ->and(SameHostRules::target(shrDatabase(['shop-db-1']), $public, ImportSourceKind::Dokploy, 'srv_x')?->port)->toBe(5432)
        ->and(SameHostRules::target(shrDatabase(['cache'], SourceDatabaseEngine::Redis), null, ImportSourceKind::Coolify, 'srv_x')?->port)->toBe(6379)
        // CapRover runs a database as the swarm service srv-captain--<app>.
        ->and(SameHostRules::target(shrDatabase(['shop-db', 'srv-captain--shop-db']), null, ImportSourceKind::CapRover, 'srv_x')?->name)->toBe('srv-captain--shop-db')
        // Hostnames that aren't container names give nothing to look for.
        ->and(SameHostRules::target(shrDatabase(['postgres.railway.internal', '10.0.0.4:5432']), null, ImportSourceKind::Dokploy, 'srv_x'))->toBeNull()
        ->and(SameHostRules::target(shrDatabase(['shop'], SourceDatabaseEngine::ClickHouse), null, ImportSourceKind::Dokploy, 'srv_x'))->toBeNull();
});

test('a volume is copied only when the source names its Docker volume', function (): void {
    expect(SameHostRules::volume(new SourceVolume('shop_uploads', '/data'), ImportSourceKind::DockerHost))->toBe('shop_uploads')
        ->and(SameHostRules::volume(new SourceVolume('shop_uploads', '/data'), ImportSourceKind::Portainer))->toBe('shop_uploads')
        ->and(SameHostRules::volume(new SourceVolume('/srv/uploads', '/data', SourceVolumeKind::Bind), ImportSourceKind::DockerHost))->toBeNull()
        ->and(SameHostRules::volume(new SourceVolume('uploads', '/data'), ImportSourceKind::CapRover))->toBeNull()
        ->and(SameHostRules::volume(new SourceVolume('../etc', '/data'), ImportSourceKind::DockerHost))->toBeNull();
});
