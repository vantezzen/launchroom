<?php

declare(strict_types=1);

namespace App\Data\Systems;

use Spatie\LaravelData\Data;

/**
 * The Handled for you view (D167, docs/08 §26): what needs a person first,
 * then the servers, then what runs by itself, then this week's recoveries.
 */
final class HandledForYouData extends Data
{
    /**
     * @param  list<HandledServerData>  $servers  the dashboard's server first; empty for people who can't see servers
     * @param  list<HandledRowData>  $rows
     * @param  list<RecoveryStoryData>  $recoveries  this week's, newest first
     */
    public function __construct(
        public SystemStatusData $status,
        public array $servers,
        public array $rows,
        public array $recoveries,
        /** All of this week's recoveries (the list holds the newest few). */
        public int $recoveryCount,
    ) {}
}
