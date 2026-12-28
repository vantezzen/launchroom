<?php

declare(strict_types=1);

namespace App\Actions\LiveMoment;

use App\Actions\Deployments\RedeployService;
use App\Data\Audit\AuditActor;
use App\Enums\DeploymentStatus;
use App\Exceptions\DomainRuleViolation;
use App\Models\Environment;
use App\Models\User;
use App\Queries\FirstDeployment;

/**
 * "Deploy again" on a failed first deployment (D185): every service of the
 * card that failed, so an app that failed with its database starts with it.
 */
final readonly class RetryFirstDeployment
{
    public function __construct(
        private FirstDeployment $first,
        private RedeployService $redeploy,
    ) {}

    /**
     * How many deployments started.
     *
     * @throws DomainRuleViolation
     */
    public function handle(Environment $environment, User $user, AuditActor $actor): int
    {
        $started = 0;

        foreach ($this->first->deployments($environment) as $deployment) {
            if ($deployment->status === DeploymentStatus::Failed) {
                $this->redeploy->handle($deployment->serviceInstance, $deployment, $user, $actor);
                $started++;
            }
        }

        return $started;
    }
}
