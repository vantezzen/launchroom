<?php

declare(strict_types=1);

namespace App\Data\Hibernation;

use App\Enums\Hibernation\HibernationHold;
use App\Enums\Hibernation\HibernationState;
use Spatie\LaravelData\Data;

/**
 * A hibernation group as its server last reported it (docs/24 §12, §13.1),
 * with the last 24 hours as spans.
 */
final class HibernationStatusData extends Data
{
    /**
     * @param  list<HibernationSpanData>  $history
     */
    public function __construct(
        public HibernationState $state,
        public string $since,
        public bool $partial,
        public string $server,
        public int $freedMb,
        public ?string $hibernatesAt = null,
        public ?string $lastActivityAt = null,
        public ?HibernationHold $hold = null,
        /** Why Hibernate now isn't offered (a hold), as a sentence. */
        public ?string $holdText = null,
        public ?HibernationWakeData $lastWake = null,
        /** The latest refused wake when nothing woke since: "needs about 420 MB, the server has 90 MB". */
        public ?int $refusedNeedMb = null,
        public ?int $refusedAvailableMb = null,
        public array $history = [],
        public int $wakesToday = 0,
        public ?int $averageReadyMs = null,
    ) {}
}
