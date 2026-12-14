<?php

declare(strict_types=1);

namespace App\Queries\Buckets;

use App\Data\Buckets\BucketBackingData;
use App\Data\Buckets\BucketCopySettingsData;
use App\Data\Buckets\BucketCopyStatusData;
use App\Data\Buckets\BucketStorageData;
use App\Data\Buckets\BucketStorageSettingsData;
use App\Data\Buckets\CopyTotalsData;
use App\Data\Buckets\EnvironmentStorageData;
use App\Data\Buckets\RemoteBucketData;
use App\Data\Services\BucketSource;
use App\Enums\DomainKind;
use App\Enums\EnvironmentKind;
use App\Enums\ServerStatus;
use App\Models\Buckets\BucketBacking;
use App\Models\Buckets\BucketStandby;
use App\Models\DaemonTask;
use App\Models\Domain;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Buckets\BackingCopyTasks;
use App\Services\Buckets\BucketCopyEligibility;
use App\Services\Variables\ProductionSecretPolicy;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * "Where the files live" of a Bucket service (D150): this environment's
 * backing and a one-line overview of the project's lasting environments.
 * Keys never leave the row: only the access key's last four characters.
 */
final readonly class BucketStorageView
{
    public function __construct(
        private ProductionSecretPolicy $secretPolicy,
        private BucketCopyEligibility $copies,
    ) {}

    public function for(ServiceInstance $instance, User $user): ?BucketStorageSettingsData
    {
        $instance->loadMissing(['service', 'environment.project', 'domains', 'bucketBacking']);
        $source = $instance->service->source;

        if (! $source instanceof BucketSource) {
            return null;
        }

        $environment = $instance->environment;
        $backing = $instance->bucketBacking;
        $others = ServiceInstance::query()
            ->where('service_id', $instance->service_id)
            ->whereKeyNot($instance->id)
            ->whereNull('removed_at')
            ->whereHas('environment', static fn (Builder $query) => $query->where('kind', '!=', EnvironmentKind::Preview->value))
            ->with('environment')
            ->get()
            ->sortBy(static fn (ServiceInstance $other): string => ($other->environment->kind === EnvironmentKind::Production ? '0' : '1').$other->environment->name)
            ->map(static fn (ServiceInstance $other): EnvironmentStorageData => new EnvironmentStorageData($other->environment->name, $other->environment->kind, BucketStorageData::of($other->storage_provider)))
            ->values()
            ->all();
        /** @var list<EnvironmentStorageData> $others */
        $domain = $instance->domains->first(static fn (Domain $domain): bool => $domain->kind === DomainKind::Custom);

        return new BucketStorageSettingsData(
            environmentKind: $environment->kind,
            environmentName: $environment->name,
            storage: BucketStorageData::of($instance->storage_provider),
            backing: $backing instanceof BucketBacking ? $this->backing($backing) : null,
            buckets: $source->names(),
            others: $others,
            hasFilesHere: $instance->active_deployment_id !== null || $instance->deployments()->exists(),
            domain: $domain?->hostname,
            canManage: Gate::forUser($user)->allows('manageStorage', $instance),
            canAllowPrivateNetwork: $user->is_instance_owner,
            previewsLocked: $this->secretPolicy->enabled($environment->project),
            copy: $environment->kind === EnvironmentKind::Preview ? null : $this->copy($instance, $user),
        );
    }

    /**
     * "Copy on another server" (D160): the copy's sync state, or why none
     * can be set up and the servers one could live on.
     */
    private function copy(ServiceInstance $instance, User $user): BucketCopySettingsData
    {
        $standby = BucketCopyEligibility::standby($instance);
        $primary = $this->copies->primaryServer($instance);

        return new BucketCopySettingsData(
            copy: $standby instanceof BucketStandby ? new BucketCopyStatusData(
                server: $standby->server->name,
                serverOnline: $standby->server->status === ServerStatus::Online,
                status: $standby->status,
                lastSyncedAt: $standby->last_synced_at,
                lastPassAt: $standby->last_pass_at,
                objects: $standby->objects,
                bytes: $standby->bytes,
                objectsBehind: $standby->objects_behind,
                bytesBehind: $standby->bytes_behind,
                pendingDeletes: $standby->pending_deletes,
                guardSince: $standby->guard_since,
                approvedDeletes: $standby->approved_deletes,
                error: $standby->error,
                errorSince: $standby->error_since,
                failedOverAt: $standby->failed_over_at,
                failedOverFrom: $standby->failedOverFrom?->name,
                createdAt: $standby->created_at ?? now(),
            ) : null,
            unavailable: $standby instanceof BucketStandby ? null : $this->copies->instanceReason($instance),
            servers: $standby instanceof BucketStandby ? [] : $this->copies->servers($instance),
            primary: $primary?->name,
            primaryOnline: $primary?->status === ServerStatus::Online,
            primaryLastSeenAt: $primary?->last_seen_at,
            sizeMb: $primary instanceof Server ? $this->copies->sizeMb($instance, $primary) : null,
            canManage: Gate::forUser($user)->allows('update', $instance),
        );
    }

    private function backing(BucketBacking $backing): BucketBackingData
    {
        $tasks = BackingCopyTasks::tasks($backing->copy_task_ids);
        $running = array_find($tasks, static fn (DaemonTask $task): bool => ! $task->status->isTerminal());
        $result = $backing->copy_result;

        return new BucketBackingData(
            provider: $backing->provider,
            label: $backing->provider->label(),
            logo: $backing->provider->logo(),
            endpoint: $backing->endpoint,
            region: $backing->region,
            pathStyle: $backing->path_style,
            buckets: array_map(static fn (string $name, string $remote): RemoteBucketData => new RemoteBucketData($name, $remote), array_keys($backing->buckets), array_values($backing->buckets)),
            status: $backing->status,
            accessKeyHint: $backing->access_key_hint,
            checkedAt: $backing->checked_at,
            previewsInherit: $backing->previews_inherit,
            copyFiles: $backing->copy_files,
            copiesDone: $tasks === [] ? null : count(array_filter($tasks, static fn (DaemonTask $task): bool => $task->status->isTerminal())),
            copiesTotal: $tasks === [] ? null : count($tasks),
            progress: $running?->progress,
            copied: is_array($result) ? new CopyTotalsData(
                objects: $this->count($result, 'objects'),
                bytes: $this->count($result, 'bytes'),
                copied: $this->count($result, 'copied'),
                present: $this->count($result, 'present'),
            ) : null,
            error: $backing->error,
        );
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function count(array $result, string $field): int
    {
        return is_int($result[$field] ?? null) ? $result[$field] : 0;
    }
}
