<?php

declare(strict_types=1);

namespace App\Services\Buckets;

use App\Data\Protocol\V1\Tasks\ObjectCopySpec;
use App\Data\Protocol\V1\Tasks\ObjectSource;
use App\Data\Protocol\V1\Tasks\ObjectTarget;
use App\Data\Services\BucketSource;
use App\Drivers\StorageEngines\StorageEngineDriver;
use App\Drivers\StorageEngines\StorageEngines;
use App\Enums\DaemonFeature;
use App\Exceptions\DomainRuleViolation;
use App\Models\Buckets\BucketBacking;
use App\Models\DaemonTask;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Services\Tasks\DaemonTasks;
use App\Services\Transfers\TransferTasks;
use App\Support\Crypto\TaskSealer;

/**
 * The object_copy tasks that move a Bucket service's files between the
 * bucket on its server and a provider (D150), one per bucket: to the
 * provider (source: the workload on its own container address with its own
 * keys; target: the provider, keys sealed to the server and task) or back
 * (the D144 direction: source the provider, target the workload). Copies
 * only add and skip what the other side already holds, so a retry
 * continues where a copy stopped. Nothing is ever deleted at either side.
 */
final readonly class BackingCopyTasks
{
    private const int TIMEOUT = 6 * 3600;

    public function __construct(
        private DaemonTasks $tasks,
        private StorageEngines $storage,
        private BucketBackings $backings,
    ) {}

    /**
     * Where the bucket on the server runs now (its active deployment's
     * workload), or null while it doesn't.
     */
    public static function placement(ServiceInstance $instance): ?Placement
    {
        if ($instance->active_deployment_id === null) {
            return null;
        }

        return Placement::query()
            ->where('service_instance_id', $instance->id)
            ->where('deployment_id', $instance->active_deployment_id)
            ->with('server')
            ->orderBy('id')
            ->first();
    }

    /**
     * @return list<int> task ids
     *
     * @throws DomainRuleViolation when the bucket doesn't run or its server is too old
     */
    public function toProvider(BucketBacking $backing): array
    {
        return $this->create($backing, toProvider: true);
    }

    /**
     * @return list<int> task ids
     *
     * @throws DomainRuleViolation when the bucket doesn't run or its server is too old
     */
    public function fromProvider(BucketBacking $backing): array
    {
        return $this->create($backing, toProvider: false);
    }

    /**
     * @return list<int>
     */
    private function create(BucketBacking $backing, bool $toProvider): array
    {
        $backing->loadMissing('serviceInstance.service');
        $instance = $backing->serviceInstance;
        $source = $instance->service->source;

        if (! $source instanceof BucketSource) {
            throw DomainRuleViolation::on('service', 'Only Bucket services keep files at a provider.');
        }

        $placement = self::placement($instance);

        if (! $placement instanceof Placement) {
            throw DomainRuleViolation::on('copy', 'The bucket on the server isn’t running, so its files can’t be copied. Deploy it first, or switch without copying.');
        }

        $server = $this->server($placement->server);
        $driver = $this->storage->for($source->engine);
        $keys = $this->backings->keys($backing);
        $ids = [];

        foreach ($source->names() as $name) {
            $taskId = TransferTasks::reserveTaskId();
            $remote = $backing->remoteBucket($name);

            $spec = $toProvider
                ? new ObjectCopySpec(
                    mode: 'copy',
                    source: ObjectSource::workload($placement->workload_id, $driver->port(), $driver->region(), $driver->accessKeyEnv(), $driver->secretKeyEnv(), $name),
                    target: ObjectTarget::s3($backing->endpoint, $backing->region, $remote, null, $backing->path_style, TaskSealer::env($server->sealing_public_key, $server->public_id, $taskId, [
                        'TARGET_ACCESS_KEY_ID' => $keys['accessKeyId'],
                        'TARGET_SECRET_ACCESS_KEY' => $keys['secretAccessKey'],
                    ])),
                    maxBytes: config()->integer('launchroom.imports.object_copy_max_bytes'),
                    maxObjects: config()->integer('launchroom.imports.object_copy_max_objects'),
                )
                : new ObjectCopySpec(
                    mode: 'copy',
                    source: ObjectSource::s3($backing->endpoint, null, $backing->region, $remote, null, $backing->path_style, TaskSealer::env($server->sealing_public_key, $server->public_id, $taskId, [
                        'SOURCE_ACCESS_KEY_ID' => $keys['accessKeyId'],
                        'SOURCE_SECRET_ACCESS_KEY' => $keys['secretAccessKey'],
                    ])),
                    target: $this->workloadTarget($placement, $driver, $name),
                    maxBytes: config()->integer('launchroom.imports.object_copy_max_bytes'),
                    maxObjects: config()->integer('launchroom.imports.object_copy_max_objects'),
                );

            $ids[] = $this->tasks->create($instance->team_id, $spec, self::TIMEOUT, pin: $server, publicId: $taskId)->id;
        }

        return $ids;
    }

    private function workloadTarget(Placement $placement, StorageEngineDriver $driver, string $bucket): ObjectTarget
    {
        return new ObjectTarget(
            workload: $placement->workload_id,
            port: $driver->port(),
            region: $driver->region(),
            accessKeyEnv: $driver->accessKeyEnv(),
            secretKeyEnv: $driver->secretKeyEnv(),
            bucket: $bucket,
            createBucket: true,
        );
    }

    private function server(Server $server): Server
    {
        if (! $server->supportsDaemonFeature(DaemonFeature::ObjectCopyBackings)) {
            throw DomainRuleViolation::on('copy', "Update launchroom on {$server->name} first: copying files to or from a provider needs a newer release there. Or switch without copying.");
        }

        return $server;
    }

    /**
     * The copy's tasks, oldest first.
     *
     * @param  list<int>|null  $ids
     * @return list<DaemonTask>
     */
    public static function tasks(?array $ids): array
    {
        if ($ids === null || $ids === []) {
            return [];
        }

        return array_values(DaemonTask::query()->whereIn('id', $ids)->orderBy('id')->get()->all());
    }
}
