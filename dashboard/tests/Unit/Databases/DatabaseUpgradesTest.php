<?php

declare(strict_types=1);

use App\Data\Services\DatabaseSource;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\DatabaseEngine;
use App\Enums\DatabaseFlavour;
use App\Enums\Databases\DatabaseUpgradeStatus;
use App\Services\Databases\DatabaseUpgrades;

/*
| Major database upgrades (D148): which versions a database can go to, the
| estimate, and the run's transition table.
*/

test('newer configured majors are offered, nearest first, never a downgrade', function (): void {
    $upgrades = resolve(DatabaseUpgrades::class, ['engines' => DatabaseEngines::fromConfig()]);

    expect($upgrades->targets(new DatabaseSource(DatabaseEngine::Postgres, '16')))->toBe(['17', '18'])
        ->and($upgrades->targets(new DatabaseSource(DatabaseEngine::Postgres, '17')))->toBe(['18'])
        ->and($upgrades->targets(new DatabaseSource(DatabaseEngine::Postgres, '18')))->toBe([])
        // A flavour goes only where its image is pinned.
        ->and($upgrades->targets(new DatabaseSource(DatabaseEngine::Postgres, '16', DatabaseFlavour::Pgvector)))->toBe(['17', '18'])
        // MariaDB loads a logical dump into any newer series; MySQL goes one series at a time.
        ->and($upgrades->targets(new DatabaseSource(DatabaseEngine::MariaDb, '11.4')))->toBe(['11.8', '12.3'])
        ->and($upgrades->targets(new DatabaseSource(DatabaseEngine::MySql, '8.4')))->toBe(['9.7'])
        ->and($upgrades->targets(new DatabaseSource(DatabaseEngine::MySql, '9.7')))->toBe([])
        // Engines without guided upgrades.
        ->and($upgrades->targets(new DatabaseSource(DatabaseEngine::MongoDb, '7.0')))->toBe([])
        ->and($upgrades->targets(new DatabaseSource(DatabaseEngine::Redis, '7')))->toBe([]);
});

test('a flavour without an image for a newer major is not offered it', function (): void {
    config()->set('launchroom.database_engines.postgres.flavours.postgis', [
        '17' => 'docker.io/postgis/postgis@sha256:1ac10b2551ba84ae05db8e7da477afcd0a3fede99bcb7705da2ee157390cb095',
        '16' => 'docker.io/postgis/postgis@sha256:d07ce3f06f657b6516c7511412232e97174d7e9dcf4c9fe520109b682b44a201',
    ]);

    expect(resolve(DatabaseUpgrades::class, ['engines' => DatabaseEngines::fromConfig()])->targets(new DatabaseSource(DatabaseEngine::Postgres, '16', DatabaseFlavour::Postgis)))->toBe(['17']);
});

test('the estimate is a minute plus the copy, rounded up to minutes', function (): void {
    expect(DatabaseUpgrades::estimatedStopSeconds(null))->toBeNull()
        ->and(DatabaseUpgrades::estimatedStopSeconds(0))->toBe(60)
        ->and(DatabaseUpgrades::estimatedStopSeconds(1536 * 1024 * 1024))->toBe(120)
        ->and(DatabaseUpgrades::estimatedStopSeconds(10 * 1024 * 1024 * 1024))->toBe(480);
});

test('the run moves forward only, can be cancelled before the copy and rolled back after the switch', function (): void {
    expect(DatabaseUpgradeStatus::Preparing->canTransitionTo(DatabaseUpgradeStatus::Holding))->toBeTrue()
        ->and(DatabaseUpgradeStatus::Copying->canTransitionTo(DatabaseUpgradeStatus::Cancelled))->toBeFalse()
        ->and(DatabaseUpgradeStatus::Switching->canTransitionTo(DatabaseUpgradeStatus::Failed))->toBeTrue()
        ->and(DatabaseUpgradeStatus::Succeeded->canTransitionTo(DatabaseUpgradeStatus::RollingBack))->toBeTrue()
        ->and(DatabaseUpgradeStatus::RollingBack->canTransitionTo(DatabaseUpgradeStatus::Succeeded))->toBeTrue()
        ->and(DatabaseUpgradeStatus::Succeeded->canTransitionTo(DatabaseUpgradeStatus::Failed))->toBeFalse()
        ->and(DatabaseUpgradeStatus::RolledBack->isTerminal())->toBeTrue()
        ->and(DatabaseUpgradeStatus::Preparing->holds())->toBeFalse()
        ->and(DatabaseUpgradeStatus::Copying->holds())->toBeTrue()
        ->and(DatabaseUpgradeStatus::RollingBack->holds())->toBeTrue()
        ->and(DatabaseUpgradeStatus::Holding->cancellable())->toBeTrue()
        ->and(DatabaseUpgradeStatus::Copying->cancellable())->toBeFalse();
});
