<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Data\Imports\PlannedBucketItem;
use App\Data\Imports\SourceBucket;
use App\Data\Protocol\V1\Tasks\ObjectCopySpec;
use App\Data\Protocol\V1\Tasks\ObjectSource;
use App\Data\Protocol\V1\Tasks\ObjectTarget;
use App\Data\Protocol\V1\Tasks\UrlDatabase;
use App\Data\Protocol\V1\Tasks\UrlScanSpec;
use App\Data\Services\BucketSource;
use App\Drivers\StorageEngines\StorageEngines;
use App\Enums\DaemonFeature;
use App\Enums\Imports\SourceBucketKind;
use App\Exceptions\DomainRuleViolation;
use App\Models\DaemonTask;
use App\Models\Placement;
use App\Models\Server;
use App\Services\Tasks\DaemonTasks;
use App\Services\Transfers\TransferTasks;
use App\Support\Crypto\TaskSealer;
use App\Support\Imports\SealedValues;
use LogicException;

/**
 * The object_copy tasks of an import's bucket items (D144, docs/25 §4.5):
 * list (inspect the source and what the target holds), copy (every object
 * the target doesn't hold yet) and the read-only URL scan of the imported
 * database. The source's keys are revealed from the run's vault and sealed
 * to the target's server for a reserved task id right here, never stored
 * readable; the target's keys stay in its own workload env.
 */
