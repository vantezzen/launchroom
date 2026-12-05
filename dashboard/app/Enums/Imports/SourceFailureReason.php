<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * Why a reader couldn't verify or read a source (App\Exceptions\Imports\SourceReaderFailed).
 */
enum SourceFailureReason: string
{
    /** The address doesn't answer, or not over HTTPS/HTTP as expected. */
    case Unreachable = 'unreachable';
    /** The token is wrong, expired or revoked. */
    case Unauthorized = 'unauthorized';
    /** The token works but lacks a scope or role the import needs. */
    case MissingScope = 'missing_scope';
    /** The platform's API is switched off (Coolify's default). */
    case ApiDisabled = 'api_disabled';
    /** The source's rate limit is reached; discovery continues later. */
    case RateLimited = 'rate_limited';
    /** An answer launchroom doesn't understand (another version, a proxy page). */
    case UnexpectedResponse = 'unexpected_response';
}
