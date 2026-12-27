<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Actions\Daemons\CompleteTask;
use App\Actions\Servers\RecordReport;
use App\Actions\Storage\AdvanceStorageMoves;
use App\Data\Protocol\V1\Report;
use App\Data\Protocol\V1\TaskCompletion;
use App\Data\Servers\Host\DiskUsageData;
use App\Data\Servers\Host\HostHealthData;
use App\Data\Servers\Host\HostStatusData;
use App\Enums\DaemonFeature;
use App\Enums\Storage\StorageStatus;
use App\Models\DaemonTask;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Storage\StorageMove;
use App\Models\Storage\StorageServer;
use App\Models\Team;
use Illuminate\Support\Str;

/** Builders for Storage tests (D170): servers with disks, their reports and task results. */
final class Storages
{
    private static int $seq = 0;

    /**
     * A server that can use Storage, with room on its built-in disk.
     *
     * @return array{Server, string}
     */
    public static function server(Team $team, int $totalMb = 200_000, int $freeMb = 100_000): array
    {
        [$server, $keypair] = Projects::server($team);
        self::enable($server, $totalMb, $freeMb);

        return [$server, $keypair];
    }

    public static function enable(Server $server, int $totalMb = 200_000, int $freeMb = 100_000): void
    {
        $server->forceFill([
            // A server with Storage runs a current version, so it has everything before it too.
            'daemon_features' => array_map(static fn (DaemonFeature $feature): string => $feature->value, DaemonFeature::cases()),
            'host_status' => new HostStatusData(4, 8192, $totalMb, $freeMb, '0.9.0', health: new HostHealthData(dockerDisk: new DiskUsageData($totalMb, $freeMb))),
        ])->save();
    }

    /**
     * A storage that is set up and usable on $server.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function ready(Server $server, string $name = 'data', int $totalMb = 1_000_000, int $freeMb = 900_000, array $attributes = []): Storage
    {
        $storage = new Storage;
        $storage->forceFill([
            'team_id' => $server->team_id,
            'name' => $name,
            'kind' => 'disk',
            'filesystem' => 'ext4',
            'uuid' => (string) Str::uuid(),
            'sharing' => 'one_server',
            'owner_server_id' => $server->id,
            ...$attributes,
        ])->save();
        $storage->refresh()->transitionTo(StorageStatus::Ready);
        self::seen($storage, $server, 'ready', $totalMb, $freeMb);

        return $storage->refresh();
    }

    /**
     * Network storage launchroom mounts itself, usable on $server.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function network(Server $server, string $name = 'nas', string $host = '192.168.1.20', array $attributes = []): Storage
    {
        $storage = self::ready($server, $name, attributes: [
            'kind' => 'nfs', 'filesystem' => 'nfs4', 'uuid' => null, 'sharing' => 'shared', 'owner_server_id' => null,
            'host' => $host, 'port' => 2049, 'export_path' => '/volume1/apps', 'nfs_version' => '4.2', 'source' => "{$host}:/volume1/apps",
            'checks' => ['xattr' => true, 'lock' => true],
            ...$attributes,
        ]);
        StorageServer::query()->where('storage_id', $storage->id)->update(['address' => '192.168.1.20', 'address_since' => now()->subHour()]);

        return $storage->refresh();
    }

    public static function seen(Storage $storage, Server $server, string $state = 'ready', int $totalMb = 1_000_000, int $freeMb = 900_000): StorageServer
    {
        $row = StorageServer::query()->firstOrNew(['storage_id' => $storage->id, 'server_id' => $server->id]);
        $row->forceFill(['kind' => $row->kind ?? $storage->kind, 'state' => $state, 'state_since' => now()->subMinutes(10), 'total_mb' => $totalMb, 'free_mb' => $freeMb, 'in_use' => true, 'reported_at' => now()])->save();

        return $row;
    }

    /** Tells apart from {@see self::seen()}: a real report. @param array<string, mixed> $storage */
    public static function report(Server $server, array $storage): void
    {
        $server->refresh();
        self::$seq++;
        resolve(RecordReport::class)->handle($server, Report::validateAndCreate([
            'apiVersion' => 'launchroom.vantezzen.io/v1',
            'kind' => 'Report',
            'serverId' => $server->public_id,
            'observedAt' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'seq' => (int) (microtime(true) * 1_000_000) + self::$seq,
            'full' => false,
            'appliedVersion' => $server->desired_version,
            'workloads' => [],
            'storage' => ['measuredAt' => now()->utc()->format('Y-m-d\TH:i:s\Z'), ...$storage],
        ]));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function blank(array $overrides = []): array
    {
        return ['kind' => 'disk', 'name' => 'sdb', 'device' => '8:16', 'sizeBytes' => 500_000_000_000, 'sharing' => 'one_server', 'model' => 'QEMU HARDDISK', 'serial' => 'vol-1', 'temporary' => false, ...$overrides];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public static function finish(DaemonTask $task, string $outcome, array $extra = []): DaemonTask
    {
        $task->refresh();
        $server = Server::query()->whereKey($task->server_id)->sole();

        if ($task->attempt === 0 || $task->status->value === 'pending') {
            $leased = VolumeServices::lease($server, $task->type);

            if ($leased->id !== $task->id) {
                throw new \RuntimeException('Another task was leased.');
            }

            $task = $leased;
        }

        resolve(CompleteTask::class)->handle($server, $task, TaskCompletion::validateAndCreate([
            'apiVersion' => 'launchroom.vantezzen.io/v1', 'kind' => 'TaskCompletion', 'attempt' => $task->attempt, 'outcome' => $outcome, ...$extra,
        ]));

        return $task->refresh();
    }

    /** Finishes the running copy of a move. @param array<string, mixed> $result */
    public static function copied(StorageMove $move, array $result = [], string $outcome = 'succeeded'): void
    {
        $row = $move->refresh()->load('volumes.task')->volumes->first(static fn ($row): bool => $row->task !== null && ! $row->task->status->isTerminal());

        if ($row?->task === null) {
            throw new \RuntimeException('No copy is running.');
        }

        self::finish($row->task, $outcome, ['volumeCopy' => [
            'pass' => $row->pass->value, 'sourceBytes' => 5_000_000, 'files' => 12, 'copiedBytes' => 1000, 'verified' => $row->pass->value === 'final', 'durationMs' => 900, ...$result,
        ], ...($outcome === 'failed' ? ['error' => 'refused'] : [])]);
    }

    public static function tick(): bool
    {
        return resolve(AdvanceStorageMoves::class)->handle();
    }
}
