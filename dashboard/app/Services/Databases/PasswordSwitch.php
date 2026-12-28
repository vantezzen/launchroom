<?php

declare(strict_types=1);

namespace App\Services\Databases;

use App\Data\Specs\EnvironmentSpec;
use App\Data\Specs\VariableSpec;
use App\Data\Variables\VariableTargetRow;
use App\Models\Environment;
use App\Models\Project;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Models\Variable;
use App\Models\VariableTarget;
use App\Services\Environments\EnvironmentRevisions;
use App\Services\Variables\VariableStore;
use App\Support\Refusal;
use App\Support\Variables\VariableReferences;
use SensitiveParameter;

/**
 * Writes a database's new password into its variable and the environment's
 * applied revision (D180, docs/14 §20), inside the caller's transaction, so
 * the next deployment of any service has it and nothing shows as a staged
 * change. Other staged changes stay staged.
 */
final readonly class PasswordSwitch
{
    public function __construct(
        private PasswordEnv $env,
        private VariableStore $variables,
    ) {}

    /** Why the stored password can't be replaced, or null. */
    public function refusal(ServiceInstance $database): ?Refusal
    {
        $key = (string) $this->env->key($database);
        $spec = $this->env->variable($database);
        $row = $spec instanceof VariableSpec ? $this->row($database, $spec) : null;

        if (! $spec instanceof VariableSpec || $spec->withheld) {
            return Refusal::on('service', "{$database->service->name} has no {$key} variable. Add it with the password the database uses, then deploy.");
        }

        if (! $row instanceof Variable || $row->version !== $spec->version || $row->key !== $spec->key) {
            return Refusal::on('service', "{$key} has a change that isn’t deployed. Deploy or discard it first.");
        }

        if ($row->service_id !== $database->service_id || $row->connection_id !== null || VariableReferences::hasExpressions($this->variables->plaintext($database->environment->project, $row))) {
            return Refusal::on('service', "{$key} takes its value from another variable. Change the password there and in the database by hand.");
        }

        if (! $row->targets->contains(static fn (VariableTarget $target): bool => $target->environment_id === $database->environment_id)) {
            return Refusal::on('service', "{$key} applies to all previews. Delete this preview and create it again to replace its database.");
        }

        return null;
    }

    public function to(ServiceInstance $database, #[SensitiveParameter] string $password, ?User $user): ?Refusal
    {
        $environment = Environment::query()->whereKey($database->environment_id)->with(['lastAppliedRevision', 'project'])->lockForUpdate()->firstOrFail();
        $database->setRelation('environment', $environment);
        $refusal = $this->refusal($database);

        if ($refusal instanceof Refusal) {
            return $refusal;
        }

        if ($this->env->applied($database) === $password) {
            return null;
        }

        $spec = $environment->lastAppliedRevision?->spec;
        $old = $this->env->variable($database);

        if (! $spec instanceof EnvironmentSpec || ! $old instanceof VariableSpec) {
            return Refusal::on('service', 'The environment was never deployed.');
        }

        $row = $this->write($environment->project, $database, $old, $password, $user);
        $this->apply($environment, $spec, $database, $old, $row, $user);

        return null;
    }

    private function row(ServiceInstance $database, VariableSpec $spec): ?Variable
    {
        return Variable::query()->where('project_id', $database->environment->project_id)->where('public_id', $spec->id)->with(['targets', 'service', 'connection'])->first();
    }

    /**
     * The row this environment uses, with the new value; one that also
     * applies to other environments is split, they keep their password.
     */
    private function write(Project $project, ServiceInstance $database, VariableSpec $old, #[SensitiveParameter] string $password, ?User $user): Variable
    {
        return $this->variables->write($project, function () use ($project, $database, $old, $password, $user): Variable {
            $row = Variable::query()->where('project_id', $project->id)->where('public_id', $old->id)->with(['targets', 'service'])->lockForUpdate()->firstOrFail();
            // Copies of this environment still generate a password of their own.
            $generator = ['generated' => $row->generated, 'generator' => $row->generator];

            if ($row->targets->count() > 1) {
                VariableTarget::query()->where('variable_id', $row->id)->where('environment_id', $database->environment_id)->delete();
                $row = $this->variables->create($project, $row->service, $row->key, $password, $row->type, [VariableTargetRow::environment($database->environment_id)], $row->exposure_override, actor: $user);
            } else {
                $this->variables->updateValue($project, $row, $password, $user);
            }

            $row->forceFill($generator)->save();

            return $row;
        });
    }

    private function apply(Environment $environment, EnvironmentSpec $spec, ServiceInstance $database, VariableSpec $old, Variable $row, ?User $user): void
    {
        $id = $database->service->public_id;
        $services = $spec->services;
        $service = clone $services[$id];
        $variables = $service->variables;
        unset($variables[$old->id]);
        $variables[$row->public_id] = new VariableSpec(
            id: $row->public_id,
            key: $row->key,
            type: $row->type,
            version: $row->version,
            exposure: $row->exposure(),
            ciphertext: $row->value,
            layer: $old->layer,
            generated: $row->generated,
            references: $row->references,
        );
        $service->variables = $variables;
        $services[$id] = $service;

        EnvironmentRevisions::apply($environment, new EnvironmentSpec(
            environment: $spec->environment,
            services: $services,
            connections: $spec->connections,
            sharedVariables: $spec->sharedVariables,
            sharedServices: $spec->sharedServices,
        ), "Password of {$database->service->name} changed", $user?->id);
    }
}
