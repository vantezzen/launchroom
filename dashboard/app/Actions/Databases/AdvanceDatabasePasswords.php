<?php

declare(strict_types=1);

namespace App\Actions\Databases;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Protocol\V1\Tasks\DbPasswordSpec;
use App\Data\Tasks\TaskSeal;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\AuditAction;
use App\Enums\Backups\RestoreRunStatus;
use App\Enums\DaemonTaskStatus;
use App\Enums\Databases\DatabasePasswordStatus;
use App\Enums\Databases\PasswordChangeMode;
use App\Enums\Databases\PasswordRefusal;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentTrigger;
use App\Enums\Moves\MoveItemStatus;
use App\Events\CanvasChanged;
use App\Models\Backups\RestoreRun;
use App\Models\DaemonTask;
use App\Models\Databases\DatabasePasswordRun;
use App\Models\Deployment;
use App\Models\Moves\ServerMoveItem;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Databases\PasswordSwitch;
use App\Services\Databases\PasswordUsers;
use App\Services\Databases\PasswordVault;
use App\Services\Databases\RunPasswords;
use App\Services\Deployments\DeploymentFactory;
use App\Services\Tasks\DaemonTasks;
use App\Services\Tasks\TaskCancellation;
use App\Support\Audit\AuditNames;
use App\Support\Metrics\Cast;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Moves password changes of databases forward (D180, docs/14 §20), after a
 * task or restart finished, every few seconds while one waits, and from the
 * transfers tick. The same steps lead to the new password and, with
 * `restoring`, back to the old one:
 *
 * - changing: a `db_password` task sets the password in the engine (the old
 *   one keeps working where the engine knows two). Nothing else changed yet:
 *   when it can't be set, the old one is put back and the run ends as
 *   failed. Then the variable and the applied revision get it, in the same
 *   transaction that starts the restarts;
 * - restarting: every running service whose environment has the password
 *   restarts, then the database (ClickHouse reads its password at start, so
 *   there the database goes first). A service that runs with the right
 *   password already is skipped, which makes trying again safe;
 * - finishing: MySQL and MariaDB forget the old password.
 *
 * After the switch nothing turns around on its own: a failed step waits for
 * someone as `attention`, with both passwords kept.
 */
