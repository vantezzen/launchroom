<?php

declare(strict_types=1);

namespace App\Data\Blueprints;

use App\Data\Services\BucketSettings;
use App\Data\Services\ConfigFile;
use App\Data\Services\ExternalSource;
use App\Data\Services\HealthcheckSettings;
use App\Data\Services\ScheduleSettings;
use App\Data\Services\TmpfsMount;
use App\Enums\Backups\VolumeConsistency;
use App\Enums\ServiceKind;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * One service of a ProjectBlueprint (docs/17 §1). Exactly one of `image`
 * (image services), `build` (app services from the import's repository) and
 * `database` (managed databases) is set; workers and crons name their app in
 * `parent`, and crons run on `schedule`.
 */
final class BlueprintService extends Data
{
    /**
     * @param  list<string>|null  $entrypoint  argv
     * @param  list<string>|null  $startCommand  argv
     * @param  list<string>|null  $releaseCommand  argv, before each release
     * @param  list<string>  $capabilities  within launchroomd's allow-list
     * @param  list<string>  $volumes  mount paths
     * @param  list<BlueprintVariable>  $variables
     * @param  list<BlueprintConnection>  $connections
     * @param  list<BlueprintNote>  $notes
     * @param  list<ConfigFile>  $files  config files written into the container (D65)
     * @param  list<BlueprintVariable>  $provides  what a connection to it injects, referencing its own variables (D65)
     * @param  VolumeConsistency|null  $backupConsistency  how backups read its volumes (null: the default, live)
     * @param  list<TmpfsMount>  $tmpfs  in-memory folders (D130)
     * @param  list<BlueprintDomain>  $domains  custom domains to add, besides `domain`
     * @param  list<int>  $privatePorts  more ports other services reach besides `port`, never routed (D137)
     * @param  list<BlueprintFirewallException>  $firewallExceptions  templates only: web firewall exceptions (D137)
     * @param  list<BucketSettings>  $buckets  Bucket services: the buckets (D144)
     */
    public function __construct(
        public string $key,
        public string $name,
        public ServiceKind $kind,
        public ?string $logo = null,
        public ?string $image = null,
        public ?BlueprintBuild $build = null,
        public ?BlueprintDatabase $database = null,
        public ?string $parent = null,
        public ?int $port = null,
        public bool $public = false,
        public ?string $domain = null,
        public ?array $entrypoint = null,
        public ?array $startCommand = null,
        public ?HealthcheckSettings $healthcheck = null,
        public ?BlueprintScaling $scaling = null,
        public array $capabilities = [],
        public array $volumes = [],
        public array $variables = [],
        public array $connections = [],
        public array $notes = [],
        public array $files = [],
        public array $provides = [],
        public ?VolumeConsistency $backupConsistency = null,
        /** Compose `stop_grace_period` (1 to 300 s); null: launchroom's default. */
        public ?int $stopTimeoutSeconds = null,
        /** Compose `stop_signal` when not SIGTERM. */
        public ?string $stopSignal = null,
        /** Compose `shm_size` in MB (D130). */
        public ?int $shmSizeMb = null,
        /** Compose `tmpfs` (D130). */
        public array $tmpfs = [],
        /** Compose `user` (D130). */
        public ?string $user = null,
        public ?array $releaseCommand = null,
        /** Crons: when the job runs (D51, D131). */
        public ?ScheduleSettings $schedule = null,
        public array $domains = [],
        /** Imports: where the service came from, stored as `services.imported_from` (D134). */
        public ?BlueprintOrigin $origin = null,
        public array $privatePorts = [],
        public array $firewallExceptions = [],
        #[DataCollectionOf(BucketSettings::class)]
        public array $buckets = [],
        /** External services: the preset, a key/values preset's keys and the previews choice (D159). Values are `variables`. */
        public ?ExternalSource $external = null,
    ) {}

    /**
     * Every custom domain it gets: `domain` and `domains`.
     *
     * @return list<BlueprintDomain>
     */
    public function allDomains(): array
    {
        return $this->domain === null || $this->domain === '' ? $this->domains : [new BlueprintDomain($this->domain), ...$this->domains];
    }
}
