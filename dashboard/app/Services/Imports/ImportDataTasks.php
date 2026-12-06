<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Data\Imports\PlannedDataItem;
use App\Data\Imports\SourceBackupFile;
use App\Data\Protocol\V1\Tasks\DbImportSource;
use App\Data\Protocol\V1\Tasks\TransferRef;
use App\Enums\DaemonFeature;
use App\Enums\Imports\DataPath;
use App\Exceptions\DomainRuleViolation;
use App\Models\DaemonTask;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Transfers\DataTransfer;
use App\Services\Transfers\DatabasePreparations;
use App\Services\Transfers\TransferTasks;
use App\Support\Crypto\TaskSealer;
use App\Support\Imports\PresignedUrl;
use App\Support\Imports\SealedValues;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * The db_import tasks of an import's database items (docs/25 §4): reach
 * (inspect source and target), copy (import with replace into the
 * service's database or a named one) and verify (inspect the target).
 * The source is sealed to the server for a reserved task id right here: a
 * connection URL revealed from the run's vault, or a presigned link to the
 * source's backup file made now. Neither is ever stored readable.
 */
final readonly class ImportDataTasks
{
    public function __construct(
        private TransferTasks $tasks,
    ) {}

    /**
     * Where the item's database runs: its serving placement, or the one
     * started alone for the import. Null while it isn't running.
     */
    public function placement(ServiceInstance $instance): ?Placement
    {
        return DatabasePreparations::importPlacement($instance);
    }

    /**
     * @throws DomainRuleViolation when the server's launchroomd is too old
     */
    public function reach(int $teamId, PlannedDataItem $item, Placement $placement, SealedValues $values): DaemonTask
    {
        $server = $this->server($placement, $item);
        $taskId = TransferTasks::reserveTaskId();

        return $this->tasks->inspectDatabaseSource($server, $teamId, $item->dumpEngine, $placement->workload_id, $this->source($item, $server, $taskId, $values), $item->targetDatabase, $taskId);
    }

    /**
     * @throws DomainRuleViolation when the server's launchroomd is too old
     */
    public function copy(int $teamId, PlannedDataItem $item, Placement $placement, SealedValues $values): DaemonTask
    {
        $server = $this->server($placement, $item);
        $taskId = TransferTasks::reserveTaskId();

        return $this->tasks->importDatabaseSource($server, $teamId, $item->dumpEngine, $placement->workload_id, $this->source($item, $server, $taskId, $values), true, $item->targetDatabase, $taskId);
    }

    /**
     * The copy of an upload path: the file the user uploaded for this
     * database, into its target database like a copy from the source.
     *
     * @throws DomainRuleViolation when the server's launchroomd is too old
     */
    public function copyUpload(int $teamId, PlannedDataItem $item, Placement $placement, DataTransfer $file): DaemonTask
    {
        $server = $this->server($placement, $item);

        return $this->tasks->importDatabaseSource($server, $teamId, $item->dumpEngine, $placement->workload_id, DbImportSource::file(TransferRef::of($file)), true, $item->targetDatabase, null);
    }

    public function verify(int $teamId, PlannedDataItem $item, Placement $placement): DaemonTask
    {
        $server = $this->server($placement, $item);

        return $this->tasks->inspectDatabaseSource($server, $teamId, $item->dumpEngine, $placement->workload_id, null, $item->targetDatabase, null);
    }

    /**
     * The largest remote file a copy accepts: the size the source listed
     * plus a margin, else the configured cap.
     */
    public static function maxBytes(?int $listed): int
    {
        $cap = config()->integer('launchroom.imports.remote_max_bytes');

        if ($listed === null || $listed <= 0) {
            return min($cap, DbImportSource::MAX_REMOTE_BYTES);
        }

        $margin = max((int) ceil($listed * config()->float('launchroom.imports.remote_size_margin')), $listed + config()->integer('launchroom.imports.remote_min_margin_bytes'));

        return min($margin, DbImportSource::MAX_REMOTE_BYTES);
    }

    private function server(Placement $placement, PlannedDataItem $item): Server
    {
        $server = $placement->server;

        if (($item->targetDatabase !== null || $item->path === DataPath::BackupFile || $item->path === DataPath::BackupLink) && ! $server->supportsDaemonFeature(DaemonFeature::ProjectImports)) {
            throw DomainRuleViolation::on('server', "Update launchroomd on {$server->name} first: this copy needs a newer release there.");
        }

        return $server;
    }

    private function source(PlannedDataItem $item, Server $server, string $taskId, SealedValues $values): DbImportSource
    {
        return match ($item->path) {
            DataPath::Url => DbImportSource::url(TaskSealer::env($server->sealing_public_key, $server->public_id, $taskId, [
                'SOURCE_URL' => $values->reveal($item->urlRef) ?? throw new LogicException('The connection URL of the copy is missing.'),
            ])),
            DataPath::BackupFile => $this->backup($item->backup ?? throw new LogicException('The backup file of the copy is missing.'), $server, $taskId, $values),
            DataPath::BackupLink => DbImportSource::remoteFile(TaskSealer::env($server->sealing_public_key, $server->public_id, $taskId, [
                'SOURCE_URL' => $values->reveal($item->urlRef) ?? throw new LogicException('The link to the dump is missing.'),
            ]), self::maxBytes($item->expectedBytes)),
            DataPath::Upload, DataPath::Empty => throw new LogicException("A {$item->path->value} item has no source to read."),
        };
    }

    private function backup(SourceBackupFile $file, Server $server, string $taskId, SealedValues $values): DbImportSource
    {
        $url = PresignedUrl::get(
            $file->storage,
            $values->reveal($file->storage->accessKey) ?? throw new LogicException('The backup storage key is missing.'),
            $values->reveal($file->storage->secretKey) ?? throw new LogicException('The backup storage secret is missing.'),
            $file->objectKey,
            CarbonImmutable::now(),
            config()->integer('launchroom.imports.presign_seconds'),
        );

        return DbImportSource::remoteFile(TaskSealer::env($server->sealing_public_key, $server->public_id, $taskId, ['SOURCE_URL' => $url]), self::maxBytes($file->sizeBytes));
    }
}
