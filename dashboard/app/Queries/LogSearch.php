<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Logs\LogBucketData;
use App\Data\Logs\LogEntryData;
use App\Data\Logs\LogExplorerPageData;
use App\Data\Logs\LogQueryData;
use App\Data\Metrics\DeployMarkerData;
use App\Data\Protocol\V1\Tasks\AccessSpec;
use App\Data\Protocol\V1\Tasks\DbExportSpec;
use App\Data\Protocol\V1\Tasks\DbImportSpec;
use App\Data\Protocol\V1\Tasks\InspectContainerSpec;
use App\Data\Protocol\V1\Tasks\LogsSpec;
use App\Data\Protocol\V1\Tasks\SessionSpec;
use App\Enums\LogLineLevel;
use App\Enums\LogLineSource;
use App\Enums\LogSourceKind;
use App\Enums\LogStream;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Placement;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Support\Logs\HealthCheckLine;
use App\Support\Logs\LogLevel;
use App\Support\Logs\LogLineTime;
use App\Support\Logs\LogScope;
use App\Support\Logs\LogSearchQuery;
use App\Support\Logs\WebServerLine;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The log explorer's search (docs/08 §12, direction.md §9.8): every stored
 * line of an environment, a project or a team in a time range, filtered on
 * the server with the explorer's query language (LogSearchQuery).
 *
 * Storage (docs/notes/2026-10-log-search-benchmark.md): lines live in
 * `log_chunks` (one row per shipped batch) with the chunk's scope, runtime
 * flag and counts; text terms first narrow chunks through the trigram index
 * on `lr_log_text(lines)`, then lines are expanded (`jsonb_array_elements`)
 * and matched one by one. Histograms come from the chunk counts (index-only)
 * when nothing line-level is asked, otherwise from the matching lines.
 *
 * Returns the newest LIMIT matching lines (oldest first), the number of
 * matching lines in the range, 60 histogram buckets (all levels, errors
 * stacked) and deploy markers. `after` (a chunk id) returns only newer
 * chunks for live polling, without buckets: the oldest LIMIT lines of whole
 * chunks, so the next page goes on after its cursor without a gap.
 *
 * Which lines are the newest is decided by when their chunk was stored (the
 * index-backed order, D178): a chunk is stored seconds after its lines. The
 * lines returned are then sorted by their own time, ties by chunk and
 * position, because services, tails and events ship separately.
 *
 * Callers authorize the scope; everything here is constrained to it.
 *
 * @phpstan-type LineRow array{chunk_id: int, server_id: int, daemon_task_id: int|null, deployment_id: int|null, source_kind: string, source_id: string, runtime: bool, project_id: int|null, environment_id: int|null, service_id: int|null, ord: int, stored_at: string, line: string}
 */
final class LogSearch
{
    public const int LIMIT = 5000;

    /**
     * Lines the list opens with: 5,000 took a small server 1.1 s of CPU and
     * 3 MB. Searching and the time range still cover every line.
     */
    public const int FIRST = 2000;

    public const int BUCKETS = 60;

    /** Lines a download ("All matching") holds at most (docs/08 §12). */
    public const int EXPORT_LIMIT = 10000;

    /** Statement timeout for one search, so a pathological query can't hold a worker. */
    private const int TIMEOUT_MS = 15000;

    /**
     * Chunks are stored when shipped, after their lines: with an absolute
     * window, chunks created this long after it can still hold its lines.
     */
    private const int SHIP_SLACK_SECONDS = 300;

    /** A line's own time (null when it has none), for absolute windows. */
    private const string LINE_TIME = "(CASE WHEN l.e->>'time' ~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}T' THEN (l.e->>'time')::timestamptz END)";

    /** The app's log of launchroom's health check (HealthCheckLine); errors always show. */
    private const string HEALTH_LINE = "(coalesce(l.e->>'text', '') ILIKE ? AND coalesce(l.e->>'level', '') <> 'error')";

