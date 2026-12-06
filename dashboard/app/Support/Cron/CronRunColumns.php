<?php

declare(strict_types=1);

namespace App\Support\Cron;

use App\Data\Protocol\V1\CronRequestOutcome;
use Closure;

/**
 * The `cron_runs` columns of a request-path cron's outcome (D139), from a
 * reported event or a Run now result. The answer's snippet (at most 1 KiB)
 * goes through $mask first, the deployment's log masker, so the values of
 * the cron's secrets are stored as `***` like in its logs.
 */
final class CronRunColumns
{
    /**
     * @param  Closure(string): string  $mask
     * @return array{http_status: int|null, duration_ms: int, response_snippet: string|null, request_error: string|null}
     */
    public static function request(CronRequestOutcome $outcome, Closure $mask): array
    {
        $body = $outcome->bodyText();
        $body = $body === null ? null : $mask(mb_substr($body, 0, 1024));
        $error = $outcome->errorText();

        return [
            'http_status' => $outcome->statusCode(),
            'duration_ms' => max(0, $outcome->durationMs),
            'response_snippet' => is_string($body) ? mb_substr($body, 0, 1024) : null,
            'request_error' => $error === null ? null : mb_substr($error, 0, 256),
        ];
    }
}
