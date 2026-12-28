<?php

declare(strict_types=1);

namespace App\Data\Systems;

use App\Enums\StatusTone;
use Spatie\LaravelData\Data;

/**
 * One thing launchroom runs without anyone (D167): a number (or nothing),
 * a title, one sentence, a link. `tone` Active when it runs, Idle when it
 * isn't set up (with what turns it on), Warning only for what the status
 * doesn't already count.
 */
final class HandledRowData extends Data
{
    public function __construct(
        /** backups | alerts | updates | certificates | security_updates | recoveries | hardening | watchdog | cpu */
        public string $key,
        public string $title,
        public string $sentence,
        public StatusTone $tone,
        /** The number that leads the row ("12"); null: the icon leads. */
        public ?string $value = null,
        /** What the number counts ("backups this week"). */
        public ?string $unit = null,
        public ?string $href = null,
        /** The link's words ("Open backups"). */
        public ?string $action = null,
    ) {}
}
