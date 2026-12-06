<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Services\CronRunData;
use App\Enums\Commands\CommandRunStatus;
use App\Models\ServiceInstance;
use App\Support\Deployments\ExitMeaning;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A cron service's recent runs, newest first (G19), for its panel: the
 * scheduled ones launchroomd reported and the ones started with Run now
 * (D131), which are one-off command runs and read their outcome from
 * there. A request-path cron's runs carry the app's answer (D139). The
 * caller authorizes viewing the service.
 */
final readonly class CronRunHistory
{
    public const int LIMIT = 20;

    private const array COLUMNS = ['r.started_at', 'r.finished_at', 'r.exit_code', 'r.oom_killed', 'r.timed_out', 'r.command_run_id',
        'r.http_status', 'r.duration_ms', 'r.response_snippet', 'r.request_error', 't.public_id as task_id',
        'c.public_id as run_id', 'c.status as run_status', 'c.exit_code as run_exit_code', 'c.started_at as run_started_at',
        'c.created_at as run_created_at', 'c.finished_at as run_finished_at'];

    /**
     * @return list<CronRunData>
     */
    public function for(ServiceInstance $instance, int $limit = self::LIMIT): array
    {
        $rows = $this->query($instance)
            ->orderByRaw('coalesce(r.started_at, r.finished_at, c.started_at, c.created_at) desc')
            ->limit($limit)
            ->get(self::COLUMNS);
        $out = [];

        foreach ($rows as $row) {
            $out[] = $row->command_run_id !== null ? $this->manual($row) : $this->scheduled($row);
        }

        return $out;
    }

    /**
     * The run a Run now of a request-path cron started (D139), by its task.
     */
    public function forTask(ServiceInstance $instance, string $taskId): ?CronRunData
    {
        $row = $this->query($instance)->where('t.public_id', $taskId)->first(self::COLUMNS);

        return $row === null ? null : $this->scheduled($row);
    }

    private function query(ServiceInstance $instance): Builder
    {
        return DB::table('cron_runs as r')
            ->leftJoin('command_runs as c', 'c.id', '=', 'r.command_run_id')
            ->leftJoin('daemon_tasks as t', 't.id', '=', 'r.daemon_task_id')
            ->where('r.team_id', $instance->team_id)
            ->where('r.service_instance_id', $instance->id);
    }

    /** A run launchroomd reported, or a request-path cron's Run now. */
    private function scheduled(object $row): CronRunData
    {
        $code = is_numeric($row->exit_code ?? null) ? (int) $row->exit_code : null;
        $oom = (bool) ($row->oom_killed ?? false);
        $timedOut = (bool) ($row->timed_out ?? false);
        $finished = $this->time($row->finished_at ?? null);
        $status = is_numeric($row->http_status ?? null) ? (int) $row->http_status : null;
        $error = is_string($row->request_error ?? null) ? $row->request_error : null;
        $requested = $status !== null || $error !== null;

        return new CronRunData(
            startedAt: $this->time($row->started_at ?? null),
            finishedAt: $finished,
            exitCode: $requested ? null : $code,
            oomKilled: $oom,
            running: $finished === null,
            failed: $finished !== null && ($timedOut || $oom || ($code !== null && $code !== 0)),
            exitMeaning: match (true) {
                $finished === null => null,
                $timedOut => 'it ran past its timeout',
                $status !== null => $status >= 200 && $status < 300 ? null : "the app answered {$status}",
                $error !== null => $error,
                default => ExitMeaning::of($code, $oom),
            },
            timedOut: $timedOut,
            manual: is_string($row->task_id ?? null),
            statusCode: $status,
            durationMs: is_numeric($row->duration_ms ?? null) ? (int) $row->duration_ms : null,
            response: is_string($row->response_snippet ?? null) && $row->response_snippet !== '' ? $row->response_snippet : null,
            requestError: $error,
            taskId: is_string($row->task_id ?? null) ? $row->task_id : null,
        );
    }

    /** A Run now: its command run's status says how it went. */
    private function manual(object $row): CronRunData
    {
        $status = CommandRunStatus::tryFrom(is_string($row->run_status ?? null) ? $row->run_status : '') ?? CommandRunStatus::Error;
        $code = is_numeric($row->run_exit_code ?? null) ? (int) $row->run_exit_code : null;
        $finished = $status->isTerminal() ? $this->time($row->run_finished_at ?? null) ?? $this->time($row->run_started_at ?? null) : null;

        return new CronRunData(
            startedAt: $this->time($row->run_started_at ?? null) ?? $this->time($row->run_created_at ?? null),
            finishedAt: $finished,
            exitCode: $code,
            oomKilled: false,
            running: ! $status->isTerminal(),
            failed: in_array($status, [CommandRunStatus::Failed, CommandRunStatus::TimedOut, CommandRunStatus::Error], true),
            exitMeaning: match ($status) {
                CommandRunStatus::Failed => ExitMeaning::of($code, false),
                CommandRunStatus::TimedOut => 'it ran past its timeout',
                CommandRunStatus::Cancelled => 'cancelled',
                CommandRunStatus::Error => 'the server couldn’t run it',
                default => null,
            },
            timedOut: $status === CommandRunStatus::TimedOut,
            manual: true,
            commandRunId: is_string($row->run_id ?? null) ? $row->run_id : null,
        );
    }

    private function time(mixed $value): ?string
    {
        return is_string($value) ? CarbonImmutable::parse($value)->toIso8601ZuluString() : null;
    }
}
