<?php

declare(strict_types=1);

namespace App\Data\Storage;

use App\Enums\Storage\StorageSuggestionKind;
use App\Support\Storage\SuggestionWords;
use Spatie\LaravelData\Data;

/** What to do about a service on a disk that is filling up (D170); there is one at most per service. */
final class StorageSuggestionData extends Data
{
    /**
     * @param  list<string>|null  $volumes  what moves; null is all of the service's data
     */
    public function __construct(
        /** The service instance: what "Move to another storage" acts on. */
        public string $instanceId,
        public string $service,
        public StorageSuggestionKind $kind,
        public string $title,
        public string $text,
        public string $serverId,
        /** The place it can go: a storage, or "own" for the server's built-in disk. */
        public ?string $target,
        public ?string $targetName,
        /** Free there after the move. */
        public ?int $freeAfterBytes,
        public ?array $volumes,
        /** What cleaning up would give back. */
        public ?int $reclaimableBytes,
        /** The size to look for in new storage. */
        public ?int $sizeBytes,
        /** The database's Maintenance settings: to clean up, or to look for unused space first. */
        public ?string $maintenanceHref,
        /** User docs page about adding a disk; null when a new disk isn't suggested. */
        public ?string $guide,
        /** The provider the guide is for; null for the general one. */
        public ?string $guideProvider,
        /** Why the server can't use another disk yet, as what to do. */
        public ?string $unavailable,
    ) {}

    /** One sentence, for alerts. */
    public function line(): string
    {
        return SuggestionWords::line($this);
    }
}
