<?php

declare(strict_types=1);

namespace App\Services\Databases;

use App\Data\Specs\EnvironmentSpec;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Project;
use App\Models\ServiceInstance;
use App\Models\Variable;
use App\Services\Crypto\ProjectKeyring;
use App\Services\Variables\VariableStore;
use SensitiveParameter;

/**
 * Who has a database's password (D180, docs/14 §20): the running services
 * whose variables lead to it, and the variables someone pasted it into.
 */
final readonly class PasswordUsers
{
    /** Shorter values are found by chance in unrelated variables. */
    private const int PASTED_MIN_LENGTH = 12;

    public function __construct(
        private PasswordEnv $env,
        private ProjectKeyring $keyring,
        private VariableStore $variables,
    ) {}

    /**
     * The running services with the password in their environment, workers
     * and crons included, also in previews that use this database; without
     * the database itself. Stopped ones get the current password when they
     * start.
     *
     * @return list<PasswordUse>
     */
    public function restarts(ServiceInstance $database): array
    {
        $database->loadMissing(['service', 'environment.project']);
        $key = $this->env->key($database);

        if ($key === null) {
            return [];
        }

        $instances = ServiceInstance::query()
            ->whereIn('environment_id', $this->environments($database))
            ->whereKeyNot($database->id)
            ->whereNotNull('active_deployment_id')
            ->whereNull('stopped_at')
            ->whereNull('removed_at')
            ->with(['service', 'environment', 'activeDeployment.revision'])
            ->orderBy('id')
            ->get();
        $uses = [];

        foreach ($instances as $instance) {
            $keys = array_keys($this->carries($database, $instance, $instance->activeDeployment, $key, 'x'));

            if ($keys !== []) {
                $uses[] = new PasswordUse($instance, $keys);
            }
        }

        return $uses;
    }

    /** Whether what $instance runs now has $password wherever it has the database's password. */
    public function current(ServiceInstance $database, ServiceInstance $instance, #[SensitiveParameter] string $password): bool
    {
        $deployment = $instance->activeDeployment;

        if (! $deployment instanceof Deployment || $deployment->env_snapshot === null) {
            return false;
        }

        $snapshot = $this->keyring->decryptSnapshot($database->environment->project, $deployment->public_id, $deployment->env_snapshot);

        return array_all(
            $this->carries($database, $instance, $deployment, (string) $this->env->key($database), $password),
            static fn (string $value, string $name): bool => ($snapshot[$name] ?? null) === $value,
        );
    }

    /**
     * Variables of the team that hold $password as text instead of a
     * reference: launchroom doesn't change them.
     *
     * @return list<Variable>
     */
    public function pasted(ServiceInstance $database, #[SensitiveParameter] string $password): array
    {
        if (strlen($password) < self::PASTED_MIN_LENGTH) {
            return [];
        }

        $own = $this->env->variable($database)?->id;
        $found = [];
        $projects = Project::query()->where('team_id', $database->team_id)->get()->keyBy('id');

        foreach (Variable::query()->where('team_id', $database->team_id)->whereNull('connection_id')->with(['service', 'targets.environment'])->lazyById(200) as $variable) {
            $project = $projects->get($variable->project_id);

            if ($variable->public_id !== $own && $project instanceof Project && str_contains($this->variables->plaintext($project, $variable), $password)) {
                $variable->setRelation('project', $project);
                $found[] = $variable;
            }
        }

        return $found;
    }

    /**
     * @return array<string, string>
     */
    private function carries(ServiceInstance $database, ServiceInstance $instance, ?Deployment $deployment, string $key, #[SensitiveParameter] string $password): array
    {
        $spec = $deployment?->revision?->spec;

        return $spec instanceof EnvironmentSpec
            ? $this->env->values($database->environment->project, $spec, $instance->service->public_id, $database->service->public_id, $key, $password)
            : [];
    }

    /**
     * The database's environment and the previews that share it.
     *
     * @return list<int>
     */
    private function environments(ServiceInstance $database): array
    {
        $base = $database->environment;
        $ids = [$base->id];
        $previews = Environment::query()
            ->where('project_id', $base->project_id)
            ->where('base_environment_id', $base->id)
            ->where('secrets_withheld', false)
            ->whereNotNull('last_applied_revision_id')
            ->with('lastAppliedRevision')
            ->get();

        foreach ($previews as $preview) {
            if (($preview->lastAppliedRevision?->spec->sharedServices[$database->service->public_id] ?? null) === $base->public_id) {
                $ids[] = $preview->id;
            }
        }

        return $ids;
    }
}
