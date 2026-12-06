<?php

declare(strict_types=1);

namespace App\Data\Services;

use App\Enums\CronRequestMethod;
use App\Support\Cron\CronRequestRules;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * What a request-path cron does at every due minute (D139,
 * `ScheduleSettings.request`): launchroomd requests `path` on its parent
 * app's private address and port on the environment network, never through
 * the public edge and never another host. Success is a 2xx answer. The
 * schedule's timeout applies (1 h when it has none). Checked by
 * {@see CronRequestRules} at every entry point.
 */
final class CronRequest extends Data
{
    /** The header Vercel sends its crons, filled from the app's CRON_SECRET. */
    public const string BEARER_SECRET_HEADER = 'Authorization';

    public const string BEARER_SECRET_VALUE = 'Bearer ${CRON_SECRET}';

    /**
     * @param  list<CronRequestHeader>  $headers
     */
    public function __construct(
        public string $path,
        public CronRequestMethod $method = CronRequestMethod::Get,
        #[DataCollectionOf(CronRequestHeader::class)]
        public array $headers = [],
    ) {}

    /**
     * Whether it sends `Authorization: Bearer ${CRON_SECRET}` (Vercel's convention).
     */
    public function sendsCronSecret(): bool
    {
        return array_any($this->headers, static fn (CronRequestHeader $header): bool => strcasecmp($header->name, self::BEARER_SECRET_HEADER) === 0 && $header->value === self::BEARER_SECRET_VALUE);
    }

    /**
     * "GET /api/cron" for lists and the canvas.
     */
    public function label(): string
    {
        return $this->method->value.' '.$this->path;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'path' => ['required', 'string', 'max:1024'],
            'headers' => ['array', 'max:16'],
            'headers.*.name' => ['required', 'string', 'max:64'],
            'headers.*.value' => ['present', 'string', 'max:4096'],
        ];
    }
}
