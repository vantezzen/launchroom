<?php

declare(strict_types=1);

namespace App\Queries\Metrics;

use App\Data\Servers\HostStealData;
use App\Enums\DaemonFeature;
use App\Models\Server;
use App\Support\Metrics\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * CPU steal per server over the last hour (D168, docs/15 §2.6). Steal is
 * CPU time the hypervisor gave to other guests while this server wanted to
 * run: launchroomd reports it apart from `cpu_pct` (where it is counted as
 * busy) since daemon feature `hostSteal`.
 *
 * Sustained means at least MIN_MINUTES of the last WINDOW_MINUTES have a
 * steal value and they average THRESHOLD_PCT or more. The numbers are a
 * starting point, to tune with real servers:
 *
 *  - 10 %: steal of a few percent is normal on shared vCPUs and comes and
 *    goes with a neighbour's cron job; a tenth of the CPU taken for an
 *    hour is a slowdown people notice (requests and builds take about 10 %
 *    longer at full load), and it is the level providers' own guides name
 *    as worth a ticket.
 *  - An hour: long enough that a neighbour's backup or a migration of the
 *    VM doesn't raise a notice, short enough to show the same day.
 *  - 45 of 60 minutes: a server that reported for a few minutes says
 *    little about the hour.
 *
 * Disk wait (`iowait_pct`) is returned for the chart and the server test
 * but never raises a notice: iowait is idle time while I/O is outstanding,
 * so it rises on an idle server with one slow writer and falls when the
 * CPU is busy; a threshold on it gives false notices. The server test
 * measures the disk directly.
 */
final readonly class HostSteal
{
    public const int WINDOW_MINUTES = 60;

    public const int MIN_MINUTES = 45;

    public const float THRESHOLD_PCT = 10.0;

    /**
     * @param  list<Server>  $servers  servers the caller may see
     * @return array<int, HostStealData> by server id
     */
    public function forServers(array $servers, ?CarbonImmutable $now = null): array
    {
        if ($servers === []) {
            return [];
        }

        $now ??= CarbonImmutable::now();
        $rows = DB::table('server_metric_samples')
            ->whereIn('server_id', array_map(static fn (Server $server): int => $server->id, $servers))
            ->where('resolution', 1)
            ->where('at', '>', $now->subMinutes(self::WINDOW_MINUTES)->toIso8601String())
            ->where('at', '<=', $now->toIso8601String())
            ->whereNotNull('steal_pct')
            ->groupBy('server_id')
            ->selectRaw('server_id, count(*) as minutes, avg(steal_pct) as steal, avg(iowait_pct) as iowait')
            ->get()
            ->keyBy(static fn (object $row): int => Cast::id($row->server_id ?? null));

        $out = [];

        foreach ($servers as $server) {
            $row = $rows->get($server->id);
            $minutes = is_object($row) ? (Cast::int($row->minutes ?? null) ?? 0) : 0;
            $steal = is_object($row) ? Cast::round(Cast::float($row->steal ?? null), 1) : null;
            $iowait = is_object($row) ? Cast::round(Cast::float($row->iowait ?? null), 1) : null;
            $reported = $server->supportsDaemonFeature(DaemonFeature::HostSteal);
            $sustained = $reported && $minutes >= self::MIN_MINUTES && $steal !== null && $steal >= self::THRESHOLD_PCT;
            $out[$server->id] = new HostStealData($server->public_id, $reported, $steal, $iowait, $minutes, $sustained, $this->line($reported, $minutes, $steal, $sustained));
        }

        return $out;
    }

    public function forServer(Server $server, ?CarbonImmutable $now = null): HostStealData
    {
        return $this->forServers([$server], $now)[$server->id];
    }

    private function line(bool $reported, int $minutes, ?float $steal, bool $sustained): ?string
    {
        if (! $reported || $steal === null || $minutes < self::MIN_MINUTES) {
            return null;
        }

        if ($sustained) {
            return 'Other customers on its host take '.self::percent($steal).' of its CPU';
        }

        return $steal >= 2.0 ? 'Gets most of its CPU' : 'Gets its full CPU';
    }

    public static function percent(float $value): string
    {
        return ($value < 10 ? number_format($value, 1) : (string) (int) round($value)).'%';
    }
}