    /**
     * Every matching line of the scope and range for a download, oldest
     * first, at most `$limit` (the newest ones when there are more).
     *
     * @return list<LogEntryData>
     */
    public function export(LogScope $scope, LogQueryData $query, int $limit = self::EXPORT_LIMIT): array
    {
        [$from, $to] = $query->window();
        $search = LogSearchQuery::parse($query->q);
        $window = $query->absolute() ? [$from, $to] : null;

        $rows = DB::transaction(function () use ($scope, $query, $search, $from, $to, $window, $limit): array {
            DB::statement('SET LOCAL statement_timeout = '.self::TIMEOUT_MS);
            $chunkFilter = $this->chunkFilter($scope, $query, $search, $from, $window === null ? null : $to->addSeconds(self::SHIP_SLACK_SECONDS));

            return $chunkFilter instanceof \Closure ? $this->lines($chunkFilter, $search, $limit, $window, $query->healthChecks) : [];
        });

        return $this->hydrate($scope, $this->byTime($rows));
    }

    public function page(LogScope $scope, LogQueryData $query, int $tailing = 0): LogExplorerPageData
    {
        [$from, $to] = $query->window();
        $search = LogSearchQuery::parse($query->q);

        return DB::transaction(function () use ($scope, $query, $search, $from, $to, $tailing): LogExplorerPageData {
            DB::statement('SET LOCAL statement_timeout = '.self::TIMEOUT_MS);

            // An absolute window (a chart, an alert, "Surrounding lines")
            // keeps the lines whose own time is inside it, so the count, the
            // histogram and the list agree.
            $window = $query->absolute() ? [$from, $to] : null;
            $chunkFilter = $this->chunkFilter($scope, $query, $search, $from, $window === null ? null : $to->addSeconds(self::SHIP_SLACK_SECONDS));

            if (! $chunkFilter instanceof \Closure) {
                return $this->empty($from, $to, $query->after, $tailing);
            }

            if ($query->after > 0) {
                [$rows, $truncated] = $this->newer($chunkFilter, $search, $window, $query->healthChecks);
            } else {
                $rows = $this->lines($chunkFilter, $search, self::FIRST, $window, $query->healthChecks);
                $truncated = count($rows) >= self::FIRST;
            }

            $entries = $this->hydrate($scope, $this->byTime($rows));
            $cursor = max([$query->after, ...array_map(static fn (array $row): int => $row['chunk_id'], $rows)]);

            [$buckets, $matches, $hidden] = $query->after > 0
                ? [[], count($entries), 0]
                : $this->histogram($chunkFilter, $search, $from, $to, $window !== null, $query->healthChecks);

            return new LogExplorerPageData(
                entries: $entries,
                markers: $query->after > 0 ? [] : $this->markers($scope, $query, $from, $to),
                from: $from->toIso8601String(),
                to: $to->toIso8601String(),
                cursor: $cursor,
                truncated: $truncated,
                tailing: $tailing,
                buckets: $buckets,
                matches: max($matches, count($entries)),
                hiddenHealthChecks: $hidden,
            );
        });
    }

    /**
     * The chunk-level conditions; null when a filter can't match anything
     * (an unknown service or server name).
     */
    private function chunkFilter(LogScope $scope, LogQueryData $query, LogSearchQuery $search, CarbonImmutable $from, ?CarbonImmutable $to = null): ?\Closure
    {
        $ids = [];

        foreach (['service' => $this->serviceIds(...), 'environment' => $this->environmentIds(...), 'project' => $this->projectIds(...), 'server' => $this->serverIds(...), 'deployment' => $this->deploymentIds(...)] as $key => $resolve) {
            $ids[$key] = [
                'in' => $search->positive($key) === [] ? null : $resolve($scope, $search->positive($key)),
                'out' => $search->negative($key) === [] ? [] : $resolve($scope, $search->negative($key)),
            ];

            if ($ids[$key]['in'] === []) {
                return null;
            }
        }

        $service = null;

        if ($query->service !== null) {
            $service = Service::query()->where('team_id', $scope->teamId)->where('public_id', $query->service)->value('id');

            if (! is_int($service)) {
                return null;
            }
        }

        $columns = ['service' => 'c.service_id', 'environment' => 'c.environment_id', 'project' => 'c.project_id', 'server' => 'c.server_id', 'deployment' => 'c.deployment_id'];
        $errorsOnly = $search->positive('level') === ['error'];

        return static function (Builder $q) use ($scope, $query, $search, $from, $to, $ids, $columns, $service, $errorsOnly): void {
            $q->where('c.team_id', $scope->teamId)->where('c.created_at', '>=', $from);

            if ($to instanceof CarbonImmutable) {
                $q->where('c.created_at', '<', $to);
            }

            if ($scope->projectId !== null) {
                $q->where('c.project_id', $scope->projectId);
            } else {
                $q->whereNotNull('c.project_id');
            }

            if ($scope->environmentId !== null) {
                $q->where('c.environment_id', $scope->environmentId);
            }

            if ($service !== null) {
                $q->where('c.service_id', $service);
            }

            // Build output (plan, build and release task lines) belongs to
            // its deployment's Steps; `runtime` is everything else: container
            // output, live tails and rollout, health and lifecycle events.
            if ($query->source !== 'all') {
                $build = static fn (Builder $w) => $w->where('c.runtime', false)->where('c.source_kind', LogSourceKind::Task->value);
                $query->source === 'build' ? $q->where($build) : $q->whereNot($build);
            }

            if ($query->after > 0) {
                $q->where('c.id', '>', $query->after);
            }

            foreach ($ids as $key => $set) {
                if ($set['in'] !== null) {
                    $q->whereIn($columns[$key], $set['in']);
                }

                if ($set['out'] !== []) {
                    $q->where(static fn (Builder $w) => $w->whereNull($columns[$key])->orWhereNotIn($columns[$key], $set['out']));
                }
            }

            if ($errorsOnly) {
                $q->where('c.error_count', '>', 0);
            }

            foreach ($search->text as $term) {
                $q->whereRaw('lr_log_text(c.lines) ILIKE ?', ['%'.self::escapeLike($term).'%']);
            }
        };
    }

