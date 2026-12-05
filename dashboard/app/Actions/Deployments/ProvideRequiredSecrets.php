<?php

declare(strict_types=1);

namespace App\Actions\Deployments;

use App\Actions\Variables\CreateVariable;
use App\Actions\Variables\UpdateVariable;
use App\Data\Audit\AuditActor;
use App\Data\Variables\VariableInput;
use App\Data\Variables\VariableTargetData;
use App\Data\Variables\VariableUpdate;
use App\Enums\DeploymentFailureClass;
use App\Enums\DeploymentStepName;
use App\Enums\VariableType;
use App\Exceptions\DomainRuleViolation;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\Environment;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Models\Variable;
use App\Queries\CurrentEnvironmentSpec;
use App\Support\Changes\SpecDiff;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * "Save and deploy" on a deployment that stopped for required secrets
 * (D118, CheckRequiredSecrets): each value becomes a secret variable of the
 * service in this environment (a variable that has the key but no value
 * gets the value), and the environment deploys when these are its only
 * staged changes. With other changes already staged it only stages, so a
 * fix never ships someone else's work unreviewed. Only the names the
 * deployment asked for are accepted. Values are never logged or audited.
 *
 * Returns the new deployment of the service, or null when only staged.
 */
final readonly class ProvideRequiredSecrets
{
    public function __construct(
        private CreateVariable $create,
        private UpdateVariable $update,
        private DeployEnvironment $deploy,
        private CurrentEnvironmentSpec $currentSpec,
    ) {}

    /**
     * @param  array<string, string>  $values  name => value
     */
    public function handle(Deployment $deployment, #[SensitiveParameter] array $values, User $user, AuditActor $actor): ?Deployment
    {
        $asked = $this->asked($deployment);
        $values = array_filter($values, static fn (string $value): bool => trim($value) !== '');

        if ($values === [] || array_diff(array_keys($values), $asked) !== []) {
            throw DomainRuleViolation::on('values', 'Fill in the secrets this deployment asked for.');
        }

        return DB::transaction(function () use ($deployment, $values, $user, $actor): ?Deployment {
            $environment = Environment::query()->whereKey($deployment->environment_id)->with(['project', 'lastAppliedRevision'])->lockForUpdate()->firstOrFail();
            $instance = ServiceInstance::query()->current()->whereKey($deployment->service_instance_id)->with('service')->first();

            if (! $instance instanceof ServiceInstance) {
                throw DomainRuleViolation::on('values', 'This service is no longer part of the environment.');
            }

            $alreadyStaged = ! SpecDiff::between($environment->lastAppliedRevision?->spec, $this->currentSpec->get($environment))->isEmpty();

            foreach ($values as $name => $value) {
                $existing = Variable::query()
                    ->where('service_id', $instance->service_id)
                    ->where('key', $name)
                    ->whereHas('targets', static fn (Builder $query) => $query->where('environment_id', $environment->id))
                    ->first();

                if ($existing instanceof Variable) {
                    $this->update->handle($existing, VariableUpdate::from(['value' => $value, 'type' => VariableType::Secret, 'onlyEnvironment' => $environment->public_id]), $user, $actor);
                } else {
                    $this->create->handle($environment->project, $instance->service, new VariableInput($name, $value, VariableType::Secret, [VariableTargetData::environment($environment->public_id)]), $user, $actor);
                }
            }

            if ($alreadyStaged) {
                return null;
            }

            $names = array_keys($values);
            $result = $this->deploy->handle($environment, $user, $actor, 'Add '.implode(' and ', $names));

            foreach ($result->deployments as $created) {
                if ($created->service_instance_id === $instance->id) {
                    return $created;
                }
            }

            return null;
        });
    }

    /**
     * The names the deployment stopped for (the Build step's `missingSecrets`).
     *
     * @return list<string>
     */
    private function asked(Deployment $deployment): array
    {
        if ($deployment->failure_class !== DeploymentFailureClass::ConfigError) {
            return [];
        }

        $step = DeploymentStep::query()->where('deployment_id', $deployment->id)->where('name', DeploymentStepName::Build->value)->first();
        $missing = $step?->meta['missingSecrets'] ?? [];

        return is_array($missing)
            ? array_values(array_filter(array_map(static fn (mixed $secret): mixed => is_array($secret) ? ($secret['name'] ?? null) : null, $missing), is_string(...)))
            : [];
    }
}
