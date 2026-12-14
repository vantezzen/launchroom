<?php

declare(strict_types=1);

namespace App\Actions\Deployments;

use App\Data\Audit\AuditActor;
use App\Data\Services\GitSource;
use App\Data\Services\ImageSource;
use App\Enums\DeploymentTrigger;
use App\Enums\ServiceKind;
use App\Exceptions\DomainRuleViolation;
use App\Models\Deployment;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Queries\StagedForService;
use Illuminate\Database\Eloquent\Builder;

/**
 * The service panel's Deploy (D68): a new version of the running
 * configuration. A service built from a repository builds and deploys the
 * latest commit of the branch it tracks ({@see DeployRef}); an image
 * service resolves its tag again and runs what it points to now
 * ({@see RedeployService}: a tag isn't pinned in the configuration).
 *
 * With staged changes for the service, Deploy is the environment's "Deploy
 * changes" instead (they go out with the new version), so this refuses and
 * the panel shows that flow. Stopped services start first; databases,
 * workers and crons have no version of their own to deploy (Restart),
 * except before anything of them runs: then Deploy tries the last
 * deployed configuration again ({@see RedeployService}), the retry of a
 * failed first deploy.
 */
final readonly class DeployLatest
{
    public function __construct(
        private DeployRef $deployRef,
        private RedeployService $redeploy,
        private AttemptRedeploy $attempt,
        private StagedForService $staged,
    ) {}

    public function handle(ServiceInstance $instance, User $user, AuditActor $actor): Deployment
    {
        $instance->loadMissing('service');
        $service = $instance->service;

        if ($instance->stopped_at !== null) {
            throw DomainRuleViolation::on('service', 'This service is stopped. Start it first.');
        }

        $versioned = $service->kind->deploysNewVersions();

        if (! $versioned && $instance->active_deployment_id !== null) {
            throw DomainRuleViolation::on('service', 'Only apps and image services deploy a new version. Restart this one instead.');
        }

        if ($this->staged->has($instance)) {
            throw DomainRuleViolation::conflict('This service has staged changes. Apply them with Review & apply, so they go out with the new version.');
        }

        if (! $versioned) {
            return $this->redeploy->handle($instance, null, $user, $actor);
        }

        return match (true) {
            $service->source instanceof GitSource => $this->deployRef->handle($instance, null, null, $user, $actor, DeploymentTrigger::Manual),
            $service->source instanceof ImageSource => $this->image($instance, $user, $actor),
            default => throw DomainRuleViolation::on('service', 'This service has no source to deploy.'),
        };
    }

    /**
     * Resolves the tag again; its running crons follow onto what it points
     * to now (D152: they run the image its deployment pins). A cron that
     * can't be redeployed keeps its image.
     */
    private function image(ServiceInstance $instance, User $user, AuditActor $actor): Deployment
    {
        $deployment = $this->redeploy->handle($instance, null, $user, $actor);

        $crons = ServiceInstance::query()
            ->current()
            ->where('environment_id', $instance->environment_id)
            ->whereNull('stopped_at')
            ->whereNotNull('active_deployment_id')
            ->whereHas('service', static fn (Builder $query): Builder => $query->where('parent_service_id', $instance->service_id)->where('kind', ServiceKind::Cron->value))
            ->get();

        foreach ($crons as $cron) {
            $this->attempt->handle($cron, null, $user, $actor);
        }

        return $deployment;
    }
}
