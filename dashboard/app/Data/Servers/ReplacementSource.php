<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Data\Storage\DataSize;
use App\Enums\Backups\BackupSubject;
use Carbon\CarbonImmutable;

/**
 * What "Replace server" restores a service from (docs/14 §9.14): its latest
 * backup, or for a database with point-in-time recovery (`base_backup`) the
 * base backup the archived changes are replayed on.
 */
final readonly class ReplacementSource
{
    /**
     * @param  CarbonImmutable|null  $restoresTo  when the backup was taken, or the newest change archived
     * @param  array<int, string>  $volumes  snapshot by volume id (volume backups)
     * @param  array<string, DataSize>  $sizes  by the volume's public id
     * @param  CarbonImmutable|null  $completeTo  archives that kept up: nothing up to then is missing
     * @param  int|null  $destinationId  where it is stored; null: the service's backup destination
     */
    public function __construct(
        public BackupSubject $subject,
        public string $snapshot,
        public ?CarbonImmutable $restoresTo,
        public array $volumes = [],
        public array $sizes = [],
        public ?CarbonImmutable $completeTo = null,
        public ?int $destinationId = null,
    ) {}

    public function pointInTime(): bool
    {
        return $this->subject === BackupSubject::BaseBackup;
    }

    public function shortId(): string
    {
        return substr($this->snapshot, 0, 8);
    }
}
