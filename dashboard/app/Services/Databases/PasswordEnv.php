<?php

declare(strict_types=1);

namespace App\Services\Databases;

use App\Data\Services\DatabaseSource;
use App\Data\Specs\ChangeItem;
use App\Data\Specs\EnvironmentSpec;
use App\Data\Specs\ServiceSpec;
use App\Data\Specs\VariableSpec;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Exceptions\UnresolvedReferences;
use App\Models\Databases\DatabasePasswordRun;
use App\Models\Deployment;
use App\Models\Project;
use App\Models\ServiceInstance;
use App\Services\Crypto\ProjectKeyring;
use App\Services\Variables\SpecVariableResolver;
use App\Support\Variables\VariableReferences;
use App\Support\Variables\VariableResolver;
use Illuminate\Contracts\Database\Query\Builder;
use SensitiveParameter;

/**
 * Which values of a service's environment carry a database's password
 * (D180), also inside connection URLs and through several references, and
 * what they are with another one. Works on the revision a deployment runs,
 * so an earlier deployment run again gets the password that works now.
 */
final readonly class PasswordEnv
{
    public function __construct(
        private ProjectKeyring $keyring,
        private SpecVariableResolver $resolver,
        private DatabaseEngines $engines,
        private PasswordVault $vault,
    ) {}

    /** The variable that holds the password of $database, if its engine has one launchroom changes. */
    public function key(ServiceInstance $database): ?string
    {
        $source = $database->databaseSource();

        return $source instanceof DatabaseSource ? $this->engines->for($source->engine)->passwordChange()?->key : null;
    }

    /**
     * Whether $key holds the password of $database and launchroom changed it:
     * an earlier revision may name one the database no longer accepts, so
     * reverting and undoing leave it alone.
     */
    public function isChanged(ServiceInstance $database, string $key): bool
    {
        return $key === $this->key($database)
            && DatabasePasswordRun::query()->where('service_instance_id', $database->id)->whereNotNull('switched_at')->exists();
    }

    /** Whether $item, a difference between two of $specs, is the changed password of $database ({@see isChanged()}). */
    public function isChange(ServiceInstance $database, ChangeItem $item, EnvironmentSpec ...$specs): bool
    {
        $prefix = "services.{$database->service->public_id}.variables.";

        if (! str_starts_with($item->path, $prefix)) {
            return false;
        }

        $id = substr($item->path, strlen($prefix));

        return array_any($specs, fn (EnvironmentSpec $spec): bool => $this->isChanged($database, $spec->service($database->service->public_id)->variables[$id]->key ?? ''));
    }

    /**
     * The variables of $consumerId that carry the password of the database
     * $databaseId, with $password in it.
     *
     * @return array<string, string>
     */
    public function values(Project $project, EnvironmentSpec $spec, string $consumerId, string $databaseId, string $key, #[SensitiveParameter] string $password): array
    {
        $consumer = $spec->service($consumerId);
        $database = $spec->service($databaseId);

        if (! $consumer instanceof ServiceSpec || ! $database instanceof ServiceSpec) {
            return [];
        }

        $scopes = array_map(
            static fn (array $values): array => array_map(static fn (array $entry): string => $entry['value'], $values),
            $this->resolver->annotatedScopes($project, $spec),
        );

        if (! isset($scopes[$database->slug][$key])) {
            return [];
        }

        // A stand-in no other value contains: also a password like "app" is found exactly.
        $standIn = 'pw'.bin2hex(random_bytes(16));
        $scopes[$database->slug][$key] = $standIn;

        try {
            $env = new VariableResolver($scopes)->resolve($consumer->slug)->all();
        } catch (UnresolvedReferences) {
            return [];
        }

        return array_map(
            static fn (string $value): string => str_replace($standIn, $password, $value),
            array_filter($env, static fn (string $value): bool => str_contains($value, $standIn)),
        );
    }

    /** The password the environment's applied revision has for $database. */
    public function applied(ServiceInstance $database): ?string
    {
        $variable = $this->variable($database);

        if (! $variable instanceof VariableSpec || $variable->withheld) {
            return null;
        }

        $value = $this->keyring->decryptVariable($database->environment->project, $variable->id, $variable->version, $variable->ciphertext);

        return VariableReferences::hasExpressions($value) ? null : $value;
    }

    /** The applied variable that holds the password of $database. */
    public function variable(ServiceInstance $database): ?VariableSpec
    {
        $key = $this->key($database);
        $database->loadMissing(['environment.project', 'environment.lastAppliedRevision', 'service']);
        $spec = $database->environment->lastAppliedRevision?->spec;
        $service = $spec?->service($database->service->public_id);

        if ($key === null || ! $spec instanceof EnvironmentSpec || ! $service instanceof ServiceSpec) {
            return null;
        }

        $winner = null;

        foreach ($spec->variablesInPrecedence($service) as $variable) {
            if ($variable->key === $key) {
                $winner = $variable;
            }
        }

        return $winner;
    }

    /**
     * $env of $source with passwords that were changed since replaced by the
     * current ones: a rollback, a start after a stop and a restart must not
     * bring one back that no longer works.
     *
     * @param  array<string, string>  $env
     * @return array<string, string>
     */
    public function current(Project $project, Deployment $source, #[SensitiveParameter] array $env): array
    {
        $source->loadMissing(['revision', 'serviceInstance.service']);
        $spec = $source->revision?->spec;

        if (! $spec instanceof EnvironmentSpec) {
            return $env;
        }

        $environments = $project->environments()->whereIn('public_id', array_values($spec->sharedServices))->pluck('id')->push($source->environment_id);
        $runs = DatabasePasswordRun::query()
            ->whereNotNull('passwords')
            ->whereNotNull('switched_at')
            ->whereHas('serviceInstance', static fn (Builder $query) => $query->whereIn('environment_id', $environments))
            ->with(['serviceInstance.service', 'serviceInstance.environment.lastAppliedRevision', 'serviceInstance.environment.project'])
            ->latest('id')
            ->get();

        foreach ($runs as $run) {
            $database = $run->serviceInstance;
            $key = $this->key($database);
            $applied = $this->applied($database);
            $retired = $this->vault->retired($run);

            if ($key === null || $applied === null || $retired === null || $applied === $retired) {
                continue;
            }

            $ids = [$source->serviceInstance->service->public_id, $database->service->public_id];
            $now = $this->values($project, $spec, ...$ids, key: $key, password: $applied);

            foreach ($this->values($project, $spec, ...$ids, key: $key, password: $retired) as $name => $value) {
                if (($env[$name] ?? null) === $value) {
                    $env[$name] = $now[$name];
                }
            }
        }

        return $env;
    }
}
