<?php

declare(strict_types=1);

namespace App\Support\Servers;

use App\Data\Protocol\V1\ServerTestCpu;
use App\Data\Protocol\V1\ServerTestDisk;
use App\Data\Protocol\V1\ServerTestResult;
use App\Data\Servers\ServerTestLineData;
use App\Data\Servers\ServerTestReportData;
use App\Enums\HealthCheckState;
use Carbon\CarbonImmutable;

/**
 * A server test in plain words (D168, docs/15 §2.7): each measurement
 * against what a dedicated server core and common disks do. The CPU work
 * is launchroomd's own (DEFLATE of a fixed input, internal/servertest), so
 * its MB/s only compare with these constants, never with other benchmarks.
 *
 * The references are estimates to tune with real servers:
 *
 *  - One dedicated core: 150 MB/s on amd64 and 120 MB/s on arm64. An
 *    Apple M-class core in the dev setup does about 240 MB/s; a current
 *    server core at 3 to 3.5 GHz does roughly 60 % of that. "About as
 *    fast" is 70 % of the reference or more.
 *  - All cores together: dedicated cores reach 75 % or more of cores ×
 *    one core (turbo drops a little under full load); vCPUs that are
 *    hyperthreads of the same core reach about 60 %; below 50 % the cores
 *    are shared.
 *  - Steal during the test: like the passive notice, 10 % or more is
 *    worth acting on; under 2 % is noise.
 *  - Steadiness: a dedicated core's half-second slices stay within about
 *    15 % of each other; 40 % points at neighbours taking turns.
 *  - Disk: a local NVMe SSD writes 500 MB/s or more with fsync, reads
 *    1,000 MB/s or more, does 8,000+ random 4 KiB reads per second one at
 *    a time and fsyncs in well under 10 ms (p99). Network block storage
 *    and spinning disks do under 1,500 random reads and often 30 ms+
 *    fsyncs, which is what databases feel.
 */
final class ServerTestReference
{
    /** One dedicated server core, MB/s of DEFLATE input, by GOARCH. */
    public const array SINGLE_CORE_MBPS = ['amd64' => 150.0, 'arm64' => 120.0];

    public const float CORE_AS_FAST = 0.7;

    public const float CORE_MUCH_SLOWER = 0.4;

    public const float CORE_FASTER = 1.3;

    public const float SCALING_FULL = 0.75;

    public const float SCALING_SHARED = 0.5;

    public const float STEAL_NOISE_PCT = 2.0;

    public const float STEAL_WARNING_PCT = 10.0;

    public const float SPREAD_STEADY_PCT = 15.0;

    public const float SPREAD_WARNING_PCT = 40.0;

    public const float WRITE_NVME_MBPS = 500.0;

    public const float WRITE_SSD_MBPS = 150.0;

    public const float WRITE_SLOW_MBPS = 80.0;

    public const float READ_NVME_MBPS = 1000.0;

    public const float READ_SSD_MBPS = 300.0;

    public const float IOPS_LOCAL_SSD = 8000.0;

    public const float IOPS_SLOW = 1500.0;

    public const float FSYNC_FAST_MS = 10.0;

    public const float FSYNC_SLOW_MS = 30.0;

    public static function report(ServerTestResult $result): ServerTestReportData
    {
        $cpu = $result->cpu instanceof ServerTestCpu ? self::cpu($result->cpu, $result->arch) : [];
        $disk = $result->disk instanceof ServerTestDisk ? self::disk($result->disk) : [];
        $cpuWarn = self::warns($cpu);
        $diskWarn = self::warns($disk);

        $headline = match (true) {
            self::warns($cpu, 'steal') => 'Other customers on this host slow down its CPU',
            $cpuWarn => 'The CPU is slower than a dedicated one',
            $diskWarn => 'The disk is slow for databases',
            $cpu === [] && $disk === [] => 'Nothing could be measured',
            default => 'This server performs as expected',
        };

        return new ServerTestReportData(
            CarbonImmutable::parse($result->startedAt)->utc()->toIso8601String(),
            (int) round($result->durationMs / 1000),
            $cpuWarn || $diskWarn ? HealthCheckState::Warning : HealthCheckState::Ok,
            $headline,
            $cpu,
            $disk,
            match ($result->diskSkipped) {
                'low_space' => 'The disk wasn’t tested: it has less than about 1.3 GB free.',
                'failed' => 'The disk wasn’t tested: launchroom couldn’t write its test file.',
                default => null,
            },
        );
    }

    /**
     * Whether a line (of `$key`, or any) is a warning.
     *
     * @param  list<ServerTestLineData>  $lines
     */
    private static function warns(array $lines, ?string $key = null): bool
    {
        return array_any($lines, static fn (ServerTestLineData $line): bool => ($key === null || $line->key === $key) && $line->state === HealthCheckState::Warning);
    }

