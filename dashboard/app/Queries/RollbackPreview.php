<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Deployments\RollbackPreviewData;
use App\Data\Specs\ChangeItem;
use App\Data\Specs\EnvironmentSpec;
use App\Data\Specs\ServiceSpec;
use App\Data\Specs\VariableSpec;
use App\Enums\VariableType;
use App\Models\Deployment;
use App\Models\ServiceInstance;
use App\Services\Databases\PasswordEnv;
use App\Services\Deployments\DeploymentSnapshots;
use App\Support\Changes\ServiceChanges;

/**
 * What a rollback changes for the service (D118, the rollback dialog): the
 * items between the configuration that serves now and the target's, worded
 * like staged changes ("variable GREETING removed"). Values never leave
 * the server, as in every diff (ChangeItem).
 */
final readonly class RollbackPreview
{
    public function __construct(
        private DeploymentSnapshots $snapshots,
        private PasswordEnv $databasePasswords,
    ) {}

    public function for(Deployment $target): RollbackPreviewData
    {
        $target->loadMissing(['revision', 'environment.project', 'serviceInstance.service', 'serviceInstance.activeDeployment.revision']);
        $live = $target->serviceInstance->activeDeployment;
        $current = $live?->revision;
        $before = $target->revision;
        $service = $target->serviceInstance->service->public_id;

        return new RollbackPreviewData(
            items: $current === null || $before === null || $current->id === $before->id ? [] : $this->items($target->serviceInstance, $current->spec, $before->spec),
            secrets: $live === null || $before === null ? [] : $this->secrets($target, $live, $before->spec, $service),
            pausesAutoDeploy: $target->environment->rollbackPausesAutoDeploy(),
        );
    }

    /**
     * A database's changed password (D180) isn't one: the rollback starts
     * with the current one.
     *
     * @return list<ChangeItem>
     */
    private function items(ServiceInstance $instance, EnvironmentSpec $current, EnvironmentSpec $before): array
    {
        return array_values(array_filter(
            ServiceChanges::between($current, $before, $instance->service->public_id),
            fn (ChangeItem $item): bool => ! $this->databasePasswords->isChange($instance, $item, $current, $before),
        ));
    }

    /**
     * Secrets the target ran with another value than the live version. The
     * environments themselves are compared, so a password that only reaches
     * the service through a reference or a connection counts too. Database
     * passwords changed since are the current ones, as in the rollback.
     *
     * @return list<string>
     */
    private function secrets(Deployment $target, Deployment $live, EnvironmentSpec $spec, string $service): array
    {
        $serviceSpec = $spec->service($service);

        if ($target->env_snapshot === null || $live->env_snapshot === null || ! $serviceSpec instanceof ServiceSpec) {
            return [];
        }

        $project = $target->environment->project;
        $before = $this->snapshots->carried($project, $target);
        $now = $this->snapshots->carried($project, $live);
        $secret = [];

        foreach ($spec->variablesInPrecedence($serviceSpec) as $variable) {
            $secret[$variable->key] = $variable->type === VariableType::Secret || $variable->generated || $this->holdsPassword($variable);
        }

        $keys = array_keys(array_filter($secret, static fn (bool $isSecret, string $key): bool => $isSecret && isset($before[$key], $now[$key]) && $before[$key] !== $now[$key], ARRAY_FILTER_USE_BOTH));
        sort($keys);

        return $keys;
    }

    /** What a connection injects (DATABASE_URL) carries the other service's password. */
    private function holdsPassword(VariableSpec $variable): bool
    {
        return $variable->connectionId !== null;
    }
}
