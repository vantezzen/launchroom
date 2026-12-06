<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Data\Services\CronRequest;
use Spatie\LaravelData\Data;

/**
 * A command the source runs on a schedule inside a service's container
 * (`shell -c command`). `composeService` names the stack's service it runs in.
 * With `request` the source requests a path on the service instead (Vercel
 * crons, D139): `command` then only describes it (`GET /api/cron`).
 */
final class SourceSchedule extends Data
{
    public function __construct(
        public string $name,
        public string $command,
        /** Five fields or a macro; null when the source has no readable schedule. */
        public ?string $cron = null,
        public string $timeZone = 'UTC',
        /** `sh` or `bash`, the shell the source runs the command with. */
        public string $shell = 'sh',
        public ?int $timeoutSeconds = null,
        public bool $enabled = true,
        public ?string $composeService = null,
        /** A request-path cron: the path (and headers) requested on the service's private address. */
        public ?CronRequest $request = null,
    ) {}
}