    /**
     * @return list<ServerTestLineData>
     */
    private static function cpu(ServerTestCpu $cpu, string $arch): array
    {
        $lines = [];
        $reference = self::SINGLE_CORE_MBPS[$arch] ?? null;
        $ratio = $reference !== null ? $cpu->singleMbps / $reference : null;
        $lines[] = new ServerTestLineData('single', 'One core', self::mbps($cpu->singleMbps), $ratio !== null && $ratio < self::CORE_MUCH_SLOWER ? HealthCheckState::Warning : HealthCheckState::Ok, match (true) {
            $ratio === null => 'No reference for this kind of CPU yet.',
            $ratio >= self::CORE_FASTER => 'Faster than a typical dedicated server core.',
            $ratio >= self::CORE_AS_FAST => 'About as fast as a dedicated server core.',
            $ratio >= self::CORE_MUCH_SLOWER => sprintf('About %d%% of a dedicated server core, common for shared plans.', (int) round($ratio * 100)),
            default => sprintf('About %d%% of a dedicated server core. Requests that use a lot of CPU take noticeably longer.', (int) round($ratio * 100)),
        });

        if ($cpu->cores > 1) {
            $scaling = $cpu->singleMbps > 0 ? $cpu->allMbps / ($cpu->singleMbps * $cpu->cores) : 0.0;
            $lines[] = new ServerTestLineData('all', "All {$cpu->cores} cores", self::mbps($cpu->allMbps), $scaling < self::SCALING_SHARED ? HealthCheckState::Warning : HealthCheckState::Ok, match (true) {
                $scaling >= self::SCALING_FULL => 'All cores work at full speed together.',
                $scaling >= self::SCALING_SHARED => 'The cores slow each other down a little when all are busy, as cores that share hardware do.',
                default => sprintf('With every core busy, each does %d%% of what it does alone. The cores are likely shared with other customers.', (int) round($scaling * 100)),
            });
        }

        if ($cpu->stealPct !== null) {
            $steal = $cpu->stealPct;
            $lines[] = new ServerTestLineData('steal', 'Shared with other customers', self::percent($steal), $steal >= self::STEAL_WARNING_PCT ? HealthCheckState::Warning : HealthCheckState::Ok, match (true) {
                $steal < self::STEAL_NOISE_PCT => 'Got its full CPU during the test.',
                $steal < self::STEAL_WARNING_PCT => 'Other customers on this host took a little of its CPU during the test.',
                default => 'Other customers on this host took this share of its CPU during the test, so apps run slower than the plan promises. Ask the provider about it or move to another server.',
            });
        }

        $spread = $cpu->singleSpreadPct;
        $lines[] = new ServerTestLineData('steady', 'Steadiness', $spread < self::SPREAD_STEADY_PCT ? 'Steady' : 'Varies '.self::percent($spread), $spread >= self::SPREAD_WARNING_PCT ? HealthCheckState::Warning : HealthCheckState::Ok, match (true) {
            $spread < self::SPREAD_STEADY_PCT => 'One core kept the same speed from second to second.',
            $spread < self::SPREAD_WARNING_PCT => 'One core’s speed changed a little from second to second.',
            default => 'One core’s speed dropped a lot from second to second, a sign of busy neighbours even where the host doesn’t report them.',
        });

        return $lines;
    }

    /**
     * @return list<ServerTestLineData>
     */
    private static function disk(ServerTestDisk $disk): array
    {
        $lines = [];

        if ($disk->writeMbps !== null) {
            $v = $disk->writeMbps;
            $lines[] = new ServerTestLineData('write', 'Writing', self::mbps($v), $v < self::WRITE_SLOW_MBPS ? HealthCheckState::Warning : HealthCheckState::Ok, match (true) {
                $v >= self::WRITE_NVME_MBPS => 'Like a local NVMe SSD.',
                $v >= self::WRITE_SSD_MBPS => 'Like an SSD.',
                $v >= self::WRITE_SLOW_MBPS => 'Like network storage. Fine for most apps.',
                default => 'Slow, like a spinning disk or busy network storage. Deploys and backups take longer.',
            });
        }

        if ($disk->readMbps !== null) {
            $v = $disk->readMbps;
            $lines[] = new ServerTestLineData('read', 'Reading', self::mbps($v), HealthCheckState::Ok, match (true) {
                $v >= self::READ_NVME_MBPS => 'Like a local NVMe SSD.',
                $v >= self::READ_SSD_MBPS => 'Like an SSD.',
                default => 'Like network storage or a spinning disk.',
            });
        }

        if ($disk->randomReadIops !== null) {
            $v = $disk->randomReadIops;
            $lines[] = new ServerTestLineData('random', 'Small reads', number_format($v).' per second', $v < self::IOPS_SLOW ? HealthCheckState::Warning : HealthCheckState::Ok, match (true) {
                $v >= self::IOPS_LOCAL_SSD => 'Like a local SSD. Databases read fast.',
                $v >= self::IOPS_SLOW => 'Like an SSD behind a network. Fine for most databases.',
                default => 'Slow for databases: queries that miss the cache wait for the disk.',
            });
        }

        if ($disk->fsyncP99Ms !== null) {
            $v = $disk->fsyncP99Ms;
            $median = $disk->fsyncP50Ms !== null ? ', '.self::ms($disk->fsyncP50Ms).' typically' : '';
            $lines[] = new ServerTestLineData('fsync', 'Saved writes', 'Up to '.self::ms($v), $v > self::FSYNC_SLOW_MS ? HealthCheckState::Warning : HealthCheckState::Ok, match (true) {
                $v <= self::FSYNC_FAST_MS => "Databases commit fast{$median}.",
                $v <= self::FSYNC_SLOW_MS => "Databases commit in a few milliseconds{$median}.",
                default => "Slow for databases: a committed write can wait this long{$median}.",
            });
        }

        return $lines;
    }

    private static function mbps(float $value): string
    {
        return $value >= 1000 ? number_format($value / 1000, 1).' GB/s' : number_format($value).' MB/s';
    }

    private static function percent(float $value): string
    {
        return ($value < 10 ? number_format($value, 1) : (string) (int) round($value)).'%';
    }

    private static function ms(float $value): string
    {
        return ($value < 10 ? number_format($value, 1) : (string) (int) round($value)).' ms';
    }
}
