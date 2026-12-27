<?php

declare(strict_types=1);

namespace App\Services\Alerts\Conditions;

use App\Data\Alerts\AlertSignal;
use App\Data\Alerts\ResolvedRule;
use App\Enums\Alerts\AlertRule;
use App\Enums\Alerts\AlertSeverity;
use App\Enums\Storage\StorageState;
use App\Models\Server;
use App\Models\Storage\StorageServer;
use App\Queries\ServerDisk;
use App\Queries\Storage\StorageSuggestions;
use App\Queries\Storage\StorageUsage;
use App\Support\Links;
use App\Support\Metrics\Cast;
use App\Support\Servers\DiskSize;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;

final readonly class DiskFull extends AlertCondition
{
    public function __construct(
        private ServerDisk $disk,
        private StorageUsage $usage,
        private StorageSuggestions $suggestions,
    ) {}

    public function rule(): AlertRule
    {
        return AlertRule::DiskFull;
    }

    public function resolvedReason(): string
    {
        return 'There is enough free disk space again.';
    }

    public function failing(array $rules, array $firing, CarbonImmutable $now): array
    {
        $servers = $this->activeServers();
        $rows = DB::table('server_metric_samples')
            ->selectRaw('DISTINCT ON (server_id) server_id, disk_used_mb, disk_total_mb')
            ->whereIn('server_id', array_keys($servers))
            ->where('resolution', 1)
            ->where('at', '>=', $now->subMinutes(15)->toIso8601String())
            ->whereNotNull('disk_used_mb')
            ->where('disk_total_mb', '>', 0)
            ->orderBy('server_id')
            ->orderByDesc('at')
            ->get();

        $out = [];

        foreach ($rows as $row) {
            $server = $servers[Cast::id($row->server_id ?? null)] ?? null;

            if ($server === null) {
                continue;
            }

            $used = Cast::id($row->disk_used_mb ?? null);
            $total = Cast::id($row->disk_total_mb ?? null);
            $pct = 100 * $used / max(1, $total);
            $threshold = $rules[$server->team_id][AlertRule::DiskFull->value]->thresholdValue();
            $key = $server->team_id.'|server:'.$server->public_id;

            if ($pct < (isset($firing[$key]) ? $threshold - 5 : $threshold)) {
                continue;
            }

            $out[$key] = fn (): AlertSignal => new AlertSignal(
                team: $this->team($server->team_id),
                rule: AlertRule::DiskFull,
                subject: 'server:'.$server->public_id,
                title: "{$server->name} is running out of disk space",
                summary: DiskSize::text($used).' of '.DiskSize::text($total).' used. '.ltrim($this->disk->cause($server)?->sentence().' launchroom removes old images and build cache automatically, but not databases, volumes or backups on the server.').rtrim(' '.$this->suggestions->line($server)),
                severity: $pct >= 95 ? AlertSeverity::Critical : AlertSeverity::Warning,
                href: Links::builtInDisk($server),
                server: $server,
                facts: ['Disk' => $this->percent($pct).' full'],
                value: $pct,
            );
        }

        return [...$out, ...$this->storages($servers, $rules, $firing)];
    }

    /**
     * Extra disks and network shares (D170), each with its own space.
     *
     * @param  array<int, Server>  $servers
     * @param  array<int, array<string, ResolvedRule>>  $rules
     * @param  array<string, true>  $firing
     * @return array<string, Closure(): AlertSignal>
     */
    private function storages(array $servers, array $rules, array $firing): array
    {
        $rows = StorageServer::query()
            ->whereIn('server_id', array_keys($servers))
            ->where('state', StorageState::Ready->value)
            ->where('total_mb', '>', 0)
            ->whereNotNull('free_mb')
            ->with(['storage', 'server'])
            ->orderBy('id')
            ->get();
        $out = [];

        foreach ($rows as $row) {
            $storage = $row->storage;
            $total = $row->total_mb ?? 0;
            $used = $total - ($row->free_mb ?? 0);
            $pct = 100 * $used / max(1, $total);
            $key = "{$storage->team_id}|storage:{$storage->public_id}";
            $threshold = $rules[$storage->team_id][AlertRule::DiskFull->value]->thresholdValue();

            // A shared storage has one row per server and one alert.
            if (isset($out[$key]) || $pct < (isset($firing[$key]) ? $threshold - 5 : $threshold)) {
                continue;
            }

            $out[$key] = fn (): AlertSignal => new AlertSignal(
                team: $this->team($storage->team_id),
                rule: AlertRule::DiskFull,
                subject: 'storage:'.$storage->public_id,
                title: "{$storage->name} is running out of space",
                summary: trim(DiskSize::text($used).' of '.DiskSize::text($total).' used. '.$this->usage->sentence($storage)).' '.($this->suggestions->line($storage) ?: 'Make it bigger, delete old copies, or move a service to another storage.'),
                severity: $pct >= 95 ? AlertSeverity::Critical : AlertSeverity::Warning,
                href: route('storage.show', $storage, false),
                server: $row->server,
                facts: ['Storage' => $this->percent($pct).' full'],
                value: $pct,
            );
        }

        return $out;
    }
}
