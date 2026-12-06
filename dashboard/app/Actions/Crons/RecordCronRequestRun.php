<?php

declare(strict_types=1);

namespace App\Actions\Crons;

use App\Data\Protocol\V1\CronRequestResult;
use App\Enums\DaemonTaskStatus;
use App\Models\DaemonTask;
use App\Services\Deployments\DeploymentLogMasker;
use App\Support\Cron\CronRunColumns;
use App\Support\Metrics\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Fills in the `cron_runs` row of a finished Run now of a request-path
 * cron (D139) from its `cron_request` task: when the request started and
 * ended, the answer's status, duration and masked snippet, failed unless
 * 2xx, or why the server didn't run it (the previous run still going, the
 * app not running there). Idempotent: a finished row stays as it is.
 */
final readonly class RecordCronRequestRun
{
    public function __construct(
        private DeploymentLogMasker $masker,
    ) {}

    public function handle(DaemonTask $task): void
    {
        $row = DB::table('cron_runs')->where('daemon_task_id', $task->id)->whereNull('finished_at')->first(['id', 'deployment_id', 'started_at']);

        if ($row === null || ! $task->status->isTerminal()) {
            return;
        }

        $result = $task->status === DaemonTaskStatus::Succeeded ? $task->result?->cronRequest : null;

        if (! $result instanceof CronRequestResult) {
            DB::table('cron_runs')->where('id', $row->id)->update([
                'finished_at' => $task->finished_at ?? now(),
                'exit_code' => 1,
                'request_error' => mb_substr($this->reason($task), 0, 256),
                'updated_at' => now(),
            ]);

            return;
        }

        $outcome = $result->outcome();
        $started = CarbonImmutable::parse($result->startedAt)->utc();
        $deploymentId = Cast::id($row->deployment_id ?? null);
        $status = $outcome->statusCode();

        DB::table('cron_runs')->where('id', $row->id)->update([
            'started_at' => $started,
            'finished_at' => $started->addMilliseconds(max(0, $outcome->durationMs)),
            'exit_code' => $status !== null && $status >= 200 && $status < 300 ? 0 : 1,
            'timed_out' => $result->timedOut === true,
            ...CronRunColumns::request($outcome, fn (string $text): string => $deploymentId === 0 ? $text : $this->masker->mask($deploymentId, $text)),
            'updated_at' => now(),
        ]);
    }

    private function reason(DaemonTask $task): string
    {
        $error = trim($task->error ?? '');

        return match (true) {
            $task->status === DaemonTaskStatus::Cancelled => 'cancelled',
            $error !== '' => strtok($error, "\n") ?: $error,
            default => 'the server couldn’t run it',
        };
    }
}
