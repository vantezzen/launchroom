<?php

declare(strict_types=1);

namespace App\Data\Servers;

use App\Enums\DatabaseEngine;
use Spatie\LaravelData\Data;

/**
 * A container of a service on one of the instance's servers, with the
 * names people gave it (`./launchroom ps` and `console`, docs/11 §2.3).
 */
final class RunningContainerData extends Data
{
    public function __construct(
        /** The container's name on its server (names.WorkloadContainer). */
        public string $container,
        public string $project,
        public string $environment,
        public string $service,
        public string $projectSlug,
        public string $environmentSlug,
        public string $serviceSlug,
        public string $serverName,
        /** It runs on the server the dashboard is on. */
        public bool $here,
        /** Set for a managed database. */
        public ?DatabaseEngine $engine,
    ) {}

    /** "shop / production / umami-db". */
    public function fullName(): string
    {
        return "{$this->project} / {$this->environment} / {$this->service}";
    }
}
