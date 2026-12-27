<?php

declare(strict_types=1);

namespace App\Services\Transfers;

use App\Data\Protocol\V1\Resources;
use App\Data\Protocol\V1\Tasks\DbExportSpec;
use App\Data\Protocol\V1\Tasks\DbImportSource;
use App\Data\Protocol\V1\Tasks\DbImportSpec;
use App\Data\Protocol\V1\Tasks\FileOwner;
use App\Data\Protocol\V1\Tasks\TaskSpec;
use App\Data\Protocol\V1\Tasks\TransferRef;
use App\Data\Protocol\V1\Tasks\TransferStreamRef;
use App\Data\Protocol\V1\Tasks\TransferTarget;
use App\Data\Protocol\V1\Tasks\VolumeExportSpec;
use App\Data\Protocol\V1\Tasks\VolumeImportSpec;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskPurpose;
use App\Exceptions\DomainRuleViolation;
use App\Models\Backups\BackupDestination;
use App\Models\DaemonTask;
use App\Models\Server;
use App\Models\Transfers\DataTransfer;
use App\Services\Backups\BackupTasks;
use App\Services\Tasks\DaemonTasks;
use App\Support\Protocol\Grammar;
use App\Support\PublicId;
use InvalidArgumentException;

/**
 * Creates the data import and export tasks (D55, docs/14 §12.2), pinned to
 * the server that holds the data. A backup destination's credentials are
 * sealed at lease time. A connection URL or a remote file's URL (D134) to
 * import from is the exception: the dashboard never keeps it, so the caller
 * seals it to the server
 * (App\Support\Crypto\TaskSealer, a TaskEnv holding exactly SOURCE_URL) for
 * a task id reserved with {@see self::reserveTaskId()}, and it waits sealed
 * until the task exists.
 */
