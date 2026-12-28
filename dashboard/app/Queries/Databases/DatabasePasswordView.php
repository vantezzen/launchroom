<?php

declare(strict_types=1);

namespace App\Queries\Databases;

use App\Data\Databases\DatabasePasswordData;
use App\Data\Databases\DatabasePasswordRunData;
use App\Data\Databases\PasswordServiceData;
use App\Data\Databases\PastedPasswordData;
use App\Data\Services\DatabaseSource;
use App\Drivers\DatabaseEngines\PasswordChange;
use App\Enums\Databases\DatabasePasswordStatus;
use App\Enums\Databases\PasswordChangeMode;
use App\Enums\Databases\PasswordRestartState;
use App\Enums\DeploymentStatus;
use App\Enums\RemoteAccess\RemoteAccessKind;
use App\Enums\TaskBackedAccessStatus;
use App\Models\Databases\DatabasePasswordRun;
use App\Models\Deployment;
use App\Models\RemoteAccess\RemoteAccess;
use App\Models\ServiceInstance;
use App\Models\Variable;
use App\Services\Databases\DatabasePasswords;
use App\Services\Databases\PasswordEnv;
use App\Services\Databases\PasswordUse;
use App\Services\Databases\PasswordUsers;

/**
 * What changing a database's password does and how the newest change goes
 * (D180, docs/14 §20): an open one, and a finished one for a day.
 */
final readonly class DatabasePasswordView
{
    public function __construct(
        private DatabasePasswords $passwords,
        private PasswordUsers $users,
        private PasswordEnv $env,
    ) {}

    public function for(ServiceInstance $instance): ?DatabasePasswordData
    {
        $instance->loadMissing(['service', 'environment.project']);
        $source = $instance->databaseSource();
        $change = $this->passwords->changeOf($instance);

        if (! $source instanceof DatabaseSource || ! $change instanceof PasswordChange) {
            return null;
        }

        $latest = DatabasePasswordRun::query()->where('service_instance_id', $instance->id)->with('actor')->latest('id')->first();
        $open = $latest instanceof DatabasePasswordRun && ! $latest->status->isTerminal();
        $password = $open ? null : $this->env->applied($instance);

        return new DatabasePasswordData(
            serviceName: $instance->service->name,
            environmentName: $instance->environment->name,
            engineLabel: $source->engine->label(),
            key: $change->key,
            mode: $change->mode,
            keepsRoot: $change->mode === PasswordChangeMode::Both,
            unavailable: $open ? null : $this->passwords->refusal($instance)?->message,
            restarts: $open ? [] : array_map(fn (PasswordUse $use): PasswordServiceData => $this->service($instance, $use->instance, PasswordRestartState::Waiting), $this->users->restarts($instance)),
            pasted: $password === null ? [] : array_map(static fn (Variable $variable): PastedPasswordData => new PastedPasswordData(
                id: $variable->public_id,
                key: $variable->key,
                serviceName: $variable->service?->name,
                projectName: $variable->project->name,
            ), $this->users->pasted($instance, $password)),
            openAccesses: RemoteAccess::query()
                ->where('service_instance_id', $instance->id)
                ->where('kind', RemoteAccessKind::Database->value)
                ->whereIn('status', [TaskBackedAccessStatus::Pending->value, TaskBackedAccessStatus::Open->value])
                ->count(),
            run: $latest instanceof DatabasePasswordRun && ($open || $latest->finished_at?->gt(now()->subDay()) === true) ? $this->run($instance, $latest) : null,
        );
    }

    private function run(ServiceInstance $instance, DatabasePasswordRun $run): DatabasePasswordRunData
    {
        $deployments = Deployment::query()->whereKey(array_filter([...array_column($run->services, 'deployment'), $run->database_deployment_id]))->get()->keyBy('id');
        $services = ServiceInstance::query()->whereKey(array_column($run->services, 'instance'))->with(['service', 'environment'])->get()->keyBy('id');
        $done = in_array($run->status, [DatabasePasswordStatus::Succeeded, DatabasePasswordStatus::PutBack, DatabasePasswordStatus::Finishing], true);
        $state = static fn (?int $deployment): PasswordRestartState => $done ? PasswordRestartState::Done : self::state($deployments->get($deployment ?? 0));
        $rows = [];

        foreach ($run->services as $entry) {
            $service = $services->get($entry['instance']);

            if ($service instanceof ServiceInstance) {
                $rows[] = $this->service($instance, $service, $state($entry['deployment']));
            }
        }

        $database = $this->service($instance, $instance, $state($run->database_deployment_id));

        return new DatabasePasswordRunData(
            id: $run->public_id,
            status: $run->status,
            restoring: $run->restoring,
            services: $this->passwords->changeOf($instance)?->mode === PasswordChangeMode::AtStart ? [$database, ...$rows] : [...$rows, $database],
            error: $run->error,
            actorName: $run->actor?->name,
            startedAt: $run->created_at?->toImmutable(),
            finishedAt: $run->finished_at?->toImmutable(),
            canPutBack: $run->status === DatabasePasswordStatus::Attention && ! $run->restoring,
        );
    }

    private function service(ServiceInstance $database, ServiceInstance $instance, PasswordRestartState $state): PasswordServiceData
    {
        return new PasswordServiceData(
            id: $instance->public_id,
            name: $instance->service->name,
            environmentName: $instance->environment_id === $database->environment_id ? null : $instance->environment->name,
            state: $state,
        );
    }

    private static function state(?Deployment $deployment): PasswordRestartState
    {
        return match (true) {
            ! $deployment instanceof Deployment => PasswordRestartState::Waiting,
            $deployment->status === DeploymentStatus::Failed, $deployment->status === DeploymentStatus::Cancelled => PasswordRestartState::Failed,
            $deployment->status->isFinished() => PasswordRestartState::Done,
            default => PasswordRestartState::Restarting,
        };
    }
}