final readonly class AdvanceDatabasePasswords
{
    private const int TASK_TIMEOUT_SECONDS = 60;

    /** A server that doesn't pick the task up within this isn't there. */
    private const int PICKUP_SECONDS = 120;

    /** A lost result says nothing about the password, and the task may run again. */
    private const int TASK_ATTEMPTS = 3;

    public function __construct(
        private DatabaseEngines $engines,
        private DaemonTasks $tasks,
        private TaskCancellation $cancellation,
        private PasswordVault $vault,
        private PasswordSwitch $switch,
        private PasswordUsers $users,
        private DeploymentFactory $factory,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @return bool whether a run waits (the caller looks again soon)
     */
    public function handle(): bool
    {
        $ids = DatabasePasswordRun::query()->whereIn('status', DatabasePasswordStatus::working())->orderBy('id')->pluck('id');
        $waiting = false;

        foreach ($ids as $id) {
            try {
                $waiting = DB::transaction(fn (): bool => $this->advance(Cast::id($id))) || $waiting;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $waiting;
    }

    private function advance(int $id): bool
    {
        $run = DatabasePasswordRun::query()->whereKey($id)->with(['serviceInstance.service', 'serviceInstance.environment.project', 'serviceInstance.environment.lastAppliedRevision', 'serviceInstance.activeDeployment.revision', 'task', 'actor'])->lockForUpdate()->first();

        if (! $run instanceof DatabasePasswordRun) {
            return false;
        }

        if ($this->arriving($run->serviceInstance)) {
            return true;
        }

        return match ($run->status) {
            DatabasePasswordStatus::Changing => $this->changing($run),
            DatabasePasswordStatus::Restarting => $this->restarting($run),
            DatabasePasswordStatus::Finishing => $this->finishing($run),
            default => false,
        };
    }

    /**
     * Its data is being put on another server: a dead one was replaced, or
     * its disk moved. Neither waits for a password change.
     */
    private function arriving(ServiceInstance $instance): bool
    {
        return RestoreRun::query()->where('target_service_instance_id', $instance->id)->whereIn('status', RestoreRunStatus::nonTerminal())->exists()
            || ServerMoveItem::query()->where('service_instance_id', $instance->id)->whereIn('status', array_filter(MoveItemStatus::cases(), static fn (MoveItemStatus $status): bool => $status->isActive()))->exists();
    }

    private function changing(DatabasePasswordRun $run): bool
    {
        if (! $this->mode($run)->changesWhileRunning()) {
            return $this->changed($run);
        }

        // Going back before anything else changed: the new password goes at once.
        $outcome = $this->setInEngine($run, keepOther: $this->mode($run)->keepsBoth() && ($run->switched_at !== null || ! $run->restoring));

        return match (true) {
            $outcome === null => true,
            $outcome === true => $this->changed($run),
            $run->switched_at !== null || $run->restoring => $this->attention($run, $outcome->message),
            // Nothing changed for sure (409: the server refused or never started).
            $outcome->isConflict() => $this->failed($run, $outcome->message),
            default => $this->turnAround($run, $outcome->message),
        };
    }

    /** The engine has the password: the variable follows. */
    private function changed(DatabasePasswordRun $run): bool
    {
        if ($run->restoring && $run->switched_at === null) {
            return $this->failed($run, $run->error ?? 'The password couldn’t be changed.');
        }

        $passwords = $this->vault->open($run);
        $refusal = $passwords instanceof RunPasswords ? $this->switch->to($run->serviceInstance, $passwords->target, $run->actor) : Refusal::on('service', 'The stored passwords of this change are gone.');

        if ($refusal instanceof Refusal) {
            return $run->switched_at === null && $this->mode($run)->changesWhileRunning()
                ? $this->turnAround($run, $refusal->message)
                : ($run->switched_at === null ? $this->failed($run, $refusal->message) : $this->attention($run, $refusal->message));
        }

        $run->forceFill(['switched_at' => $run->switched_at ?? now()]);
        $run->transitionTo(DatabasePasswordStatus::Restarting);
        CanvasChanged::forInstance($run->serviceInstance);

        return $this->restarting($run);
    }

    private function restarting(DatabasePasswordRun $run): bool
    {
        $passwords = $this->vault->open($run);

        if (! $passwords instanceof RunPasswords) {
            return $this->attention($run, 'The stored passwords of this change are gone.');
        }

        $steps = [
            fn (): true|string|null => $this->restartServices($run, $passwords),
            fn (): true|string|null => $this->restartDatabase($run, $passwords),
        ];
        $atStart = $this->mode($run) === PasswordChangeMode::AtStart;
        $problems = [];

        foreach ($atStart ? array_reverse($steps) : $steps as $step) {
            $done = $step();

            if ($done === null) {
                return true;
            }

            if ($done === true) {
                continue;
            }

            $problems[] = $done;

            // The database doesn't know the new password yet: the apps keep the old one.
            if ($atStart) {
                break;
            }
        }

        if ($problems !== []) {
            return $this->stopped($run, $problems);
        }

        if ($this->mode($run) === PasswordChangeMode::Both) {
            $run->transitionTo(DatabasePasswordStatus::Finishing);

            return $this->finishing($run);
        }

        return $this->finished($run);
    }

    /**
     * Something didn't restart. Some services have the new password and some
     * the old one, and a Redis or Valkey that restarted, or tried to, only
     * knows one of them: it gets both again before someone decides.
     *
     * @param  list<string>  $problems
     */
    private function stopped(DatabasePasswordRun $run, array $problems): bool
    {
        if ($this->mode($run) === PasswordChangeMode::BothUntilRestart) {
            $outcome = $this->setInEngine($run, keepOther: true);

            if ($outcome === null) {
                return true;
            }

            if ($outcome instanceof Refusal) {
                $problems[] = $outcome->message;
            }
        }

        return $this->attention($run, implode(' ', $problems));
    }

    /**
     * @return true|string|null true: all run with the password; null: some still restart; a string: what didn't
     */
    private function restartServices(DatabasePasswordRun $run, RunPasswords $passwords): true|string|null
    {
        $deployments = array_column($run->services, 'deployment', 'instance');
        $problems = [];
        $waiting = false;

        foreach ($this->users->restarts($run->serviceInstance) as $use) {
            $id = $use->instance->id;
            $deployments[$id] ??= null;
            $state = $this->restart($run, $use->instance, $passwords, $deployments[$id]);
            $waiting = $waiting || $state === null;

            if (is_string($state)) {
                $problems[] = $state;
            }
        }

        $services = array_map(static fn (int $instance): array => ['instance' => $instance, 'deployment' => $deployments[$instance]], array_keys($deployments));

        if ($services !== $run->services) {
            $run->forceFill(['services' => $services])->save();
        }

        if ($waiting) {
            return null;
        }

        return $problems === [] ? true : implode(' ', $problems);
    }

    /**
     * @return true|string|null as {@see self::restart()}
     */
    private function restartDatabase(DatabasePasswordRun $run, RunPasswords $passwords): true|string|null
    {
        $instance = $run->serviceInstance;
        $deployment = $run->database_deployment_id;
        $state = $this->restart($run, $instance, $passwords, $deployment);

        if ($deployment !== $run->database_deployment_id) {
            $run->forceFill(['database_deployment_id' => $deployment])->save();
        }

        // Its new containers serve before the next step talks to them.
        if ($state === true && ! DatabaseWorkloads::servingPlacement($instance) instanceof Placement) {
            $state = $this->comingBack($run) ? null : "{$instance->service->name} isn’t running.";
        }

        if ($state === true || $state === null) {
            return $state;
        }

        // The old containers came back. Redis and Valkey only know the old
        // password there, so the change starts over once.
        if (! $run->database_retried && $this->mode($run)->changesWhileRunning()) {
            $run->restartSteps();
            $run->forceFill(['database_retried' => true]);
            $run->transitionTo(DatabasePasswordStatus::Changing);

            return null;
        }

        return $state;
    }

    /**
     * Restarts $instance unless it runs with the password already.
     *
     * @param  int|null  $deploymentId  its restart so far, set when one starts
     * @return true|string|null true: runs with it; null: restarting; a string: why it didn't work
     */
    private function restart(DatabasePasswordRun $run, ServiceInstance $instance, RunPasswords $passwords, ?int &$deploymentId): true|string|null
    {
        $name = $instance->service->name.($instance->environment_id === $run->serviceInstance->environment_id ? '' : " in {$instance->environment->name}");
        $unfinished = Deployment::query()->where('service_instance_id', $instance->id)->unfinished()->orderBy('id')->get();

        if ($unfinished->contains(static fn (Deployment $deployment): bool => $deployment->status === DeploymentStatus::Ready)) {
            return "{$name} has a version that waits to be promoted. Promote or cancel it, then try again.";
        }

        if ($unfinished->isNotEmpty()) {
            return null;
        }

        if ($this->users->current($run->serviceInstance, $instance, $passwords->target)) {
            return true;
        }

        if ($deploymentId !== null) {
            $failed = Deployment::query()->whereKey($deploymentId)->value('failure_message');

            return "{$name} didn’t restart".(is_string($failed) && $failed !== '' ? ': '.rtrim($failed, '.').'.' : '.');
        }

        $active = $instance->activeDeployment;

        if (! $active instanceof Deployment || ! $active->canRerunImage()) {
            return "The image {$name} runs is no longer stored, so it can’t restart. Redeploy it, then try again.";
        }

        $deploymentId = $this->factory->rerun($active, DeploymentTrigger::Restart, $run->actor)->id;
        CanvasChanged::forInstance($instance);

        return null;
    }

    private function finishing(DatabasePasswordRun $run): bool
    {
        $outcome = $this->setInEngine($run, keepOther: false);

        return match (true) {
            $outcome === null => true,
            $outcome === true => $this->finished($run),
            default => $this->attention($run, 'Every service uses the '.($run->restoring ? 'old' : 'new').' password, but the other one still works. '.$outcome->message),
        };
    }

    /**
     * Has the server make the run's password the valid one.
     *
     * @return true|Refusal|null null: not done yet; a conflict (409): nothing changed; another refusal: nobody knows
     */
    private function setInEngine(DatabasePasswordRun $run, bool $keepOther): true|Refusal|null
    {
        $task = $run->task;

        if ($task instanceof DaemonTask) {
            if ($task->status === DaemonTaskStatus::Pending && $task->created_at?->lt(now()->subSeconds(self::PICKUP_SECONDS)) === true) {
                $this->cancellation->cancel($task);

                // Picked up at the last moment: its result still comes.
                return $task->refresh()->status->isTerminal()
                    ? $this->unanswered($run, 'The server of the database didn’t answer. Try again once it is online.')
                    : null;
            }

            if (! $task->status->isTerminal()) {
                return null;
            }

            if ($task->status === DaemonTaskStatus::Succeeded) {
                $run->forgetTask();
                $run->save();

                return true;
            }

            $refusal = $task->result?->dbPassword?->refusal;

            if ($refusal instanceof PasswordRefusal) {
                return $this->unanswered($run, $this->explain($run, $refusal), refused: true);
            }

            if ($run->task_attempts >= self::TASK_ATTEMPTS) {
                return Refusal::on('service', 'The password couldn’t be set in the database'.($task->error === null ? '.' : ': '.rtrim(mb_substr($task->error, 0, 300), '.').'.'));
            }
        }

        $placement = DatabaseWorkloads::servingPlacement($run->serviceInstance);

        if (! $placement instanceof Placement) {
            return $this->comingBack($run) ? null : $this->unanswered($run, "{$run->serviceInstance->service->name} isn’t running.");
        }

        $task = $this->tasks->create(
            $run->team_id,
            new DbPasswordSpec($placement->workload_id, $run->engine->value, $keepOther ? true : null),
            self::TASK_TIMEOUT_SECONDS,
            pin: $placement->server,
            seal: new TaskSeal(databasePassword: $run->id),
            requestedById: $run->actor_id,
        );
        $run->forceFill(['task_id' => $task->id, 'task_attempts' => $run->task_attempts + 1])->save();

        return null;
    }

    /** A database that restarts, crashed or lost its server gets a moment before the run gives up on it. */
    private function comingBack(DatabasePasswordRun $run): bool
    {
        $since = max($run->updated_at, $run->task?->finished_at);

        return $since?->gt(now()->subSeconds(self::PICKUP_SECONDS)) === true;
    }

    /**
     * The step ends without the password set. Only when no attempt that a
     * server took could have set it is it sure that nothing changed.
     *
     * @param  bool  $refused  the last attempt said that it changed nothing
     */
    private function unanswered(DatabasePasswordRun $run, string $why, bool $refused = false): Refusal
    {
        $harmless = $run->task instanceof DaemonTask && ($refused || $run->task->attempt === 0) ? 1 : 0;

        return $run->task_attempts > $harmless ? Refusal::on('service', $why) : Refusal::conflict($why);
    }

    private function explain(DatabasePasswordRun $run, PasswordRefusal $refusal): string
    {
        $key = $this->engines->for($run->engine)->passwordChange()?->key;

        return match ($refusal) {
            PasswordRefusal::LoginRefused => "The database doesn’t accept the password in {$key}. It was changed in the database by hand: put the password it uses into {$key} and deploy first.",
            PasswordRefusal::RootRefused => 'The database doesn’t accept its stored root password, which is needed to change this one.',
        };
    }

    /** Nobody knows whether the engine has the new password: set the old one, then end. */
    private function turnAround(DatabasePasswordRun $run, string $why): bool
    {
        $passwords = $this->vault->open($run);

        if (! $passwords instanceof RunPasswords) {
            return $this->attention($run, $why);
        }

        $this->vault->store($run, $passwords->turned());
        $run->forceFill(['restoring' => true, 'error' => mb_substr($why, 0, DatabasePasswordRun::NOTE_LIMIT)]);
        $run->forgetTask();
        $run->save();

        return $this->changing($run);
    }

    private function finished(DatabasePasswordRun $run): bool
    {
        $this->vault->retire($run);
        $run->transitionTo($run->restoring ? DatabasePasswordStatus::PutBack : DatabasePasswordStatus::Succeeded);
        $this->record($run, $run->restoring ? 'put_back' : 'changed');

        return false;
    }

    /** Ended with the old password everywhere. */
    private function failed(DatabasePasswordRun $run, string $why): bool
    {
        $run->forceFill(['passwords' => null]);
        $run->transitionTo(DatabasePasswordStatus::Failed, $why);
        $this->record($run, 'failed');

        return false;
    }

    private function attention(DatabasePasswordRun $run, string $why): bool
    {
        $run->transitionTo(DatabasePasswordStatus::Attention, $why);
        $this->record($run, 'attention');

        return false;
    }

    private function record(DatabasePasswordRun $run, string $outcome): void
    {
        $this->audit->handle(new AuditEntryData(
            action: AuditAction::DatabasePasswordChangeFinished,
            actor: AuditActor::system(),
            teamId: $run->team_id,
            subjectType: 'service',
            subjectId: $run->serviceInstance->service->public_id,
            meta: [...AuditNames::instance($run->serviceInstance), 'run' => $run->public_id, 'outcome' => $outcome],
        ));
    }

    private function mode(DatabasePasswordRun $run): PasswordChangeMode
    {
        return $this->engines->for($run->engine)->passwordChange()->mode ?? PasswordChangeMode::AtStart;
    }
}
