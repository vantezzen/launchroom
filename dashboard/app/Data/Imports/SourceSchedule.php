<?php

declare(strict_types=1);

namespace App\Data\Imports;

use Spatie\LaravelData\Data;

/**
 * A command the source runs on a schedule inside a service's container
 * (`shell -c command`). `composeService` names the stack's service it runs in.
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
    ) {}
}
