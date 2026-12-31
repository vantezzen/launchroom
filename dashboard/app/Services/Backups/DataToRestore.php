<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Data\Servers\ReplacedServiceData;
use App\Enums\Backups\BackupReason;
use App\Enums\Backups\BackupRunStatus;
use App\Enums\Backups\BackupSubject;
use App\Enums\Backups\RestoreMode;
use App\Enums\Backups\RestoreRunStatus;
use App\Enums\ServerReplacementStatus;
use App\Enums\Storage\VolumeAccess;
use App\Models\Backups\BackupRun;
use App\Models\Backups\RestoreRun;
use App\Models\ServerReplacement;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Services\Volumes\MountedVolumes;
use App\Support\Refusal;
use Carbon\CarbonImmutable;

/**
 * Whether what a service holds right now is its data (docs/14 §9.14). On a
 * replacement server it starts empty, and until its data is back a backup or
 * an archive of it would pass for the newest one.
 */
final class DataToRestore
{
    /** A restore into the service is under way, or the replacement of its server still works on it. */
    public static function isUnderWay(ServiceInstance $instance): bool
    {
        return self::replacing($instance) || RestoreRun::query()
            ->where('target_service_instance_id', $instance->id)
            ->where('mode', RestoreMode::InPlace->value)
            ->whereIn('status', RestoreRunStatus::nonTerminal())
            ->exists();
    }

    /** Its server was replaced and its data isn't back: still on the way, or that failed. */
    public static function isMissing(ServiceInstance $instance): bool
    {
        return self::replacing($instance) || self::failedAt($instance) instanceof CarbonImmutable;
    }

    /**
     * Its server was replaced and none of its data is back yet, so its empty
     * volumes don't tie it to the replacement: it may start on any server
     * with room, and is restored there (D194).
     */
    public static function mayStartAnywhere(ServiceInstance $instance): bool
    {
        $volumes = $instance->volumes()->get();

        if ($volumes->isEmpty()
            || $volumes->contains(static fn (Volume $volume): bool => $volume->storage_id !== null || $volume->access !== VolumeAccess::OneServer)
            || MountedVolumes::shared($instance)->isNotEmpty()
            || MountedVolumes::borrowersOf(array_values($volumes->map(static fn (Volume $volume): int => $volume->id)->all())) !== []) {
            return false;
        }

        $runs = RestoreRun::query()
            ->where('target_service_instance_id', $instance->id)
            ->where('mode', RestoreMode::InPlace->value)
            ->whereNotNull('server_replacement_id')
            ->latest('id')
            ->get();
        $current = $runs->where('server_replacement_id', $runs->first()?->server_replacement_id);

        return $current->isNotEmpty() && $current->every(static fn (RestoreRun $run): bool => $run->status === RestoreRunStatus::WaitingForTarget
            && $run->attempts === 0 && $run->switched_at === null && $run->storage_choice === null);
    }

    /** Why it can't be backed up now, or null. */
    public static function refusal(ServiceInstance $instance, BackupReason $reason): ?Refusal
    {
        $instance->loadMissing('service');

        return match (true) {
            // Taken right before a restore, of what that replaces.
            $reason === BackupReason::PreRestore => null,
            self::isUnderWay($instance) => Refusal::conflict("The data of {$instance->service->name} is being restored. Back it up once that has finished."),
            $reason === BackupReason::Scheduled && self::failedAt($instance) instanceof CarbonImmutable => Refusal::conflict("The data of {$instance->service->name} wasn’t restored when its server was replaced, so scheduled backups wait. Restore a backup, or back it up now to keep what it holds."),
            default => null,
        };
    }

    /**
     * When someone kept what the service held after its restore failed, with
     * a backup of it: from then on that is its data.
     */
    public static function keptAt(ServiceInstance $instance): ?CarbonImmutable
    {
        $failed = self::lastFailure($instance);

        return $failed instanceof RestoreRun ? self::kept($failed) : null;
    }

    private static function replacing(ServiceInstance $instance): bool
    {
        foreach (ServerReplacement::query()->where('team_id', $instance->team_id)->where('status', ServerReplacementStatus::Running->value)->get() as $replacement) {
            if (array_any(array_values($replacement->services->items()), static fn (ReplacedServiceData $service): bool => $service->instance === $instance->public_id && $service->restoreRuns !== [] && ! $service->status->isDone())) {
                return true;
            }
        }

        return false;
    }

    private static function failedAt(ServiceInstance $instance): ?CarbonImmutable
    {
        $failed = self::lastFailure($instance);

        return $failed instanceof RestoreRun && ! self::kept($failed) instanceof CarbonImmutable ? $failed->finished_at?->toImmutable() : null;
    }

    /** The newest restore of a replacement that failed with no successful one after it, of the database or of one of the volumes. */
    private static function lastFailure(ServiceInstance $instance): ?RestoreRun
    {
        $failed = [];
        $runs = RestoreRun::query()
            ->where('target_service_instance_id', $instance->id)
            ->where('mode', RestoreMode::InPlace->value)
            ->whereIn('status', [RestoreRunStatus::Succeeded->value, RestoreRunStatus::Failed->value])
            ->orderBy('id')
            ->get();

        foreach ($runs as $run) {
            $data = $run->subject === BackupSubject::Volume ? (int) $run->volume_id : 0;

            if ($run->status === RestoreRunStatus::Succeeded) {
                unset($failed[$data]);
            } elseif ($run->server_replacement_id !== null) {
                $failed[$data] = $run;
            }
        }

        return $failed === [] ? null : $failed[array_key_last($failed)];
    }

    private static function kept(RestoreRun $failed): ?CarbonImmutable
    {
        return BackupRun::query()
            ->where('service_instance_id', $failed->target_service_instance_id)
            ->where('status', BackupRunStatus::Succeeded->value)
            ->where('reason', '!=', BackupReason::PreRestore->value)
            ->where('created_at', '>', $failed->finished_at)
            ->oldest('id')
            ->first()?->created_at?->toImmutable();
    }
}