    /**
     * Line-level conditions on `l.e` (text, level, stream; the line's own
     * time inside an absolute `$window`; without the app's health check
     * lines unless `$healthChecks`).
     *
     * @param  array{CarbonImmutable, CarbonImmutable}|null  $window
     */
    private function lineFilter(Builder $q, LogSearchQuery $search, bool $withLevel = true, ?array $window = null, bool $healthChecks = true): void
    {
        if ($window !== null) {
            $q->whereRaw(self::LINE_TIME.' >= ?::timestamptz AND '.self::LINE_TIME.' < ?::timestamptz', [
                $window[0]->utc()->format('Y-m-d H:i:sP'), $window[1]->utc()->format('Y-m-d H:i:sP'),
            ]);
        }

        // launchroomd's machine-readable backup progress lines are for the Backups page, not for people.
        $q->whereRaw("coalesce(l.e->>'text', '') NOT LIKE '::progress:: %'");
        // Blank lines (the gaps in multi-line output) say nothing and cost a row each.
        $q->whereRaw("coalesce(l.e->>'text', '') ~ '[^[:space:]]'");

        // An exit's last lines that are stored as runtime output too (RecordWorkloadEvents).
        $q->whereRaw("NOT jsonb_exists(l.e, 'copy')");

        if (! $healthChecks) {
            $q->whereRaw('NOT '.self::HEALTH_LINE, ['%'.HealthCheckLine::MARKER.'%']);
        }

        foreach ($search->text as $term) {
            $q->whereRaw("l.e->>'text' ILIKE ?", ['%'.self::escapeLike($term).'%']);
        }

        foreach ($search->excluded as $term) {
            $q->whereRaw("coalesce(l.e->>'text', '') NOT ILIKE ?", ['%'.self::escapeLike($term).'%']);
        }

        $fields = ['level' => [DB::raw("l.e->>'level'"), DB::raw("coalesce(l.e->>'level', '')")], 'stream' => [DB::raw("l.e->>'stream'"), DB::raw("coalesce(l.e->>'stream', '')")]];

        foreach ($withLevel ? ['level', 'stream'] : ['stream'] as $key) {
            if (($in = $search->positive($key)) !== []) {
                $q->whereIn($fields[$key][0], $in);
            }

            if (($out = $search->negative($key)) !== []) {
                $q->whereNotIn($fields[$key][1], $out);
            }
        }
    }

    /**
     * The newest matching lines, newest first by when they were stored.
     *
     * @param  array{CarbonImmutable, CarbonImmutable}|null  $window
     * @return list<LineRow>
     */
    private function lines(\Closure $chunkFilter, LogSearchQuery $search, int $limit, ?array $window, bool $healthChecks): array
    {
        /** @var list<LineRow> */
        return $this->lineQuery($chunkFilter, $search, $window, $healthChecks)
            ->latest('c.created_at')->orderByDesc('c.id')->orderByDesc('l.ord')
            ->limit($limit)->get()->map(static fn (object $row): array => (array) $row)->values()->all();
    }

