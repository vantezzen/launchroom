<?php

declare(strict_types=1);

namespace App\Actions\Crons;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Protocol\V1\Tasks\CronRequestTaskSpec;
use App\Data\Services\CronRequest;
use App\Data\Services\ScheduleSettings;
use App\Enums\AuditAction;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\ServerStatus;
use App\Enums\ServiceKind;
use App\Enums\WorkloadRole;
use App\Exceptions\DomainRuleViolation;
use App\Models\DaemonTask;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Tasks\DaemonTasks;
use Illuminate\Support\Facades\DB;

/**
 * Run now of a request-path cron (D139): a `cron_request` task pinned to
 * the cron's server, which requests the path of its live placement once,
 * now, from its signed desired state (nothing else travels). The schedule
 * goes on; a run still going on the server makes the task fail, as the
 * schedule skips a due minute then. Its `cron_runs` row has no workload
 * and points at the task ({@see RecordCronRequestRun} fills it in). The
 * timeout is the cron's, at most an hour. Same permission as commands; the
 * caller has authorized the user.
 */
final readonly class StartCronRequestRun
{
    public const int MAX_TIMEOUT_SECONDS = 3600;

    /** Room for the server to report after the request's own timeout. */
    private const int REPORT_MARGIN_SECONDS = 60;

    public function __construct(
        private DaemonTasks $tasks,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, User $user, AuditActor $actor): DaemonTask
    {
        $instance->loadMissing(['service', 'environment', 'activeDeployment.revision']);
        $deployment = $instance->activeDeployment;
        $schedule = $deployment?->revision?->spec->service($instance->service->public_id)?->deploy->schedule;
        $request = $schedule?->request;

        if ($instance->service->kind !== ServiceKind::Cron || ! $schedule instanceof ScheduleSettings || ! $request instanceof CronRequest) {
            throw DomainRuleViolation::conflict('Only a cron that requests a path runs this way. Deploy the change first if you just switched it.');
        }

        $placement = Placement::query()
            ->where('deployment_id', $deployment->id)
            ->where('role', WorkloadRole::Serving->value)
            ->with('server')
            ->orderBy('id')
            ->first();
        $server = $placement?->server;

        if (! $placement instanceof Placement || ! $server instanceof Server) {
            throw DomainRuleViolation::conflict('Run now uses the live version. Deploy this cron first.');
        }

        if ($server->status !== ServerStatus::Online) {
            throw DomainRuleViolation::conflict("{$server->name} is offline. Run now works once it is back.");
        }

        if (! $server->supportsDaemonFeature(DaemonFeature::CronRequest)) {
            throw DomainRuleViolation::conflict("{$server->name} runs an older version of launchroom that can’t request paths. Update launchroom on the server.");
        }

        $timeout = min($schedule->timeoutSeconds ?? ScheduleSettings::DEFAULT_REQUEST_TIMEOUT_SECONDS, self::MAX_TIMEOUT_SECONDS);

        return DB::transaction(function () use ($instance, $user, $actor, $placement, $server, $request, $timeout): DaemonTask {
            ServiceInstance::query()->whereKey($instance->id)->lockForUpdate()->value('id');

            $open = DaemonTask::query()
                ->where('server_id', $server->id)
                ->where('type', DaemonTaskType::CronRequest->value)
                ->whereIn('id', DB::table('cron_runs')->where('service_instance_id', $instance->id)->whereNotNull('daemon_task_id')->select('daemon_task_id'))
                ->open()
                ->exists();

            if ($open) {
                throw DomainRuleViolation::conflict('Run now is already going for this cron.');
            }

            $task = $this->tasks->create($instance->team_id, new CronRequestTaskSpec($placement->workload_id), $timeout + self::REPORT_MARGIN_SECONDS, pin: $server, requestedById: $user->id);

            DB::table('cron_runs')->insert([
                'team_id' => $instance->team_id,
                'service_instance_id' => $instance->id,
                'deployment_id' => $placement->deployment_id,
                'server_id' => $server->id,
                'daemon_task_id' => $task->id,
                'started_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::CommandStarted,
                actor: $actor,
                teamId: $instance->team_id,
                subjectType: 'service',
                subjectId: $instance->service->public_id,
                meta: [
                    'task' => $task->public_id,
                    'environment' => $instance->environment->public_id,
                    'server' => $server->public_id,
                    'request' => $request->label(),
                    'scheduled' => true,
                    'timeoutSeconds' => $timeout,
                ],
            ));

            return $task;
        });
    }
}
