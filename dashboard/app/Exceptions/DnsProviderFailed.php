<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A DNS provider's API refused or failed a Set up DNS request (D156). The
 * message is user-facing and never holds the token.
 */
final class DnsProviderFailed extends RuntimeException
{
    public static function because(string $message): self
    {
        return new self($message);
    }
}