final readonly class TransferTasks
{
    /**
     * The engine's own databases an import never writes into (protocol
     * DbImportSpec.targetDatabase, launchroomd refuses them too).
     */
    private const array SYSTEM_DATABASES = [
        'postgres' => ['template0', 'template1'],
        'mysql' => ['mysql', 'information_schema', 'performance_schema', 'sys'],
        'mariadb' => ['mysql', 'information_schema', 'performance_schema', 'sys'],
        'mongodb' => ['admin', 'config', 'local'],
    ];

    public function __construct(
        private BackupTasks $backupTasks,
        private DaemonTasks $tasks,
    ) {}

    public static function reserveTaskId(): string
    {
        return PublicId::generate(DaemonTask::publicIdPrefix());
    }

    /**
     * @param  string  $engine  an importable engine ({@see ImportTarget::importEngine()})
     */
    public function inspectDatabase(Server $server, int $teamId, string $engine, string $workloadId, ?string $taskId = null, ?string $sealedUrl = null): DaemonTask
    {
        return $this->inspectDatabaseSource($server, $teamId, $engine, $workloadId, $sealedUrl === null ? null : DbImportSource::url($sealedUrl), null, $taskId);
    }

    /**
     * An inspection of the target (a logical database of it with
     * $targetDatabase) and, with a url or remote_file source, of the source.
     * A remote file source or a target database needs a server that
     * announced {@see DaemonFeature::ProjectImports}.
     *
     * @param  string  $engine  an importable engine ({@see ImportTarget::importEngine()})
     */
    public function inspectDatabaseSource(Server $server, int $teamId, string $engine, string $workloadId, ?DbImportSource $source, ?string $targetDatabase, ?string $taskId, ?string $profile = null): DaemonTask
    {
        if ($source?->kind === 'file') {
            throw new InvalidArgumentException('Inspections check url and remote_file sources only.');
        }

        return $this->create($server, $teamId, new DbImportSpec(
            mode: 'inspect',
            engine: $engine,
            workload: $workloadId,
            resources: $this->resources(),
            source: $source,
            targetDatabase: $this->targetDatabase($engine, $targetDatabase),
            profile: $profile,
        ), config()->integer('launchroom.transfers.inspect_timeout_seconds'), publicId: $taskId);
    }

    public function inspectVolume(Server $server, int $teamId, string $volumeId): DaemonTask
    {
        return $this->create($server, $teamId, new VolumeImportSpec('inspect', $volumeId), config()->integer('launchroom.transfers.inspect_timeout_seconds'));
    }

    /**
     * @param  string  $engine  an importable engine ({@see ImportTarget::importEngine()})
     */
    public function importDatabase(Server $server, int $teamId, string $engine, string $workloadId, ?DataTransfer $file, ?string $sealedUrl, bool $replace, ?string $taskId): DaemonTask
    {
        if ($file instanceof DataTransfer !== ($sealedUrl === null)) {
            throw new InvalidArgumentException('An import reads exactly one of a file and a URL.');
        }

        $source = $file instanceof DataTransfer ? DbImportSource::file(TransferRef::of($file)) : DbImportSource::url((string) $sealedUrl);

        return $this->importDatabaseSource($server, $teamId, $engine, $workloadId, $source, $replace, null, $taskId);
    }

    /**
     * An import from any source, into the service's own database or, with
     * $targetDatabase, into another logical database of it (created when
     * missing; `replace` drops only that one). A remote file source or a
     * target database needs a server that announced
     * {@see DaemonFeature::ProjectImports}.
     *
     * @param  string  $engine  an importable engine ({@see ImportTarget::importEngine()})
     */
    public function importDatabaseSource(Server $server, int $teamId, string $engine, string $workloadId, DbImportSource $source, bool $replace, ?string $targetDatabase, ?string $taskId, ?string $profile = null, bool $parallel = false): DaemonTask
    {
        return $this->create($server, $teamId, new DbImportSpec(
            mode: 'import',
            engine: $engine,
            workload: $workloadId,
            resources: $this->resources($parallel),
            source: $source,
            targetDatabase: $this->targetDatabase($engine, $targetDatabase),
            replace: $replace ?: null,
            profile: $profile,
            parallel: $parallel ?: null,
        ), config()->integer('launchroom.transfers.task_timeout_seconds'), publicId: $taskId);
    }

    /**
     * The copy of a major database upgrade (D148): every database of the
     * old version's workload into the new one on the same server, verified
     * by exact row counts.
     */
    public function copyWorkload(Server $server, int $teamId, string $engine, string $targetWorkloadId, string $sourceWorkloadId, bool $parallel): DaemonTask
    {
        return $this->create($server, $teamId, new DbImportSpec(
            mode: 'import',
            engine: $engine,
            workload: $targetWorkloadId,
            resources: $this->resources($parallel),
            source: DbImportSource::workload($sourceWorkloadId),
            replace: true,
            parallel: $parallel ?: null,
        ), config()->integer('launchroom.transfers.task_timeout_seconds'), purpose: DaemonTaskPurpose::DatabaseUpgrade);
    }

    /**
     * @param  array{uid: int, gid: int}|null  $owner
     */
    public function importVolume(Server $server, int $teamId, string $volumeId, DataTransfer $file, bool $replace, int $stripComponents, ?array $owner): DaemonTask
    {
        return $this->create($server, $teamId, new VolumeImportSpec(
            mode: 'import',
            volume: $volumeId,
            file: TransferRef::of($file),
            replace: $replace ?: null,
            stripComponents: $stripComponents > 0 ? $stripComponents : null,
            owner: $owner === null ? null : new FileOwner($owner['uid'], $owner['gid']),
        ), config()->integer('launchroom.transfers.task_timeout_seconds'));
    }

    /**
     * Writes a volume from what another server sends at the same time
     * (D170), replacing what is there. $attempts is how often it may start.
     */
    public function importStream(Server $server, int $teamId, string $volumeId, DataTransfer $stream, int $attempts): DaemonTask
    {
        return $this->create($server, $teamId, new VolumeImportSpec(
            mode: 'import',
            volume: $volumeId,
            replace: true,
            stream: TransferStreamRef::of($stream, $stream->expect_bytes ?? 0),
        ), config()->integer('launchroom.transfers.stream_timeout_seconds'), attempts: $attempts);
    }

    /** Sends a stopped volume to the server that reads the stream (D170). */
    public function exportStream(Server $server, int $teamId, string $volumeId, DataTransfer $stream): DaemonTask
    {
        return $this->create($server, $teamId, new VolumeExportSpec(transfer: TransferTarget::of($stream), volume: $volumeId), config()->integer('launchroom.transfers.stream_timeout_seconds'));
    }

    /**
     * Copies another platform's volume $foreignVolume on the same server
     * into the volume (D142): read-only, while its containers are stopped.
     */
    public function importForeignVolume(Server $server, int $teamId, string $volumeId, string $foreignVolume, bool $replace): DaemonTask
    {
        if (! $server->supportsDaemonFeature(DaemonFeature::ForeignVolumeCopy)) {
            throw DomainRuleViolation::on('server', "Reading the old platform’s volumes isn’t allowed on {$server->name} right now. Run ./launchroom host-inspection on --volumes there, then try again.");
        }

        return $this->create($server, $teamId, new VolumeImportSpec(
            mode: 'import',
            volume: $volumeId,
            replace: $replace ?: null,
            foreignVolume: $foreignVolume,
        ), config()->integer('launchroom.transfers.task_timeout_seconds'));
    }

    /**
     * A live dump ($workloadId) or a backup ($snapshot from $destination).
     */
    public function exportDatabase(Server $server, int $teamId, string $engine, ?string $workloadId, ?string $snapshot, ?BackupDestination $destination, DataTransfer $transfer): DaemonTask
    {
        return $this->create($server, $teamId, new DbExportSpec(
            engine: $engine,
            transfer: TransferTarget::of($transfer),
            workload: $workloadId,
            snapshot: $snapshot,
            destination: $destination instanceof BackupDestination ? $this->backupTasks->destination($destination, $server) : null,
        ), config()->integer('launchroom.transfers.task_timeout_seconds'), $destination);
    }

    /**
     * @param  'live'|'pause'|null  $consistency
     */
    public function exportVolume(Server $server, int $teamId, ?string $volumeId, ?string $consistency, ?string $snapshot, ?BackupDestination $destination, DataTransfer $transfer): DaemonTask
    {
        return $this->create($server, $teamId, new VolumeExportSpec(
            transfer: TransferTarget::of($transfer),
            volume: $volumeId,
            consistency: $snapshot === null ? $consistency : null,
            snapshot: $snapshot,
            destination: $destination instanceof BackupDestination ? $this->backupTasks->destination($destination, $server) : null,
        ), config()->integer('launchroom.transfers.task_timeout_seconds'), $destination);
    }

    /**
     * @throws InvalidArgumentException when the name isn't a database identifier or is a system database
     */
    private function targetDatabase(string $engine, ?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        if (preg_match(Grammar::DATABASE_IDENT, $name) !== 1) {
            throw new InvalidArgumentException('A target database name has 1 to 63 letters, digits and underscores.');
        }

        if (in_array(strtolower($name), self::SYSTEM_DATABASES[$engine] ?? [], true)) {
            throw new InvalidArgumentException("{$name} is a system database of {$engine}.");
        }

        return $name;
    }

    /**
     * The throwaway's limits; a parallel copy (D145) gets more CPUs, within
     * the server's own.
     */
    private function resources(bool $parallel = false): Resources
    {
        return new Resources(
            $parallel ? max(config()->float('launchroom.transfers.resources.cpus'), config()->float('launchroom.imports.parallel_copy_cpus')) : config()->float('launchroom.transfers.resources.cpus'),
            config()->integer('launchroom.transfers.resources.memory_mb'),
            config()->integer('launchroom.transfers.resources.pids'),
        );
    }

    private function create(Server $server, int $teamId, TaskSpec $spec, int $timeoutSeconds, ?BackupDestination $destination = null, ?string $publicId = null, ?DaemonTaskPurpose $purpose = null, ?int $attempts = null): DaemonTask
    {
        return $this->tasks->create(
            $teamId,
            $spec,
            $timeoutSeconds,
            pin: $server,
            seal: $destination instanceof BackupDestination ? BackupTasks::seal($destination) : null,
            purpose: $purpose,
            publicId: $publicId,
            attempts: $attempts,
        );
    }
}
