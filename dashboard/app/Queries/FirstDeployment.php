<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Deployments\DeploymentDetailData;
use App\Data\LiveMoment\FirstDeploymentData;
use App\Data\LiveMoment\FirstDeploymentServiceData;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentStepName;
use App\Enums\DeploymentStepStatus;
use App\Enums\EnvironmentKind;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\Environment;
use App\Models\ServiceInstance;
use App\Queries\Canvas\FirstDeployProgress;
use App\Support\Canvas\ServiceGlyph;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The first deployment of a new project, a template or an import while it
 * runs or after it failed (D185, docs/08 §3.1): what the canvas card shows
 * until "Site is live" (LiveMoment, the same rule for what counts as first)
 * takes over. Services that deploy together are one card: it leads with the
 * failed one, else with the first app that isn't live yet; databases only
 * lead when they failed. Never in preview environments.
 */
final readonly class FirstDeployment
{
    /** How long a failed first deployment stays on the canvas. */
    public const int FAILED_HOURS = 24;

    /** The end of the log the failure card quotes from. */
    private const int FAILURE_LINES = 200;

    public function __construct(
        private LiveMoment $moments,
        private FirstDeployProgress $progress,
        private DeploymentDetailView $details,
        private DeploymentLogs $logs,
    ) {}

    public function for(Environment $environment): ?FirstDeploymentData
    {
        $deployments = $this->deployments($environment);
        $lead = $this->lead($deployments);

        if (! $lead instanceof Deployment) {
            return null;
        }

        $instance = $lead->serviceInstance;
        $failed = $lead->status === DeploymentStatus::Failed;
        $lead->loadMissing(['steps', 'revision', 'environment.project']);
        $detail = $failed && Gate::allows('view', $lead) ? $this->details->get($lead) : null;

        return new FirstDeploymentData(
            state: $failed ? 'failed' : 'deploying',
            projectId: $environment->project->public_id,
            environmentId: $environment->public_id,
            serviceId: $instance->service->public_id,
            serviceName: $instance->service->name,
            deploymentId: $lead->public_id,
            steps: FirstDeployProgress::steps($lead, $instance->service->kind),
            startedAt: $lead->started_at ?? $lead->queued_at,
            finishedAt: $lead->finished_at,
            lastLine: $failed ? null : $this->line($lead),
            host: LiveMoment::address($instance, reachable: true),
            services: $this->others($deployments, $lead),
            canCancel: ! $failed && array_any($deployments, static fn (Deployment $deployment): bool => Gate::allows('cancel', $deployment)),
            failure: $detail,
            failureLogs: $detail instanceof DeploymentDetailData ? $this->logs->tail($lead, self::FAILURE_LINES) : null,
        );
    }

    /**
     * Whether the canvas card shows this deployment, so its toasts stay
     * quiet there.
     */
    public function covers(Deployment $deployment): bool
    {
        $deployment->loadMissing('environment');
        $deployments = $this->deployments($deployment->environment);

        return $this->lead($deployments) instanceof Deployment
            && array_any($deployments, static fn (Deployment $other): bool => $other->id === $deployment->id);
    }

    /**
     * The deployments of the card: each service's newest one while it never
     * went live, and the first go-lives since the oldest of them started.
     *
     * @return list<Deployment>
     */
    public function deployments(Environment $environment): array
    {
        if ($environment->kind === EnvironmentKind::Preview) {
            return [];
        }

        $instances = ServiceInstance::query()
            ->where('environment_id', $environment->id)
            ->whereNull('removed_at')
            ->whereNull('stopped_at')
            ->whereDoesntHave('deployments', static fn (Builder $live) => $live->whereNotNull('went_live_at'))
            ->with(['service', 'activeDeployment'])
            ->get();
        $pending = [];
        $since = null;

        foreach (ServiceStatusIndex::latestDeployments($instances) as $instanceId => $deployment) {
            $instance = $instances->firstWhere('id', $instanceId);

            if (! $instance instanceof ServiceInstance || ! $this->isOpen($deployment)) {
                continue;
            }

            if ($this->moments->reason($instance) === null) {
                continue;
            }

            // A retry belongs to the deployment it repeats.
            $first = Deployment::query()->where('service_instance_id', $instance->id)->orderBy('id')->firstOrFail()->queued_at;
            $deployment->setRelation('serviceInstance', $instance);
            $pending[] = $deployment;
            $since = $since === null || $first->lessThan($since) ? $first : $since;
        }

        if ($since === null) {
            return [];
        }

        $live = Deployment::query()
            ->where('environment_id', $environment->id)
            ->where('status', DeploymentStatus::Active->value)
            ->where('went_live_at', '>=', $since)
            ->whereHas('serviceInstance', static fn (Builder $instance) => $instance->whereNull('removed_at'))
            ->whereNotExists(static fn (Builder $earlier) => $earlier
                ->selectRaw('1')
                ->from('deployments as earlier')
                ->whereColumn('earlier.service_instance_id', 'deployments.service_instance_id')
                ->whereColumn('earlier.id', '<', 'deployments.id')
                ->whereNotNull('earlier.went_live_at'))
            ->with(['serviceInstance.service', 'serviceInstance.activeDeployment'])
            ->get()
            ->all();

        $all = [...$pending, ...$live];
        usort($all, static fn (Deployment $a, Deployment $b): int => $a->service_instance_id <=> $b->service_instance_id);

        return $all;
    }

    private function isOpen(Deployment $deployment): bool
    {
        return match (true) {
            // Staged and waiting for Promote: nothing is deploying.
            $deployment->status === DeploymentStatus::Ready => false,
            $deployment->status->isUnfinished() => true,
            $deployment->status === DeploymentStatus::Failed => $deployment->live_moment_dismissed_at === null
                && $deployment->finished_at !== null
                && $deployment->finished_at->greaterThan(now()->subHours(self::FAILED_HOURS)),
            default => false,
        };
    }

    /**
     * @param  list<Deployment>  $deployments
     */
    private function lead(array $deployments): ?Deployment
    {
        $managed = static fn (Deployment $deployment): bool => $deployment->serviceInstance->service->kind->isManaged();
        $failed = static fn (Deployment $deployment): bool => $deployment->status === DeploymentStatus::Failed;

        // Only databases: nothing to visit is coming.
        if (array_all($deployments, $managed)) {
            return null;
        }

        // A database that failed is usually why the app failed too.
        return array_find($deployments, static fn (Deployment $deployment): bool => $failed($deployment) && $managed($deployment))
            ?? array_find($deployments, $failed)
            ?? array_find($deployments, static fn (Deployment $deployment): bool => $deployment->status->isUnfinished() && ! $managed($deployment) && $deployment->serviceInstance->service->kind->isWeb())
            ?? array_find($deployments, static fn (Deployment $deployment): bool => $deployment->status->isUnfinished() && ! $managed($deployment));
    }

    /**
     * The other apps, and databases until they run.
     *
     * @param  list<Deployment>  $deployments
     * @return list<FirstDeploymentServiceData>
     */
    private function others(array $deployments, Deployment $lead): array
    {
        $services = [];

        foreach (new Collection($deployments)->loadMissing('steps') as $deployment) {
            $service = $deployment->serviceInstance->service;
            $live = $deployment->status === DeploymentStatus::Active;

            if ($deployment->id === $lead->id || ($live && $service->kind->isManaged())) {
                continue;
            }

            $running = $deployment->steps->first(static fn (DeploymentStep $step): bool => $step->status === DeploymentStepStatus::Running);
            $services[] = new FirstDeploymentServiceData(
                id: $service->public_id,
                name: $service->name,
                logo: ServiceGlyph::forInstance($deployment->serviceInstance, $deployment),
                deploymentId: $deployment->public_id,
                state: match (true) {
                    $live => 'live',
                    $deployment->status === DeploymentStatus::Failed => 'failed',
                    default => 'deploying',
                },
                step: $running instanceof DeploymentStep ? (FirstDeployProgress::STEPS[$running->name->value] ?? null) : null,
            );
        }

        return $services;
    }

    private function line(Deployment $lead): ?string
    {
        $running = $lead->steps->first(static fn (DeploymentStep $step): bool => $step->status === DeploymentStepStatus::Running
            && in_array($step->name, [DeploymentStepName::Rollout, DeploymentStepName::Health], true));

        if ($running instanceof DeploymentStep) {
            $waitingFor = $running->meta['waitingFor'] ?? null;

            return is_string($waitingFor)
                ? "Waiting for {$waitingFor} to start"
                : (RolloutProgress::of($lead, $lead->steps)[$running->name->value] ?? null);
        }

        return $this->progress->lastLine($lead);
    }
}
