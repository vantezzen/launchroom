<?php

declare(strict_types=1);

namespace App\Data\Imports;

use App\Enums\Imports\SourceServiceKind;
use Spatie\LaravelData\Data;

/**
 * One service at the source (docs/25 §3). Commands are the source's
 * strings (the platforms run them through a shell); the planner turns
 * them into argv.
 */
final class SourceService extends Data
{
    /**
     * @param  list<SourceSchedule>  $tasks  commands the source runs on a schedule in this service's container
     * @param  list<SourceVolume>  $volumes
     * @param  list<SourceDomain>  $domains
     * @param  list<SourceVariable>  $variables
     * @param  list<string>  $hostnames  how others reach it (`api-xyz`, `api.railway.internal`), optionally `host:port`
     * @param  list<string>  $dependsOn  refs of services or databases the source links it to explicitly
     * @param  list<SourceUnsupported>  $unsupported
     */
    public function __construct(
        public string $ref,
        public string $name,
        public SourceServiceKind $kind,
        public ?SourceGit $git = null,
        public ?SourceImage $image = null,
        public ?SourceBuild $build = null,
        public ?SourceCompose $compose = null,
        public ?string $start = null,
        /** Runs before each release (pre-deploy command). */
        public ?string $release = null,
        public ?int $port = null,
        public ?string $healthPath = null,
        public ?int $replicas = null,
        /** Cron services: the five-field expression (or a macro) the whole service runs on. */
        public ?string $schedule = null,
        /** The schedule's IANA time zone. */
        public string $timeZone = 'UTC',
        public array $tasks = [],
        public array $volumes = [],
        public array $domains = [],
        public array $variables = [],
        public array $hostnames = [],
        public array $dependsOn = [],
        public array $unsupported = [],
        /** Kind `template`: the built-in template it becomes, with the source's values. */
        public ?SourceTemplate $template = null,
    ) {}
}
