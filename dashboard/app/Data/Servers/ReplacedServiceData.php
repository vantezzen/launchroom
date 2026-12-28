<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Enums\Backups\RestoreRunStatus;
use App\Enums\ReplacedServiceKind;
use App\Enums\ReplacedServiceStatus;
use App\Models\Backups\RestoreRun;
use Spatie\LaravelData\Data;

/**
 * One service of `server_replacements.services` (docs/14 §5.3): what it
 * restores, the deployment that re-places it and how far it got.
 */
final class ReplacedServiceData extends Data
{
    /**
     * @param  array{snapshot: string, takenAt: string|null, pointInTime?: bool, restoredTo?: string|null}|null  $restore
     * @param  list<string>  $restoreRuns  public ids
     * @param  array{snapshot: string, takenAt: string|null, destination: int|null, bytes: int|null}|null  $fallback  the backup that was confirmed for when archived changes can't be replayed
     */
    public function __construct(
        public string $instance,
        public string $service,
        public string $name,
        public ReplacedServiceKind $kind,
        public ?array $restore,
        public array $restoreRuns,
        public ?string $deployment,
        public ReplacedServiceStatus $status,
        public ?string $message,
        public ?array $fallback = null,
    ) {}

    /** Whether the confirmed backup can take the place of $replay: it waits for its next attempt. */
    public function canUseBackup(RestoreRun $replay): bool
    {
        return $this->fallback !== null && $replay->status === RestoreRunStatus::Restoring && $replay->attempts > 0 && $replay->daemon_task_id === null;
    }

    /**
     * A copy with $changes applied (the stored rows are replaced, not edited).
     *
     * @param  array{status?: ReplacedServiceStatus, message?: string|null, deployment?: string|null, restore?: array<string, mixed>, restoreRuns?: list<string>}  $changes
     */
    public function changed(array $changes): self
    {
        return self::from([...$this->toArray(), ...$changes]);
    }
}
