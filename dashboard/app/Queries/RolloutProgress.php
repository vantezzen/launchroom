<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Specs\ServiceSpec;
use App\Enums\DeploymentStepName;
use App\Enums\DeploymentStepStatus;
use App\Enums\ServiceKind;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Services\Deployments\RolloutStatus;
use App\Support\Deployments\EffectiveDeploy;
use Illuminate\Support\Collection;

/**
 * What a running rollout waits for right now ("Downloading image (412 MB of
 * 690 MB)"): the deployment page's step rows and the first deployment's card.
 */
final class RolloutProgress
{
    /**
     * The running Roll out and Health check steps' current sub-step (D68),
     * from the placements launchroomd reports on.
     *
     * @param  Collection<int, DeploymentStep>  $steps
     * @return array<string, string> step name => what it is doing
     */
    public static function of(Deployment $deployment, Collection $steps): array
    {
        $running = $steps->filter(static fn (DeploymentStep $step): bool => $step->status === DeploymentStepStatus::Running
            && in_array($step->name, [DeploymentStepName::Rollout, DeploymentStepName::Health], true));

        if ($running->isEmpty()) {
            return [];
        }

        // A static site (D149): the edges copy the build's files.
        if ($deployment->static_site !== null) {
            return [DeploymentStepName::Health->value => 'Copying the build’s files to the edge'];
        }

        $spec = $deployment->revision?->spec->service($deployment->serviceInstance->service->public_id);
        $effective = $spec instanceof ServiceSpec ? EffectiveDeploy::for($spec, $deployment) : null;
        $rollout = $steps->first(static fn (DeploymentStep $step): bool => $step->name === DeploymentStepName::Rollout);

        if (is_string($rollout?->meta['waitingForMemorySince'] ?? null)) {
            return [DeploymentStepName::Rollout->value => 'Waiting for the server to measure its free memory'];
        }

        /** @var array<int|string, int> $versions */
        $versions = (array) ($rollout?->meta['versions'] ?? []);
        $status = new RolloutStatus($deployment->placements()->get(), $versions, $effective?->port, $effective?->healthcheck, $deployment->image, $spec?->kind === ServiceKind::Database);
        $out = [];

        foreach ($running as $step) {
            $message = $step->name === DeploymentStepName::Rollout ? $status->rollout() : $status->health();

            if ($message !== null) {
                $out[$step->name->value] = $message;
            }
        }

        return $out;
    }
}
