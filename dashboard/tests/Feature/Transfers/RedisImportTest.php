<?php

declare(strict_types=1);

use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\DatabaseEngine;
use App\Enums\TeamRole;
use App\Enums\Transfers\ImportRunStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\Server;
use App\Models\Transfers\DataImportRun;
use App\Services\Transfers\ImportTarget;
use App\Services\Transfers\SourceUrl;
use Tests\Support\Backups;
use Tests\Support\Projects;
use Tests\Support\Transfers;
use Tests\Support\VolumeServices;

/*
| Redis and Valkey imports (docs/14 §12.3): an RDB file or a redis:// /
| rediss:// source, into every database of the target, on servers whose
| launchroomd announced redisImports.
*/

beforeEach(function (): void {
    Projects::useTestKek();
    Backups::fakeEnvironment();
    $this->store = Transfers::useTempStore();
});

function withRedisImports(Server $server, bool $redis = true): Server
{
    $server->forceFill(['daemon_features' => array_values(array_filter([
        DaemonFeature::DataTransfer->value,
        $redis ? DaemonFeature::RedisImports->value : null,
    ]))])->save();

    return $server->refresh();
}

/** The start of a Redis 7.2 RDB file: header, aux fields, one string key. */
function redisRdb(string $version = '7.2.17'): string
{
    return 'REDIS0011'
        ."\xFA\x09redis-ver".chr(strlen($version)).$version
        ."\xFA\x0Aredis-bits\xC0\x40"
        ."\xFE\x00\xFB\x01\x00"
        ."\x00\x02s1\x05hello"
        ."\xFF".str_repeat("\x00", 8);
}

