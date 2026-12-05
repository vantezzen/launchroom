<?php

declare(strict_types=1);

namespace App\Data\Imports\Pages;

use App\Data\Imports\MissingScope;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\SourceFailureReason;
use Spatie\LaravelData\Data;

/**
 * Props of `imports/discover` (status discovering): how far reading the
 * source got, a rate-limit pause with its resume time, or why it stopped.
 */
final class ImportDiscoverPageData extends Data
{
    /**
     * @param  list<MissingScope>  $missingScopes
     */
    public function __construct(
        public ImportRunHeaderData $run,
        public ?DiscoveryPhase $phase,
        public int $done,
        public ?int $total,
        /** Waiting for the source's rate limit: continues at this time (ISO 8601). */
        public ?string $resumeAt,
        /** Reading stopped; `error` says why. Null while it reads or waits. */
        public ?SourceFailureReason $failure,
        public ?string $error,
        public array $missingScopes,
        /** The token stopped working: the page offers to paste a new one (PUT imports/sources/{s}/token). */
        public bool $reconnect,
        public ImportSourceOptionData $option,
    ) {}
}
