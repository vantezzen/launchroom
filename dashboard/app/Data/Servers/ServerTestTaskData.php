<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Enums\DaemonTaskStatus;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

/** The newest server test task (`server_test`): running, failed or done. */
final class ServerTestTaskData extends Data
{
    public function __construct(
        public DaemonTaskStatus $status,
        public ?CarbonInterface $requestedAt,
        public ?CarbonInterface $finishedAt = null,
        public ?string $error = null,
    ) {}
}