    /**
     * The matching lines after the cursor in the order they were stored, and
     * whether more follow: a chunk that doesn't fit whole waits for the next
     * page, because the cursor names whole chunks.
     *
     * @param  array{CarbonImmutable, CarbonImmutable}|null  $window
     * @return array{list<LineRow>, bool}
     */
    private function newer(\Closure $chunkFilter, LogSearchQuery $search, ?array $window, bool $healthChecks): array
    {
        // A chunk holds at most LIMIT lines (docs/03 §9), so one always fits.
        /** @var list<LineRow> $rows */
        $rows = $this->lineQuery($chunkFilter, $search, $window, $healthChecks)
            ->orderBy('c.id')->orderBy('l.ord')
            ->limit(self::LIMIT + 1)->get()->map(static fn (object $row): array => (array) $row)->values()->all();

        if (count($rows) <= self::LIMIT) {
            return [$rows, false];
        }

        $cut = $rows[self::LIMIT]['chunk_id'];

        return [array_values(array_filter($rows, static fn (array $row): bool => $row['chunk_id'] !== $cut)), true];
    }

    /**
     * @param  array{CarbonImmutable, CarbonImmutable}|null  $window
     */
    private function lineQuery(\Closure $chunkFilter, LogSearchQuery $search, ?array $window, bool $healthChecks): Builder
    {
        $q = DB::query()
            ->fromRaw('log_chunks c CROSS JOIN LATERAL jsonb_array_elements(c.lines) WITH ORDINALITY AS l(e, ord)')
            ->select(['c.id as chunk_id', 'c.server_id', 'c.daemon_task_id', 'c.deployment_id', 'c.source_kind', 'c.source_id', 'c.runtime', 'c.project_id', 'c.environment_id', 'c.service_id', 'l.ord', 'c.created_at as stored_at', DB::raw('l.e::text as line')])
            ->where($chunkFilter);
        $this->lineFilter($q, $search, window: $window, healthChecks: $healthChecks);

        return $q;
    }

    /**
     * Oldest first by the lines' own time (the chunk's for a line without
     * one), then chunk and position.
     *
     * @param  list<LineRow>  $rows
     * @return list<LineRow>
     */
    private function byTime(array $rows): array
    {
        $times = [];

        foreach ($rows as $row) {
            /** @var array<string, mixed> $line */
            $line = json_decode($row['line'], true, 8, JSON_THROW_ON_ERROR);
            $times[] = (is_string($line['time'] ?? null) ? LogLineTime::sortKey($line['time']) : null) ?? str_replace(' ', 'T', $row['stored_at']).'.000000000';
        }

        $chunks = array_column($rows, 'chunk_id');
        $positions = array_column($rows, 'ord');
        array_multisort($times, SORT_STRING, $chunks, SORT_NUMERIC, $positions, SORT_NUMERIC, $rows);

        return $rows;
    }

