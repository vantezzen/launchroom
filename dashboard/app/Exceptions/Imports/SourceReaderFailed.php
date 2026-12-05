<?php

declare(strict_types=1);

namespace App\Exceptions\Imports;

use App\Data\Imports\MissingScope;
use App\Enums\Imports\SourceFailureReason;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * A reader couldn't verify or read its source. The message is one
 * user-facing sentence and never holds the token, a value or a response
 * body (docs/09 R16): readers build it from constants and names.
 */
final class SourceReaderFailed extends RuntimeException
{
    /**
     * @param  list<MissingScope>  $missing
     */
    public function __construct(
        public readonly SourceFailureReason $reason,
        string $message,
        /** RateLimited: when the source accepts requests again. */
        public readonly ?CarbonImmutable $retryAt = null,
        public readonly array $missing = [],
    ) {
        parent::__construct($message);
    }

    public static function rateLimited(string $message, CarbonImmutable $retryAt): self
    {
        return new self(SourceFailureReason::RateLimited, $message, $retryAt);
    }

    /**
     * @param  list<MissingScope>  $missing
     */
    public static function missingScopes(string $message, array $missing): self
    {
        return new self(SourceFailureReason::MissingScope, $message, missing: $missing);
    }
}