test('an RDB file uploads, is recognised and imports into Valkey with every key counted', function (): void {
    [$team, $server, , $valkey] = Backups::runningPostgres(engine: 'valkey', version: '8');
    withRedisImports($server);
    $owner = memberOf($team, TeamRole::Owner);

    [$transfer, $response] = Transfers::upload($this, $owner, $valkey, (string) gzencode(redisRdb()), 'dump.rdb.gz');
    $response->assertSuccessful()
        ->assertJsonPath('format', 'redis_rdb')
        ->assertJsonPath('sourceVersion', 'Redis 7.2.17')
        ->assertJsonPath('detail', 'Gzipped RDB file from Redis 7.2.17 (RDB 11)');

    $this->getJson(route('transfers.services.show', $valkey))
        ->assertJsonPath('importSupported', true)
        ->assertJsonPath('unavailableReason', null)
        ->assertJsonPath('importFormat.objects', 'keys');

    $this->postJson(route('transfers.services.imports.store', $valkey), ['transfer' => $transfer->public_id])
        ->assertSuccessful()
        ->assertJsonPath('imports.0.status', 'importing');

    $task = VolumeServices::lease($server, DaemonTaskType::DbImport);
    $spec = json_decode(json_encode($task->spec, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
    expect($spec['engine'])->toBe('valkey')
        ->and($spec)->not->toHaveKey('targetDatabase')
        ->and($spec['source']['kind'])->toBe('file')
        ->and($task->required_features)->toContain(DaemonFeature::RedisImports->value);

    VolumeServices::finish($server, $task, 'succeeded', ['dataImport' => ['mode' => 'import', 'empty' => false, 'keys' => 1234, 'sourceKeys' => 1234, 'sizeBytes' => 2048, 'serverVersion' => '8.1.10', 'format' => 'redis_rdb', 'sourceVersion' => 'Redis 7.2.17', 'durationMs' => 1200]]);

    expect(DataImportRun::query()->sole()->status)->toBe(ImportRunStatus::Succeeded);
    $this->getJson(route('transfers.services.show', $valkey))
        ->assertJsonPath('imports.0.result.keys', 1234)
        ->assertJsonPath('imports.0.result.sourceKeys', 1234);
});

test('a Redis connection URL is sealed to the server, keeps its query and needs no database path', function (): void {
    [$team, $server, $keypair, $redis] = Backups::runningPostgres(engine: 'redis', version: '7');
    withRedisImports($server);
    $owner = memberOf($team, TeamRole::Owner);
    $url = 'rediss://:hunter2-very-secret@ec2-1-2-3-4.compute-1.amazonaws.com:6380?ssl_cert_reqs=none';

    $this->actingAs($owner)->postJson(route('transfers.services.imports.store', $redis), ['sourceUrl' => 'postgres://u:p@h/db'])->assertStatus(422);
    $response = $this->postJson(route('transfers.services.imports.store', $redis), ['sourceUrl' => $url])
        ->assertSuccessful()
        ->assertJsonPath('imports.0.sourceLabel', 'rediss://ec2-1-2-3-4.compute-1.amazonaws.com:6380');

    $task = VolumeServices::lease($server, DaemonTaskType::DbImport);
    $spec = json_decode(json_encode($task->spec, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);

    expect($spec['engine'])->toBe('redis')
        ->and(Backups::openTaskEnv($spec['source']['url']['sealed'], $keypair)['env'])->toBe(['SOURCE_URL' => $url])
        ->and($response->getContent())->not->toContain('hunter2');

    // A check reports the source's keys.
    $inspection = $this->postJson(route('transfers.services.inspect', $redis), ['sourceUrl' => $url])->assertSuccessful();
    $inspect = VolumeServices::lease($server, DaemonTaskType::DbImport);
    VolumeServices::finish($server, $inspect, 'succeeded', ['dataImport' => ['mode' => 'inspect', 'empty' => false, 'keys' => 3, 'serverVersion' => '7.4.11', 'sourceVersion' => 'Redis 7.2.4', 'sourceKeys' => 812, 'durationMs' => 300]]);
    $this->getJson(route('transfers.services.inspection', [$redis, $inspection->json('id')]))
        ->assertJsonPath('status', 'done')
        ->assertJsonPath('empty', false)
        ->assertJsonPath('keys', 3)
        ->assertJsonPath('sourceKeys', 812);
});

test('servers without redisImports are told to update before a Redis import', function (): void {
    [$team, $server, , $redis] = Backups::runningPostgres(engine: 'redis', version: '7');
    withRedisImports($server, redis: false);
    $owner = memberOf($team, TeamRole::Owner);

    $this->actingAs($owner)->postJson(route('transfers.services.inspect', $redis), [])
        ->assertStatus(422)
        ->assertJsonPath('message', "Update {$server->name} in Settings → Updates to import into Redis.");
    $this->postJson(route('transfers.services.imports.store', $redis), ['sourceUrl' => 'redis://:pw@cache.example.com:6379'])
        ->assertStatus(422);
    $this->getJson(route('transfers.services.show', $redis))
        ->assertJsonPath('unavailableReason', "Update {$server->name} in Settings → Updates to import into Redis.");
    expect(DataImportRun::query()->exists())->toBeFalse();
});

test('Redis URLs take an optional database number and no other path', function (): void {
    $import = ImportTarget::importFor(DatabaseEngine::Valkey) ?? throw new LogicException;

    expect(SourceUrl::parse('redis://default:pw@cache.example.com:6379/2', $import)->label)->toBe('redis://cache.example.com:6379')
        ->and(SourceUrl::parse('rediss://cache.example.com', $import)->label)->toBe('rediss://cache.example.com')
        ->and(fn (): SourceUrl => SourceUrl::parse('redis://cache.example.com/app', $import))->toThrow(DomainRuleViolation::class)
        ->and(fn (): SourceUrl => SourceUrl::parse('valkey://cache.example.com', $import))->toThrow(DomainRuleViolation::class);
});

test('a dump of another engine is refused for Redis, an RDB file for Postgres', function (): void {
    [$team, $server, , $redis] = Backups::runningPostgres(engine: 'redis', version: '7');
    withRedisImports($server);
    $owner = memberOf($team, TeamRole::Owner);

    [, $response] = Transfers::upload($this, $owner, $redis, Transfers::pgCustom('15.8', '15.8', 2048));
    $response->assertStatus(422);
    expect((string) $response->json('message'))->toContain('but')->toContain('Redis');

    // A newer RDB file is left to launchroomd (it decides per key type).
    [, $newer] = Transfers::upload($this, $owner, $redis, str_replace('REDIS0011', 'REDIS0013', redisRdb('8.6.1')), 'dump.rdb');
    $newer->assertSuccessful()->assertJsonPath('detail', 'RDB file from Redis 8.6.1 (RDB 13)');
});