    /**
     * 60 buckets (all levels; the level filter only narrows `matches`) and
     * the number of lines matching the whole query. Without `$healthChecks`
     * their lines are left out of both and counted last; the chunk counts
     * hold them, so they are subtracted (found through the text index: a
     * scope without such lines keeps its index-only histogram).
     *
     * @return array{list<LogBucketData>, int, int}
     */
    private function histogram(\Closure $chunkFilter, LogSearchQuery $search, CarbonImmutable $from, CarbonImmutable $to, bool $absolute, bool $healthChecks): array
    {
        $width = max(1, (int) ceil(($to->getTimestamp() - $from->getTimestamp()) / self::BUCKETS));
        // An absolute window counts lines by their own time (line by line).
        $bin = ['date_bin(make_interval(secs => ?), '.($absolute ? self::LINE_TIME : 'c.created_at').', ?::timestamptz) as bucket', [$width, $from->utc()->format('Y-m-d H:i:sP')]];
        $levels = $search->filters['level'] ?? [];
        $byChunk = ! $absolute && $search->text === [] && $search->excluded === [] && ! $search->has('stream') && ($levels === [] || $search->positive('level') === ['error'] && $search->negative('level') === []);

        if ($byChunk) {
            $q = DB::table('log_chunks as c')
                ->selectRaw($bin[0], $bin[1])
                ->selectRaw('sum(c.line_count) as total, sum(c.error_count) as errors')
                ->selectRaw($levels === [] ? 'sum(c.line_count) as matched' : 'sum(c.error_count) as matched');
        } else {
            $q = $this->countLines($search, $bin);
            $this->lineFilter($q, $search, withLevel: false, window: $absolute ? [$from, $to] : null, healthChecks: $healthChecks);
        }

        $rows = $this->perBucket($q->where($chunkFilter));
        $health = [];

        if (! $healthChecks) {
            $marker = '%'.HealthCheckLine::MARKER.'%';
            $q = $this->countLines($search, $bin)
                ->where($chunkFilter)
                ->whereRaw('lr_log_text(c.lines) ILIKE ?', [$marker])
                ->whereRaw(self::HEALTH_LINE, [$marker]);
            $this->lineFilter($q, $search, withLevel: false, window: $absolute ? [$from, $to] : null);
            $health = $this->perBucket($q);
        }

        $hidden = array_sum(array_column($health, 'matched'));
        $matches = array_sum(array_column($rows, 'matched')) - ($byChunk ? $hidden : 0);
        $buckets = [];
        $start = $from->getTimestamp();

        for ($i = 0; $i < self::BUCKETS; $i++) {
            $at = $start + $i * $width;
            $buckets[] = new LogBucketData(
                start: $at * 1000,
                end: ($at + $width) * 1000,
                total: max(0, ($rows[$at]['total'] ?? 0) - ($byChunk ? $health[$at]['total'] ?? 0 : 0)),
                errors: $rows[$at]['errors'] ?? 0,
            );
        }

        return [$buckets, max(0, $matches), $hidden];
    }

    /**
     * The counts of a grouped query, by the bucket's start (Unix seconds).
     *
     * @return array<int, array{total: int, errors: int, matched: int}>
     */
    private function perBucket(Builder $q): array
    {
        $rows = [];

        foreach ($q->groupBy('bucket')->get() as $row) {
            $row = (array) $row;
            $count = static fn (string $column): int => is_numeric($row[$column] ?? null) ? (int) $row[$column] : 0;
            $at = CarbonImmutable::parse(is_string($row['bucket'] ?? null) ? $row['bucket'] : 'now')->getTimestamp();
            $rows[$at] = ['total' => $count('total'), 'errors' => $count('errors'), 'matched' => $count('matched')];
        }

        return $rows;
    }

    /**
     * Counts expanded lines per bucket: all, errors and those of the query's
     * levels (`matched`).
     *
     * @param  array{literal-string, list<int|string>}  $bin
     */
    private function countLines(LogSearchQuery $search, array $bin): Builder
    {
        $kept = $this->levels($search);
        $q = DB::query()
            ->fromRaw('log_chunks c CROSS JOIN LATERAL jsonb_array_elements(c.lines) AS l(e)')
            ->selectRaw($bin[0], $bin[1])
            ->selectRaw("count(*) as total, count(*) FILTER (WHERE l.e->>'level' = 'error') as errors");

        return $kept === null
            ? $q->selectRaw('count(*) as matched')
            : $q->selectRaw("count(*) FILTER (WHERE l.e->>'level' = ANY(string_to_array(?, ','))) as matched", [implode(',', $kept)]);
    }

    /**
     * The levels the query keeps (positive ones, else all, minus negative
     * ones), for the `matched` count; unknown levels match nothing.
     *
     * @return list<string>|null null: no level filter
     */
    private function levels(LogSearchQuery $search): ?array
    {
        if (! $search->has('level')) {
            return null;
        }

        $levels = array_map(static fn (LogLineLevel $level): string => $level->value, LogLineLevel::cases());
        $in = $search->positive('level') === [] ? $levels : array_intersect($levels, $search->positive('level'));

        return array_values(array_diff($in, $search->negative('level')));
    }

