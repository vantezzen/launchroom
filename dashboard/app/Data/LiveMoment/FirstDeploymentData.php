<?php

declare(strict_types=1);

namespace App\Data\LiveMoment;

use App\Data\Deployments\DeploymentDetailData;
use App\Data\Deployments\LogPageData;
use App\Data\Instance\FirstAppStepData;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;

/**
 * "First deployment" on the canvas (D185, docs/08 §3.1): the steps of the
 * service it waits for with their times and the newest line, or why it
 * failed. "Site is live" (LiveMomentData) takes its place.
 */
final class FirstDeploymentData extends Data
{
    /**
     * @param  list<FirstAppStepData>  $steps
     * @param  list<FirstDeploymentServiceData>  $services  the other services that deploy with it
     */
    public function __construct(
        #[LiteralTypeScriptType("'deploying' | 'failed'")]
        public string $state,
        public string $projectId,
        public string $environmentId,
        /** The service the card is about. */
        public string $serviceId,
        public string $serviceName,
        public string $deploymentId,
        public array $steps,
        public ?CarbonInterface $startedAt,
        public ?CarbonInterface $finishedAt,
        /** The newest log line, or what the rollout waits for. */
        public ?string $lastLine,
        /** Its address once it is live; null: private, or a domain without a DNS record yet. */
        public ?string $host,
        public array $services = [],
        /** Something in it can still be cancelled, and the viewer may. */
        public bool $canCancel = false,
        /** Failed: the deployment as its own page shows it, for the failure card. */
        public ?DeploymentDetailData $failure = null,
        /** Failed: the end of its log. */
        public ?LogPageData $failureLogs = null,
    ) {}
}
