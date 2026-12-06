<?php

declare(strict_types=1);

namespace App\Data\Api\Imports;

use App\Data\Imports\MissingScope;
use App\Enums\Imports\DiscoveryPhase;
use App\Enums\Imports\SourceFailureReason;
use Spatie\LaravelData\Data;

/**
 * How far reading the source got (docs/25 §6.2): the phase, requests done
 * of the expected total, when a rate-limited reading continues, and why it
 * stopped.
 */
final class ImportDiscoveryData extends Data
{
    /**
     * @param  list<MissingScope>  $missingScopes
     */
    public function __construct(
        public ?DiscoveryPhase $phase,
        public int $done,
        public ?int $total,
        /** The source limited the requests: reading continues then. */
        public ?string $resumeAt,
        public ?SourceFailureReason $failure,
        public array $missingScopes,
        /** The reading stopped on the token: send a new one with PUT /import-sources/{source}/token. */
        public bool $reconnect,
    ) {}
}
