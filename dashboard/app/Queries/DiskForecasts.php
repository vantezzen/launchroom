<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Servers\DiskForecastData;
use App\Models\Server;
use App\Models\Storage\Storage;
use App\Models\Volume;
use App\Support\Metrics\Cast;
use App\Support\Servers\DiskForecast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Disks that will be full soon, from the 10-minute rollups of the last two
 * days ({@see DiskForecast} for the rule). Callers authorize.
 */
final readonly class DiskForecasts
{
    /** How old the sample of a step may be. */
    private const int SLACK_MINUTES = 60;

    private const string SERVER = 'server_id = s.id and resolution = 10 and disk_used_mb is not null and disk_total_mb > 0';

    private const string STORAGE = 'storage_id = s.id and total_mb > 0';

    /**
     * @param  list<int>  $serverIds
     * @param  list<int>  $warned  servers whose warning is on already
     * @return array<int, DiskForecastData> by server id; servers without a warning are left out
     */
    public function for(array $serverIds, array $warned = [], ?CarbonImmutable $now = null): array
    {
        return $this->forecasts('server_metric_samples', self::SERVER, ['disk_used_mb', 'disk_total_mb'], $serverIds, $warned, $now);
    }

    /**
     * The same for extra disks and network shares (D170), from their own samples.
     *
     * @param  list<int>  $storageIds
     * @param  list<int>  $warned
     * @return array<int, DiskForecastData> by storage id
     */
    public function storages(array $storageIds, array $warned = [], ?CarbonImmutable $now = null): array
    {
        return $this->forecasts('storage_usage_samples', self::STORAGE, ['used_mb', 'total_mb'], $storageIds, $warned, $now);
    }

    /**
     * How fast disks and volumes grow, in MB a day, whether or not that is a
     * reason to warn (D172). Without a day of history they are left out.
     *
     * @param  list<int>  $ids
     * @return array<int, int> by id
     */
    public function rates(Server|Storage|Volume $of, array $ids): array
    {
        $points = match (true) {
            $of instanceof Server => $this->points('server_metric_samples', self::SERVER, ['disk_used_mb', 'disk_total_mb'], $ids),
            $of instanceof Storage => $this->points('storage_usage_samples', self::STORAGE, ['used_mb', 'total_mb'], $ids),
            default => $this->points('volume_usage_samples', 'volume_id = s.id', ['used_mb', '0'], $ids),
        };

        return array_filter(array_map(DiskForecast::perDay(...), $points), is_int(...));
    }

    /**
     * @param  literal-string  $table
     * @param  literal-string  $where
     * @param  array{literal-string, literal-string}  $columns  used, total
     * @param  list<int>  $ids
     * @param  list<int>  $warned
     * @return array<int, DiskForecastData>
     */
    private function forecasts(string $table, string $where, array $columns, array $ids, array $warned, ?CarbonImmutable $now): array
    {
        $out = [];

        foreach ($this->points($table, $where, $columns, $ids, $now) as $id => $series) {
            $forecast = DiskForecast::from($series, in_array($id, $warned, true));

            if ($forecast instanceof DiskForecastData) {
                $out[$id] = $forecast;
            }
        }

        return $out;
    }

    /**
     * @param  literal-string  $table
     * @param  literal-string  $where
     * @param  array{literal-string, literal-string}  $columns  used, total
     * @param  list<int>  $ids
     * @return array<int, array<int, array{used: int, total: int}>> by id and step
     */
    private function points(string $table, string $where, array $columns, array $ids, ?CarbonImmutable $now = null): array
    {
        if ($ids === []) {
            return [];
        }

        $now ??= CarbonImmutable::now();
        [$used, $total] = $columns;
        // One index lookup per disk and step instead of two days of rows.
        $rows = DB::table(DB::raw('unnest(?::bigint[]) as s(id)'))
            ->crossJoin(DB::raw('generate_series(0, '.DiskForecast::STEPS.') as n(step)'))
            ->crossJoin(DB::raw('lateral (
                select '.$used.' as used, '.$total.' as total from '.$table.'
                where '.$where.'
                    and at <= ?::timestamptz - make_interval(hours => n.step * '.DiskForecast::STEP_HOURS.')
                    and at > ?::timestamptz - make_interval(hours => n.step * '.DiskForecast::STEP_HOURS.', mins => '.self::SLACK_MINUTES.')
                order by at desc limit 1
            ) as d'))
            ->addBinding(['{'.implode(',', $ids).'}', $now->toIso8601String(), $now->toIso8601String()], 'join')
            ->get(['s.id', 'n.step', 'd.used', 'd.total']);
        $points = [];

        foreach ($rows as $row) {
            $points[Cast::id($row->id ?? null)][Cast::id($row->step ?? null)] = ['used' => Cast::id($row->used ?? null), 'total' => Cast::id($row->total ?? null)];
        }

        return $points;
    }
}
