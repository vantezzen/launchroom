<?php

declare(strict_types=1);

namespace App\Services\Databases;

use App\Data\Services\DatabaseSource;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\Backups\BackupRunStatus;
use App\Enums\Backups\BackupSubject;
use App\Enums\Backups\RestoreRunStatus;
use App\Enums\DaemonFeature;
use App\Enums\DatabaseEngine;
use App\Enums\DatabaseFlavour;
use App\Enums\Databases\DatabaseUpgradeStatus;
use App\Enums\DeploymentPurpose;
use App\Enums\DeploymentStatus;
use App\Enums\Moves\MoveItemStatus;
use App\Enums\Storage\StoragePlanPurpose;
use App\Enums\Transfers\CopyRunStatus;
use App\Enums\Transfers\ImportRunStatus;
use App\Models\Backups\BackupRun;
use App\Models\Backups\RestoreRun;
use App\Models\Databases\DatabasePasswordRun;
use App\Models\Databases\DatabaseUpgradeRun;
use App\Models\Deployment;
use App\Models\Moves\ServerMoveItem;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Models\Storage\StorageMove;
use App\Models\Transfers\DataCopyRun;
use App\Models\Transfers\DataImportRun;
use App\Models\Volume;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Storage\DataSizes;
use App\Services\Storage\IncomingData;
use App\Support\Refusal;

/**
 * The rules of a major version upgrade (D148, docs/14 §15): which versions a
 * database can go to, whether it can go now, how big it is and how long its
 * apps stop. Permissions are the policy's (DatabaseUpgradeRunPolicy).
 *
 * - Engines: Postgres, MySQL, MariaDB and Meilisearch, copied with a logical dump of the
 *   old server loaded by the new version's tools (never pg_upgrade).
 *   Meilisearch (D161) is copied through a fresh dump of the old version,
 *   loaded by the new one. MongoDB, Redis, Valkey and ClickHouse aren't
 *   offered (§15.6).
 * - Versions: newer majors configured in `database_engines` (for a flavour,
 *   only those the flavour's image is pinned for). Postgres and MariaDB may
 *   skip majors (a logical dump loads into any newer one); MySQL goes one
 *   series at a time, as its upgrade rules ask (8.4 LTS to 9.7 LTS).
 *   Never a downgrade.
 */