    /**
     * Rows → explorer lines (in their order), with names for the scope.
     *
     * @param  list<LineRow>  $rows
     * @return list<LogEntryData>
     */
    private function hydrate(LogScope $scope, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $pluck = static fn (string $key): array => array_values(array_unique(array_filter(array_column($rows, $key), is_int(...))));

        $deployments = Deployment::query()->where('team_id', $scope->teamId)->whereIn('id', $pluck('deployment_id'))->get(['id', 'public_id', 'commit_sha'])->keyBy('id');
        $services = Service::query()->where('team_id', $scope->teamId)->whereIn('id', $pluck('service_id'))->get(['id', 'public_id', 'name'])->keyBy('id');
        $servers = Server::query()->where('team_id', $scope->teamId)->whereIn('id', $pluck('server_id'))->get(['id', 'public_id', 'name'])->keyBy('id');
        $environments = $scope->kind === 'environment' ? collect() : Environment::query()->where('team_id', $scope->teamId)->whereIn('id', $pluck('environment_id'))->pluck('name', 'id');
        $projects = $scope->kind === 'team' ? Project::query()->where('team_id', $scope->teamId)->whereIn('id', $pluck('project_id'))->pluck('name', 'id') : collect();
        $tasks = DaemonTask::query()->where('team_id', $scope->teamId)->whereIn('id', $pluck('daemon_task_id'))->get(['id', 'type', 'spec'])->keyBy('id');

        // Once per task: reading a spec costs more than the rest of a line.
        $ofTask = $tasks->map(static function (DaemonTask $task): ?string {
            try {
                $spec = $task->taskSpec();
            } catch (InvalidArgumentException) {
                return null;
            }

            return match (true) {
                $spec instanceof LogsSpec, $spec instanceof AccessSpec, $spec instanceof SessionSpec, $spec instanceof InspectContainerSpec,
                $spec instanceof DbImportSpec, $spec instanceof DbExportSpec => $spec->workload,
                default => null,
            };
        });
        $workloadOf = static fn (array $row): ?string => match (true) {
            $row['source_kind'] === 'workload' => is_string($row['source_id']) ? $row['source_id'] : null,
            is_int($row['daemon_task_id'] ?? null) => $ofTask->get($row['daemon_task_id']),
            default => null,
        };
        $workloads = array_values(array_unique(array_filter(array_map($workloadOf, $rows), is_string(...))));
        $slots = $workloads === [] ? collect() : Placement::query()->where('team_id', $scope->teamId)->whereIn('workload_id', $workloads)->pluck('slot', 'workload_id');

        $entries = [];

        foreach ($rows as $row) {
            /** @var array<string, mixed> $line */
            $line = json_decode($row['line'], true, 8, JSON_THROW_ON_ERROR);
            $text = is_string($line['text'] ?? null) ? $line['text'] : '';
            $stream = is_string($line['stream'] ?? null) ? LogStream::tryFrom($line['stream']) : null;
            $deployment = $row['deployment_id'] === null ? null : $deployments->get($row['deployment_id']);
            $service = $row['service_id'] === null ? null : $services->get($row['service_id']);
            $workload = $workloadOf($row);
            $slot = $workload === null ? null : $slots->get($workload);
            $environment = $row['environment_id'] === null ? null : $environments->get($row['environment_id']);
            $project = $row['project_id'] === null ? null : $projects->get($row['project_id']);
            $server = $servers->get($row['server_id']);
            $source = ! $row['runtime'] && $row['source_kind'] === LogSourceKind::Task->value ? LogLineSource::Build : LogLineSource::Runtime;

            $entries[] = new LogEntryData(
                id: $row['chunk_id'].'-'.($row['ord'] - 1),
                time: is_string($line['time'] ?? null) ? $line['time'] : '',
                level: LogLineLevel::from(LogLevel::of($line)),
                source: $source,
                service: $service instanceof Service ? $service->name : 'launchroom',
                serviceId: $service instanceof Service ? $service->public_id : null,
                replica: is_int($slot) ? (string) ($slot + 1) : null,
                server: $server instanceof Server ? $server->name : null,
                deployment: $deployment instanceof Deployment ? ($deployment->commit_sha !== null ? substr($deployment->commit_sha, 0, 7) : $deployment->public_id) : null,
                deploymentId: $deployment instanceof Deployment ? $deployment->public_id : null,
                stream: $stream ?? LogStream::Stdout,
                message: mb_substr($text, 0, 8000),
                environment: is_string($environment) ? $environment : null,
                project: is_string($project) ? $project : null,
                serverId: $server instanceof Server ? $server->public_id : null,
                webServer: $source === LogLineSource::Runtime && $service instanceof Service && WebServerLine::matches($text),
                healthCheck: $source === LogLineSource::Runtime && HealthCheckLine::matches($text),
            );
        }

        return $entries;
    }

