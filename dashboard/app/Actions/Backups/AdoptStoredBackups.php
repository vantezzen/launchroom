<?php

declare(strict_types=1);

namespace App\Actions\Backups;

use App\Data\Services\DatabaseSource;
use App\Enums\Backups\BackupReason;
use App\Enums\Backups\BackupRunStatus;
use App\Enums\Backups\BackupSubject;
use App\Exceptions\DecryptionFailed;
use App\Models\Backups\BackupDestination;
use App\Models\Backups\BackupRun;
use App\Models\Backups\WalArchive;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Services\Backups\DestinationSecrets;
use App\Services\Backups\Process\ProcessFailed;
use App\Services\Backups\Process\ResticCli;
use App\Services\Backups\Process\ResticTarget;
use App\Services\Backups\SnapshotTags;
use App\Support\Backups\SnapshotFloor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * After a control-plane restore (D194, docs/14 §5.2): the restored database
 * ends where its own backup was taken, but databases and volumes were backed
 * up after that. Records those snapshots, found by their tags, as backups,
 * so the recovery brings back the newest state instead of the newest one the
 * old backup knew.
 */
final readonly class AdoptStoredBackups
{
    /** Backups that were running while launchroom's own was taken started before it. */
    private const int OVERLAP_HOURS = 24;

    public function __construct(
        private ResticCli $restic,
        private DestinationSecrets $secrets,
    ) {}

    /**
     * @return array{found: int, failed: array<string, string>} backups recorded, and why a storage couldn't be read, by its name
     */
    public function handle(): array
    {
        $found = 0;
        $failed = [];

        foreach (BackupDestination::query()->whereNotNull('team_id')->orderBy('id')->get() as $destination) {
            try {
                $target = ResticTarget::for($destination, $this->secrets->reveal($destination));

                foreach ([BackupSubject::Database, BackupSubject::Volume, BackupSubject::BaseBackup] as $subject) {
                    foreach (array_reverse($this->restic->snapshots($target, ['kind:'.$subject->value])) as $snapshot) {
                        $found += $this->adopt($destination, $subject, $snapshot) ? 1 : 0;
                    }
                }

                $this->archives($destination, $target);
            } catch (ProcessFailed|DecryptionFailed $e) {
                $failed[$destination->name] = $e->getMessage();
            }
        }

        return ['found' => $found, 'failed' => $failed];
    }

    /**
     * @param  array{id: string, time: string, tags: list<string>, paths: list<string>, sizeBytes: int|null}  $snapshot
     */
    private function adopt(BackupDestination $destination, BackupSubject $subject, array $snapshot): bool
    {
        $taken = CarbonImmutable::parse($snapshot['time'])->utc();
        $reason = BackupReason::tryFrom((string) SnapshotTags::value($snapshot['tags'], 'reason')) ?? BackupReason::Manual;
        $instance = $this->instance($destination, $snapshot['tags']);

        // What a restore was about to replace isn't the latest state; it stays in the list of snapshots.
        if (! $instance instanceof ServiceInstance || $reason === BackupReason::PreRestore || $taken->lt($this->since())) {
            return false;
        }

        $source = $instance->service->source;

        if (SnapshotFloor::isEmpty($subject, $source instanceof DatabaseSource ? $source->engine : null, $snapshot['sizeBytes'])) {
            return false;
        }

        $volume = $subject === BackupSubject::Volume
            ? Volume::query()->where('service_instance_id', $instance->id)->where('public_id', SnapshotTags::value($snapshot['tags'], 'volume'))->first()
            : null;

        if ($subject === BackupSubject::Volume && ! $volume instanceof Volume) {
            return false;
        }

        return DB::transaction(function () use ($destination, $subject, $snapshot, $taken, $reason, $instance, $volume): bool {
            BackupDestination::query()->whereKey($destination->id)->lockForUpdate()->firstOrFail();

            // Runs keep restic's short id.
            if (BackupRun::query()->where('destination_id', $destination->id)->where('snapshot_id', 'like', substr($snapshot['id'], 0, 8).'%')->exists()) {
                return false;
            }

            // The restored database can hold this very backup as still running.
            $run = BackupRun::query()->where('service_instance_id', $instance->id)->where('subject', $subject->value)->where('volume_id', $volume?->id)
                ->whereIn('status', BackupRunStatus::nonTerminal())->lockForUpdate()->first() ?? new BackupRun;
            $run->forceFill([
                'team_id' => $destination->team_id,
                'destination_id' => $destination->id,
                'subject' => $subject,
                'service_instance_id' => $instance->id,
                'volume_id' => $volume?->id,
                'reason' => $reason,
                'server_id' => Server::query()->where('team_id', $destination->team_id)->where('public_id', SnapshotTags::value($snapshot['tags'], 'server'))->value('id'),
                'snapshot_id' => substr($snapshot['id'], 0, 8),
                'size_bytes' => $snapshot['sizeBytes'],
                'created_at' => $taken,
            ])->save();

            if ($run->status !== BackupRunStatus::Running) {
                $run->transitionTo(BackupRunStatus::Running);
            }

            $run->transitionTo(BackupRunStatus::Succeeded);
            $run->forceFill(['started_at' => $taken, 'finished_at' => $taken])->save();

            return true;
        });
    }

    /** The newest change each archive holds, for what the recovery says about the loss. */
    private function archives(BackupDestination $destination, ResticTarget $target): void
    {
        $archives = WalArchive::query()->where('destination_id', $destination->id)->where('enabled', true)->with('serviceInstance')->get();

        if ($archives->isEmpty()) {
            return;
        }

        $newest = [];

        foreach ($this->restic->snapshots($target, ['kind:wal']) as $snapshot) {
            $instance = $this->instance($destination, $snapshot['tags']);
            $newest[$instance->id ?? 0] ??= CarbonImmutable::parse($snapshot['time'])->utc(); // newest first
        }

        foreach ($archives as $archive) {
            $archived = $newest[$archive->service_instance_id] ?? null;

            if ($archived instanceof CarbonImmutable && $archive->last_archived_at?->gte($archived) !== true) {
                $archive->forceFill(['last_archived_at' => $archived])->save();
            }
        }
    }

    /**
     * @param  list<string>  $tags
     */
    private function instance(BackupDestination $destination, array $tags): ?ServiceInstance
    {
        return ServiceInstance::query()
            ->where('team_id', $destination->team_id)
            ->whereNull('removed_at')
            ->whereRelation('service', 'public_id', SnapshotTags::value($tags, 'service'))
            ->whereRelation('environment', 'public_id', SnapshotTags::value($tags, 'environment'))
            ->with('service')
            ->first();
    }

    /** From when on the restored database can lack backups; older ones it lacks were removed from it. */
    private function since(): CarbonImmutable
    {
        return once(static function (): CarbonImmutable {
            $own = BackupRun::query()->where('subject', BackupSubject::ControlPlane->value)->where('status', BackupRunStatus::Succeeded->value)->max('created_at');

            return is_string($own) ? CarbonImmutable::parse($own)->subHours(self::OVERLAP_HOURS) : CarbonImmutable::createFromTimestampUTC(0);
        });
    }
}
