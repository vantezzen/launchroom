<?php

declare(strict_types=1);

namespace App\Data\Protocol\V1;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

/**
 * Report `events[].request` (feature `cronRequest`, D139): how one request
 * of a request-path cron went. `status` is the app's answer (none when it
 * didn't answer), `body` the start of the answer as text (launchroomd's
 * snippet; the dashboard masks it like a log line before showing it),
 * `error` a secret-free reason when there was no answer.
 */
final class CronRequestOutcome extends Data
{
    public function __construct(
        #[Min(0)]
        public int $durationMs = 0,
        #[Min(100), Max(599)]
        public int|Optional $status = new Optional,
        #[Max(1024)]
        public string|Optional $body = new Optional,
        #[Max(256)]
        public string|Optional $error = new Optional,
    ) {}

    public function statusCode(): ?int
    {
        return is_int($this->status) ? $this->status : null;
    }

    public function bodyText(): ?string
    {
        return is_string($this->body) && $this->body !== '' ? $this->body : null;
    }

    public function errorText(): ?string
    {
        return is_string($this->error) && $this->error !== '' ? $this->error : null;
    }
}