    /**
     * @return list<DeployMarkerData>
     */
    private function markers(LogScope $scope, LogQueryData $query, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return DeployMarkers::query(static function (Builder $q) use ($scope, $query): void {
            $q->where('d.team_id', $scope->teamId);

            if ($scope->environmentId !== null) {
                $q->where('d.environment_id', $scope->environmentId);
            }

            if ($scope->kind === 'project') {
                $q->where('e.project_id', $scope->projectId);
            }

            if ($query->service !== null) {
                $q->where('s.public_id', $query->service);
            }
        }, $from, $to->addMinute());
    }

    private function empty(CarbonImmutable $from, CarbonImmutable $to, int $after, int $tailing): LogExplorerPageData
    {
        $width = (int) ceil(($to->getTimestamp() - $from->getTimestamp()) / self::BUCKETS);
        $buckets = [];

        for ($i = 0; $i < self::BUCKETS; $i++) {
            $at = $from->getTimestamp() + $i * $width;
            $buckets[] = new LogBucketData($at * 1000, ($at + $width) * 1000, 0, 0);
        }

        return new LogExplorerPageData([], [], $from->toIso8601String(), $to->toIso8601String(), $after, false, $tailing, $buckets, 0);
    }

    /**
     * @param  list<string>  $names
     * @return list<int>
     */
    private function serviceIds(LogScope $scope, array $names): array
    {
        return $this->ids(Service::query()->where('team_id', $scope->teamId)->when($scope->projectId !== null, static fn ($q) => $q->where('project_id', $scope->projectId)), $names, ['name', 'slug']);
    }

    /**
     * @param  list<string>  $names
     * @return list<int>
     */
    private function environmentIds(LogScope $scope, array $names): array
    {
        return $this->ids(Environment::query()->where('team_id', $scope->teamId)->when($scope->projectId !== null, static fn ($q) => $q->where('project_id', $scope->projectId)), $names, ['name', 'slug']);
    }

    /**
     * @param  list<string>  $names
     * @return list<int>
     */
    private function projectIds(LogScope $scope, array $names): array
    {
        return $this->ids(Project::query()->where('team_id', $scope->teamId), $names, ['name', 'slug']);
    }

    /**
     * @param  list<string>  $names
     * @return list<int>
     */
    private function serverIds(LogScope $scope, array $names): array
    {
        return $this->ids(Server::query()->where('team_id', $scope->teamId), $names, ['name']);
    }

    /**
     * Short SHAs (any prefix of 4+ hex characters) or deployment ids.
     *
     * @param  list<string>  $values
     * @return list<int>
     */
    private function deploymentIds(LogScope $scope, array $values): array
    {
        $q = Deployment::query()->where('team_id', $scope->teamId)->where(static function (\Illuminate\Contracts\Database\Query\Builder $q) use ($values): void {
            foreach ($values as $value) {
                $q->orWhere('public_id', $value);

                if (preg_match('/^[0-9a-f]{4,64}$/i', $value) === 1) {
                    $q->orWhere('commit_sha', 'like', strtolower($value).'%');
                }
            }
        });

        /** @var list<int> */
        return $q->limit(1000)->pluck('id')->all();
    }

    /**
     * Ids of rows whose name (or slug) equals one of the values, case-insensitive.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<covariant Model>  $query
     * @param  list<string>  $values
     * @param  list<string>  $columns
     * @return list<int>
     */
    private function ids(\Illuminate\Database\Eloquent\Builder $query, array $values, array $columns): array
    {
        $lower = array_map(mb_strtolower(...), $values);
        $query->where(static function (\Illuminate\Contracts\Database\Query\Builder $q) use ($lower, $columns): void {
            foreach ($columns as $column) {
                $q->orWhereIn($column === 'slug' ? DB::raw('lower(slug)') : DB::raw('lower(name)'), $lower);
            }
        });

        /** @var list<int> */
        return $query->limit(1000)->pluck('id')->all();
    }

    private static function escapeLike(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }
}
