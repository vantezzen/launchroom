<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * An OAuth refusal with its registered error code (RFC 6749 §4.1.2.1, §5.2,
 * RFC 7591 §3.2.2). The message is shown to the person or returned as
 * `error_description`. `redirectUri` is set once the app and its redirect
 * URI checked out: only then the authorization page sends the error back.
 */
final class OAuthError extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 400,
        public readonly ?string $redirectUri = null,
        public readonly ?string $state = null,
    ) {
        parent::__construct($message);
    }
}