final readonly class ImportObjectTasks
{
    /** The Supabase template's storage service (resources/templates/supabase.yaml). */
    private const array SUPABASE_STORAGE = ['port' => 5000, 'path' => '/s3', 'region' => 'stub', 'access' => 'S3_PROTOCOL_ACCESS_KEY_ID', 'secret' => 'S3_PROTOCOL_ACCESS_KEY_SECRET'];

    /** A list or scan finishes well within this; a copy gets its own budget. */
    private const int LIST_TIMEOUT = 1800;

    private const int COPY_TIMEOUT = 6 * 3600;

    public function __construct(
        private DaemonTasks $tasks,
        private StorageEngines $storage,
    ) {}

    /**
     * @throws DomainRuleViolation when the server's launchroomd is too old
     */
    /**
     * @param  array{placement: Placement, engine: string, database: string|null}|null  $database  urls: where the links are
     */
    public function list(int $teamId, PlannedBucketItem $item, Placement $target, ?array $database, SealedValues $values, ?string $keysRef): DaemonTask
    {
        return $this->task($teamId, 'inspect', $item, $target, $database, $values, $keysRef, self::LIST_TIMEOUT);
    }

    /**
     * @throws DomainRuleViolation when the server's launchroomd is too old
     */
    /**
     * @param  array{placement: Placement, engine: string, database: string|null}|null  $database  urls: where the links are
     */
    public function copy(int $teamId, PlannedBucketItem $item, Placement $target, ?array $database, SealedValues $values, ?string $keysRef): DaemonTask
    {
        return $this->task($teamId, 'copy', $item, $target, $database, $values, $keysRef, self::COPY_TIMEOUT);
    }

    /**
     * The read-only scan: per text column of the imported database, the
     * values that start with each of $prefixes.
     *
     * @param  list<string>  $prefixes
     *
     * @throws DomainRuleViolation when the server's launchroomd is too old
     */
    public function scan(int $teamId, Placement $database, string $engine, ?string $logical, array $prefixes): DaemonTask
    {
        $server = $this->server($database->server);

        return $this->tasks->create($teamId, new ObjectCopySpec(
            mode: 'scan',
            scan: new UrlScanSpec(new UrlDatabase($engine, $database->workload_id, $logical), $prefixes),
        ), self::LIST_TIMEOUT, pin: $server);
    }

    /**
     * @param  'inspect'|'copy'  $mode
     * @param  array{placement: Placement, engine: string, database: string|null}|null  $database
     */
    private function task(int $teamId, string $mode, PlannedBucketItem $item, Placement $target, ?array $database, SealedValues $values, ?string $keysRef, int $timeout): DaemonTask
    {
        $server = $this->server($target->server);
        $taskId = TransferTasks::reserveTaskId();
        $bucket = $item->from;

        $source = match ($bucket->kind) {
            SourceBucketKind::Urls => ObjectSource::urls(
                $database === null ? throw new LogicException('A by-URL copy reads its database.') : new UrlDatabase($database['engine'], $database['placement']->workload_id, $database['database']),
                $bucket->urlPrefixes,
            ),
            SourceBucketKind::S3, SourceBucketKind::Supabase => ObjectSource::s3(
                (string) $bucket->endpoint,
                $bucket->path,
                $bucket->region ?? 'us-east-1',
                (string) $bucket->bucket,
                $bucket->prefix,
                $bucket->pathStyle,
                $this->credentials($server, $taskId, $bucket, $values, $keysRef),
            ),
        };

        return $this->tasks->create($teamId, new ObjectCopySpec(
            mode: $mode,
            source: $source,
            target: $this->target($item, $target),
            maxBytes: config()->integer('launchroom.imports.object_copy_max_bytes'),
            maxObjects: config()->integer('launchroom.imports.object_copy_max_objects'),
        ), $timeout, pin: $server, publicId: $taskId);
    }

    /**
     * The source's keys, sealed to the server and this task: the ones the
     * source configured, or the ones pasted for the bucket_keys question.
     */
    private function credentials(Server $server, string $taskId, SourceBucket $bucket, SealedValues $values, ?string $keysRef): string
    {
        $access = $values->reveal($bucket->accessKey);
        $secret = $values->reveal($bucket->secretKey);
        $token = $values->reveal($bucket->sessionToken);

        if ($keysRef !== null) {
            /** @var array{id?: mixed, secret?: mixed} $pasted */
            $pasted = json_decode((string) $values->reveal($keysRef), true) ?: [];
            $access = is_string($pasted['id'] ?? null) ? $pasted['id'] : null;
            $secret = is_string($pasted['secret'] ?? null) ? $pasted['secret'] : null;
            $token = null;
        }

        if ($access === null || $secret === null || $access === '' || $secret === '') {
            throw DomainRuleViolation::on('keys', "The keys for {$bucket->name} are missing. Paste them again.");
        }

        return TaskSealer::env($server->sealing_public_key, $server->public_id, $taskId, [
            'SOURCE_ACCESS_KEY_ID' => $access,
            'SOURCE_SECRET_ACCESS_KEY' => $secret,
            ...($token !== null && $token !== '' ? ['SOURCE_SESSION_TOKEN' => $token] : []),
        ]);
    }

    private function target(PlannedBucketItem $item, Placement $target): ObjectTarget
    {
        if ($item->kind === SourceBucketKind::Supabase) {
            return new ObjectTarget(
                workload: $target->workload_id,
                port: self::SUPABASE_STORAGE['port'],
                region: self::SUPABASE_STORAGE['region'],
                accessKeyEnv: self::SUPABASE_STORAGE['access'],
                secretKeyEnv: self::SUPABASE_STORAGE['secret'],
                bucket: $item->targetBucket,
                path: self::SUPABASE_STORAGE['path'],
            );
        }

        $source = $target->serviceInstance->service->source;

        if (! $source instanceof BucketSource) {
            throw DomainRuleViolation::on('service', 'The files go into a Bucket service, and this service isn’t one anymore.');
        }

        $driver = $this->storage->for($source->engine);
        $bucket = $item->from;

        return new ObjectTarget(
            workload: $target->workload_id,
            port: $driver->port(),
            region: $driver->region(),
            accessKeyEnv: $driver->accessKeyEnv(),
            secretKeyEnv: $driver->secretKeyEnv(),
            bucket: $item->targetBucket,
            prefix: $bucket->kind === SourceBucketKind::S3 ? $bucket->prefix : null,
            // launchroomd creates the service's buckets too; this covers a copy that starts first.
            createBucket: true,
        );
    }

    private function server(Server $server): Server
    {
        if (! $server->supportsDaemonFeature(DaemonFeature::ObjectCopy)) {
            throw DomainRuleViolation::on('server', "Update launchroomd on {$server->name} first: copying files needs a newer release there.");
        }

        return $server;
    }
}
