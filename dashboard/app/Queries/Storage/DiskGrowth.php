<?php

declare(strict_types=1);

namespace App\Queries\Storage;

use App\Data\Servers\DiskGrowerData;
use App\Data\Servers\DiskGrowthData;
use App\Data\Servers\DiskGrowthPointData;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\Storage;
use App\Models\Volume;
use App\Queries\DiskForecasts;
use App\Support\Links;
use App\Support\Metrics\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How a disk filled up, and which service did it (D172): the history behind
 * {@see DiskForecasts}, for the graph and for the alert's words. Callers
 * authorize.
 */
final readonly class DiskGrowth
{
    /** How long the samples of storages and volumes are kept. */
    public const int HISTORY_DAYS = 30;

    /** From this share of the disk's growth a service is named as its reason. */
    private const float SHARE = 0.5;

    /** A shorter history is drawn hour by hour, a longer one in steps of 6 hours. */
    private const int FINE_DAYS = 3;

    private const string BUCKET = "date_bin(make_interval(hours => ?), at, timestamptz '2000-01-01 00:00:00+00')";

    public function __construct(private DiskForecasts $forecasts) {}

    /** The service that makes up most of a growth of $perDayMb, or null when none stands out. */
    public function grower(Server|Storage $disk, int $perDayMb): ?DiskGrowerData
    {
        if ($perDayMb <= 0) {
            return null;
        }

        $rates = $this->rates($disk);
        arsort($rates);
        $id = array_key_first($rates);
        $instance = $id !== null && $rates[$id] >= $perDayMb * self::SHARE
            ? ServiceInstance::query()->where('team_id', $disk->team_id)->with(['service', 'environment.project'])->find($id)
            : null;

        return $instance instanceof ServiceInstance
            ? new DiskGrowerData($instance->public_id, $instance->service->name, "{$instance->environment->project->name} / {$instance->environment->name}", $rates[$id], Links::service($instance))
            : null;
    }

    /** The disk most of the service's data is on, with that service drawn inside it. */
    public function forService(ServiceInstance $instance): ?DiskGrowthData
    {
        $volume = $instance->volumes()->whereNull('removed_at')->with(['server', 'storage'])->orderByRaw('size_bytes desc nulls last')->orderBy('id')->get()
            ->first(static fn (Volume $volume): bool => $volume->isPlaced());

        if (! $volume instanceof Volume) {
            return null;
        }

        $disk = $volume->storage ?? $volume->server;

        return $disk === null ? null : $this->of($disk, $instance);
    }

    /** Null until there are two points to draw. */
    public function of(Server|Storage $disk, ?ServiceInstance $service = null): ?DiskGrowthData
    {
        $since = CarbonImmutable::now()->subDays(self::HISTORY_DAYS);
        $samples = $disk instanceof Server
            ? DB::table('server_metric_samples')->where('server_id', $disk->id)->where('resolution', 10)->whereNotNull('disk_used_mb')->where('disk_total_mb', '>', 0)
            : DB::table('storage_usage_samples')->where('storage_id', $disk->id)->where('total_mb', '>', 0);
        $first = (clone $samples)->where('at', '>=', $since->toIso8601String())->min('at');

        if (! is_string($first)) {
            return null;
        }

        $hours = CarbonImmutable::parse($first)->gt(now()->subDays(self::FINE_DAYS)) ? 1 : 6;
        $rows = $samples->where('at', '>=', $since->toIso8601String())
            ->selectRaw(self::BUCKET.' as bucket, max(at) as at', [$hours])
            ->selectRaw($disk instanceof Server
                ? '(array_agg(disk_used_mb order by at desc))[1] as used, (array_agg(disk_total_mb order by at desc))[1] as total'
                : '(array_agg(used_mb order by at desc))[1] as used, (array_agg(total_mb order by at desc))[1] as total')
            ->groupBy('bucket')->orderBy('bucket')->get();

        if ($rows->count() < 2) {
            return null;
        }

        $perDay = $this->forecasts->rates($disk, [$disk->id])[$disk->id] ?? null;
        $rates = $this->rates($disk);
        $shown = $service->id ?? $this->standsOut($disk, $rates, $perDay);
        $sizes = $shown === null ? [] : $this->sizes($disk, $shown, $since, $hours);
        $rate = $rates[$shown] ?? null;
        $points = [];

        foreach ($rows as $row) {
            $used = Cast::id($row->used ?? null);
            $size = $sizes[Cast::string($row->bucket ?? null)] ?? null;
            // Measured at another minute than the disk, so it can be a little ahead of it.
            $points[] = new DiskGrowthPointData(CarbonImmutable::parse(Cast::string($row->at ?? null))->toIso8601String(), $used, $size === null ? null : min($size, $used));
        }

        $drawn = $sizes !== [];

        return new DiskGrowthData(
            disk: $disk instanceof Server ? "{$disk->name}’s built-in disk" : $disk->name,
            totalMb: Cast::id($rows->last()->total ?? null),
            points: $points,
            perDayMb: $perDay,
            service: $drawn ? $service->service->name ?? ServiceInstance::query()->with('service')->find($shown)?->service->name : null,
            servicePerDayMb: $drawn ? $rate : null,
            serviceGrows: $drawn && $perDay > 0 && $rate >= $perDay * self::SHARE,
        );
    }

    /**
     * The service that grows the most when that is much of the disk's
     * growth, else the one that takes the most.
     *
     * @param  array<int, int>  $rates
     */
    private function standsOut(Server|Storage $disk, array $rates, ?int $perDay): ?int
    {
        arsort($rates);
        $fastest = array_key_first($rates);

        if ($fastest !== null && $perDay > 0 && $rates[$fastest] >= $perDay * self::SHARE) {
            return $fastest;
        }

        $id = $this->samples($disk)
            ->join('volumes', 'volumes.id', '=', 'volume_usage_samples.volume_id')
            ->whereNull('volumes.removed_at')
            ->where('at', '>', now()->subHours(3)->toIso8601String())
            ->groupBy('volumes.service_instance_id', 'at')
            ->orderByRaw('sum(used_mb) desc')
            ->value('volumes.service_instance_id');

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * How fast each service's data on the disk grows, in MB a day.
     *
     * @return array<int, int> by service instance id
     */
    private function rates(Server|Storage $disk): array
    {
        $volumes = Volume::query()->where('team_id', $disk->team_id)->whereNull('removed_at')
            ->when($disk instanceof Server, static fn ($query) => $query->where('server_id', $disk->id)->whereNull('storage_id'), static fn ($query) => $query->where('storage_id', $disk->id))
            ->pluck('service_instance_id', 'id');
        $out = [];

        foreach ($this->forecasts->rates(new Volume, array_map(intval(...), array_keys($volumes->all()))) as $id => $rate) {
            $instance = Cast::id($volumes[$id]);
            $out[$instance] = ($out[$instance] ?? 0) + $rate;
        }

        return $out;
    }

    /**
     * What the service had on the disk in each step of the graph.
     *
     * @return array<string, int> bucket => MB
     */
    private function sizes(Server|Storage $disk, int $instanceId, CarbonImmutable $since, int $hours): array
    {
        $volumes = $this->samples($disk)
            ->whereIn('volume_id', Volume::query()->select('id')->where('service_instance_id', $instanceId)->whereNull('removed_at'))
            ->where('at', '>=', $since->toIso8601String())
            ->selectRaw(self::BUCKET.' as bucket, (array_agg(used_mb order by at desc))[1] as used', [$hours])
            ->groupBy('volume_id', 'bucket');
        $out = [];

        foreach (DB::query()->fromSub($volumes, 'v')->selectRaw('bucket, sum(used) as used')->groupBy('bucket')->get() as $row) {
            $out[Cast::string($row->bucket ?? null)] = Cast::id($row->used ?? null);
        }

        return $out;
    }

    /** Sizes from the time the data was on this disk: it can have moved since. */
    private function samples(Server|Storage $disk): Builder
    {
        $samples = DB::table('volume_usage_samples');

        return $disk instanceof Server
            ? $samples->where('volume_usage_samples.server_id', $disk->id)->whereNull('volume_usage_samples.storage_id')
            : $samples->where('volume_usage_samples.storage_id', $disk->id);
    }
}