final readonly class DatabaseUpgrades
{
    /** Bytes copied per minute for the estimate (dump and restore of the data directory's size). */
    public const int BYTES_PER_MINUTE = 1536 * 1024 * 1024;

    /** Stopping the apps, the switch and starting them again. */
    public const int BASE_SECONDS = 60;

    public function __construct(
        private DatabaseEngines $engines,
        private IncomingData $incoming,
    ) {}

    public static function supports(DatabaseEngine $engine): bool
    {
        return in_array($engine, [DatabaseEngine::Postgres, DatabaseEngine::MySql, DatabaseEngine::MariaDb, DatabaseEngine::Meilisearch], true);
    }

    /**
     * The versions $source can be upgraded to, nearest first.
     *
     * @return list<string>
     */
    public function targets(DatabaseSource $source): array
    {
        if (! self::supports($source->engine)) {
            return [];
        }

        $available = $this->engines->versions($source->engine, $source->flavour);
        $newer = array_values(array_filter($available, static fn (string $version): bool => version_compare($version, $source->version, '>')));
        sort($newer, SORT_NATURAL);

        // MySQL upgrades one release series at a time (its documented path).
        return $source->engine === DatabaseEngine::MySql ? array_slice($newer, 0, 1) : $newer;
    }

    /**
     * Why $instance can't be upgraded to $to right now, or null.
     */
    public function refusal(ServiceInstance $instance, ?string $to = null): ?Refusal
    {
        $instance->loadMissing(['service', 'environment']);
        $source = DatabaseWorkloads::source($instance);

        if (! $source instanceof DatabaseSource) {
            return Refusal::on('service', 'Only databases have major versions to upgrade.');
        }

        if (! self::supports($source->engine)) {
            return Refusal::on('service', "Upgrading {$source->engine->label()} to a new major version isn’t supported yet.");
        }

        $targets = $this->targets($source);

        if ($to !== null && ! in_array($to, $targets, true)) {
            return Refusal::on('version', $targets === []
                ? "{$source->label()} is the newest version launchroom offers."
                : "{$source->engine->label()} {$source->version} can go to ".implode(' or ', $targets).'.');
        }

        if ($targets === []) {
            return Refusal::on('version', "{$source->label()} is the newest version launchroom offers.");
        }

        if ($instance->environment->secrets_withheld) {
            return Refusal::on('service', 'Databases of fork previews can’t be upgraded. Upgrade the base environment’s database instead.');
        }

        if ($instance->stopped_at !== null) {
            return Refusal::on('service', "{$instance->service->name} is stopped. Start it, then upgrade it.");
        }

        if ($instance->environment->last_applied_revision_id === null) {
            return Refusal::on('service', "Deploy {$instance->environment->name} first, then upgrade {$instance->service->name}.");
        }

        $placement = DatabaseWorkloads::servingPlacement($instance);

        if (! $placement instanceof Placement) {
            return Refusal::on('service', "{$instance->service->name} isn’t running. Deploy it first, then upgrade it.");
        }

        if (! $placement->server->supportsDaemonFeature(DaemonFeature::DbUpgrade)) {
            return Refusal::on('server', "Update {$placement->server->name} in Settings → Updates to upgrade databases.");
        }

        if (! $this->volume($instance) instanceof Volume) {
            return Refusal::on('service', "{$instance->service->name} has no data volume on a server yet.");
        }

        return $this->busy($instance) ?? $this->noRoom($instance);
    }

    /** The old and the new version exist next to each other on the database's storage (D170). */
    private function noRoom(ServiceInstance $instance): ?Refusal
    {
        $volume = $this->volume($instance);

        if (! $volume instanceof Volume) {
            return null;
        }

        $refusal = $this->incoming->refusal($instance, $volume, DataSizes::live($instance, [$volume])[$volume->public_id], StoragePlanPurpose::DatabaseUpgrade, replaces: false);

        return $refusal === null ? null : Refusal::on('service', "The old and the new version need room next to each other. {$refusal}");
    }

    /**
     * Something else works on the database right now, or null.
     */
    public function busy(ServiceInstance $instance): ?Refusal
    {
        $open = DatabaseUpgradeRun::openFor($instance->id);

        if ($open instanceof DatabaseUpgradeRun) {
            return Refusal::conflict($open->status->inProgress() || $open->status === DatabaseUpgradeStatus::RollingBack
                ? "An upgrade of {$instance->service->name} is already running."
                : "{$instance->service->name} can still go back to {$open->engine->label()} {$open->from_version}. Keep {$open->to_version} first, then upgrade again.");
        }

        $changing = DatabasePasswordRun::blocks($instance->id, 'Upgrade');

        if ($changing !== null) {
            return Refusal::conflict($changing);
        }

        $moving = array_values(array_map(static fn (MoveItemStatus $status): string => $status->value, array_filter(MoveItemStatus::cases(), static fn (MoveItemStatus $status): bool => $status->isActive())));

        return match (true) {
            DataImportRun::query()->where('service_instance_id', $instance->id)->whereIn('status', ImportRunStatus::nonTerminal())->exists(),
            RestoreRun::query()->where('target_service_instance_id', $instance->id)->whereIn('status', RestoreRunStatus::nonTerminal())->exists() => Refusal::conflict('An import or restore of this database is running. Upgrade once it has finished.'),
            DataCopyRun::query()->where('target_service_instance_id', $instance->id)->whereIn('status', CopyRunStatus::nonTerminal())->exists() => Refusal::conflict('A copy into this database is running. Upgrade once it has finished.'),
            ServerMoveItem::query()->where('service_instance_id', $instance->id)->whereIn('status', $moving)->exists() => Refusal::conflict('This database is moving to another server. Upgrade once the move has finished.'),
            Deployment::query()->where('service_instance_id', $instance->id)->whereIn('status', DeploymentStatus::values([DeploymentStatus::Queued, ...DeploymentStatus::inFlight()]))->exists() => Refusal::conflict("A deployment of {$instance->service->name} is running. Upgrade once it has finished."),
            StorageMove::openFor($instance->id) instanceof StorageMove => Refusal::conflict('The data of this database is moving to another storage. Upgrade once the move has finished.'),
            BackupRun::query()->where('service_instance_id', $instance->id)->whereIn('status', BackupRunStatus::nonTerminal())->where('subject', '!=', BackupSubject::BaseBackup->value)->exists() => Refusal::conflict('A backup of this database is running. Upgrade once it has finished.'),
            default => null,
        };
    }

    /** The database's data volume (managed: exactly one), placed on a server. */
    public function volume(ServiceInstance $instance): ?Volume
    {
        return Volume::query()
            ->where('service_instance_id', $instance->id)
            ->whereNull('removed_at')
            ->whereNull('pending_at')
            ->whereNotNull('server_id')
            ->orderBy('id')
            ->first();
    }

    /**
     * How much data the copy moves: the latest dump's size, else what the
     * volume reported, else null.
     */
    public function sizeBytes(ServiceInstance $instance): ?int
    {
        $dump = BackupRun::query()
            ->where('service_instance_id', $instance->id)
            ->where('status', BackupRunStatus::Succeeded->value)
            ->where('subject', BackupSubject::Database->value)
            ->whereNull('volume_id')
            ->whereNotNull('size_bytes')
            ->latest('finished_at')
            ->orderByDesc('id')
            ->value('size_bytes');

        if (is_numeric($dump)) {
            return (int) $dump;
        }

        return $this->volume($instance)?->size_bytes;
    }

    /**
     * Roughly how long the apps stop, in seconds (rounded up to minutes):
     * stopping, switching and starting plus the copy.
     */
    public static function estimatedStopSeconds(?int $bytes): ?int
    {
        if ($bytes === null || $bytes < 0) {
            return null;
        }

        $seconds = self::BASE_SECONDS + (int) ceil($bytes / self::BYTES_PER_MINUTE * 60);

        return (int) ceil($seconds / 60) * 60;
    }

    /** Whether the copy runs with several jobs (D145): Postgres above the import threshold, on a server that can. */
    public static function parallel(DatabaseSource $source, Placement $placement, ?int $bytes): bool
    {
        return $source->engine === DatabaseEngine::Postgres
            && $bytes !== null
            && $bytes >= config()->integer('launchroom.imports.parallel_copy_min_bytes')
            && $placement->server->supportsDaemonFeature(DaemonFeature::FinalCopy);
    }

    /** The flavour's extension in words for the review ("pgvector stays installed"). */
    public static function flavourNote(DatabaseSource $source, string $to): ?string
    {
        return $source->flavour instanceof DatabaseFlavour
            ? "{$source->flavour->label()} comes along: the new image has it for {$source->engine->label()} {$to}."
            : null;
    }

    /** The staged deployments of upgrades that haven't switched (never promoted by hand). */
    public static function isUpgradeTarget(Deployment $deployment): bool
    {
        return $deployment->purpose === DeploymentPurpose::DatabaseUpgrade && $deployment->status !== DeploymentStatus::Active;
    }
}
