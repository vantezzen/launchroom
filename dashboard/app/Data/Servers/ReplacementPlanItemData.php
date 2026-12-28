<?php

declare(strict_types=1);

namespace App\Data\Servers;

use Spatie\LaravelData\Data;

/**
 * One service that lived on the dead server (docs/14 §5.3): stateful ones
 * come back from a backup or their archived changes, stateless ones are
 * re-placed.
 */
final class ReplacementPlanItemData extends Data
{
    public function __construct(
        public string $instanceId,
        public string $name,
        public bool $stateful,
        /** What it is restored from; null: it starts empty. */
        public ?ReplacementSourceData $restore,
        /** What is used instead when the new server can't replay archived changes. */
        public ?ReplacementSourceData $fallback,
        /** Why it can't be restored (no backup yet), if so. */
        public ?string $reason,
        /** Why point-in-time recovery isn't used although it is on. */
        public ?string $archiveReason,
    ) {}
}
