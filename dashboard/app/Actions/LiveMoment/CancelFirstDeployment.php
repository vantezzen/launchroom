<?php

declare(strict_types=1);

namespace App\Actions\LiveMoment;

use App\Actions\Deployments\CancelDeployment;
use App\Data\Audit\AuditActor;
use App\Exceptions\DomainRuleViolation;
use App\Models\Environment;
use App\Queries\FirstDeployment;

/**
 * "Cancel" on the first deployment's card (D185): everything on the card
 * that can still be cancelled. Services already starting run to the end.
 */
final readonly class CancelFirstDeployment
{
    public function __construct(
        private FirstDeployment $first,
        private CancelDeployment $cancel,
    ) {}

    /** How many deployments it cancelled. */
    public function handle(Environment $environment, AuditActor $actor): int
    {
        $cancelled = 0;

        foreach ($this->first->deployments($environment) as $deployment) {
            if (! $deployment->status->isCancellable()) {
                continue;
            }

            try {
                $this->cancel->handle($deployment, $actor);
                $cancelled++;
            } catch (DomainRuleViolation) {
                // It started in the meantime.
            }
        }

        return $cancelled;
    }
}
