<?php

declare(strict_types=1);

namespace App\Actions\Deployments;

use App\Actions\Mesh\AllocateMeshPorts;
use App\Actions\Registry\MirrorPrivateImage;
use App\Actions\Servers\RenderNodeState;
use App\Actions\Transfers\EndDatabasePreparation;
use App\Actions\Variables\GenerateDeclaredSecrets;
use App\Contracts\ImageDigestResolver;
use App\Data\Audit\AuditActor;
use App\Data\Deployments\StepOutcome;
use App\Data\Holds\Hold;
use App\Data\Protocol\V1\ImageFacts;
use App\Data\Protocol\V1\RequiredSecret;
use App\Data\Protocol\V1\StaticSiteStatus;
use App\Data\Registry\PrivateImageResult;
use App\Data\Services\ImageSource;
use App\Data\Specs\ServiceSpec;
use App\Enums\DeploymentFailureClass;
use App\Enums\DeploymentPurpose;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentStepName;
use App\Enums\DeploymentStepStatus;
use App\Enums\DeploymentTrigger;
use App\Enums\ServiceKind;
use App\Enums\ShortGapPolicy;
use App\Enums\StaticSites\StaticSiteFailure;
use App\Enums\StaticSites\StaticSiteState;
use App\Enums\WorkloadFailureCode;
use App\Enums\WorkloadPhase;
use App\Enums\WorkloadRole;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DesiredStateInvalid;
use App\Exceptions\DomainRuleViolation;
use App\Exceptions\ImageResolutionFailed;
use App\Jobs\AdvanceDeploymentJob;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\Placement;
use App\Models\Registry\RegistryCredential;
use App\Models\Registry\RegistryImageCopy;
use App\Models\Server;
use App\Queries\MissingRequiredSecrets;
use App\Queries\StartOrder;
use App\Scheduling\MemoryShortfall;
use App\Scheduling\PlacementFailed;
use App\Scheduling\PlacementPlan;
use App\Services\AppUpdates\ImageRegistry;
use App\Services\Builds\BuildOrchestrator;
use App\Services\Deployments\Placer;
use App\Services\Deployments\ReleaseRunner;
use App\Services\Deployments\RequestCronPlacements;
use App\Services\Deployments\RetiredWorkloads;
use App\Services\Deployments\RolloutStatus;
use App\Services\Deployments\StaticRuntime;
use App\Services\Holds\Holds;
use App\Services\Ingress\EdgeServers;
use App\Services\NodeStates\EdgeAssets;
use App\Services\NodeStates\MeshReadiness;
use App\Services\Registry\UpstreamAuth;
use App\Support\Deployments\DetectedPort;
use App\Support\Deployments\EffectiveDeploy;
use App\Support\Deployments\PrefetchedInputs;
use App\Support\Deployments\ProbationScope;
use App\Support\Images\ImageReference;
use App\Support\Images\RegistryLayout;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The event-driven deployment orchestrator (docs/04 §6, docs/02 §3). Daemon
 * reports, task completions and the periodic sweep call it; it row-locks the
 * deployment, checks the current step against reality and moves forward as
 * far as it can. Idempotent: calling it again without new facts changes nothing.
 *
 *     queued → [building] → [releasing] → rolling_out → health_checking → [ready] → routing → active
 *
 * - queued: waits while another deployment of the instance is in flight;
 *   resolves the image (tags → digest) or starts the build.
 * - rolling_out: services with data (databases, and any service with a
 *   volume unless it allows two copies, ServiceInstance::stopsBeforeStart)
 *   first stop the previous workload and wait until the daemon reports it
 *   stopped (never two copies on one data dir); then the scheduler places
 *   the new workloads next to the old ones and the affected NodeStates are
 *   rendered.
 * - Rolling update (docs/04 §8, stateless services with more than one
 *   replica replacing serving ones, not staged): max-surge 1 /
 *   max-unavailable 0 across the replica set. One new replica at a time is
 *   placed (possibly on another server than the old ones: the scheduler
 *   decides, anti-affinity against the new replicas already placed); once
 *   every new replica so far is healthy, it receives traffic next to the old
 *   ones (NodeStateContent routes healthy replicas of a health-checking
 *   deployment), one old replica drains, and the next new one is placed.
 *   When the whole new set is healthy, routing switches as usual and the
 *   remaining old replicas drain. A failure removes the new replicas and puts
 *   the drained old ones back to serving. Rollout step meta: `rolling`,
 *   `drained` (workload ids); health step meta: `slotStartedAt` (the health
 *   deadline applies per replica) and `pullSeenAt` (the last time a placement
 *   was pulling; the deadline counts from then).
 * - health_checking: driven by daemon reports stored on placements. A staged
 *   deployment (`hold_traffic`, docs/06 §6.5) stops in `ready` once healthy:
 *   built and started, not routed, until PromoteStagedDeployment.
 * - routing: the instance's active deployment switches (routes point at the
 *   new workloads), old workloads drain until `drainUntil`; active once every
 *   edge server applied the new NodeState (or after a timeout).
 * - failure: new workloads are removed, the old version keeps serving (a
 *   predecessor stopped for this rollout is started again).
 * - port adoption (OD14): a new version that listens on exactly one other
 *   port while the service has none set fails, and AdoptDetectedPort sets
 *   that port and deploys again.
 * - probation (OD1): a production deployment of a new version is watched
 *   after it went live; CheckProbation rolls it back once if it crashes.
 * - holds (docs/14 §12.5, Holds): while an import or restore
 *   holds the instance, a queued deployment waits, and one that has started
 *   (building up to health checking) is cancelled with the reason and
 *   cleaned up like a failure. Ready and routing deployments are left alone.
 * - checks (D111, docs/06 §2.5): a push deployment waiting for its commit's
 *   CI checks stays queued until EvaluateDeploymentChecks settles the gate.
 * - static sites (D149, StaticRuntime): a static build the edges can serve
 *   gets no placements (nothing reserved, no memory admission, no short
 *   gap). rolling_out records the site and renders every edge, so they
 *   copy the files; health_checking waits until every online edge that
 *   applied that state reports the site ready (a failed copy fails the
 *   deployment, `static_timeout_seconds` bounds the wait); routing then
 *   switches as usual and drains the previous containers.
 *
 * Slow lookups (tag → digest through the registry, branch → head commit
 * through GitHub) run BEFORE the row lock (prefetch()); under the lock the
 * deployment is re-checked and the results are used only if still needed.
 * So no HTTP call holds the deployment's lock or a transaction open.
 */
final readonly class AdvanceDeployment
{
    /**
     * A placement reported `pulling` this recently is still pulling: the
     * health deadline counts from the last moment one was (docs/04 §11
     * "Pulls"; launchroomd bounds pulls itself with idle and overall timeouts).
     */
    private const int PULL_FRESH_SECONDS = 180;

    /** A download without new bytes for this long is stuck (D68). */
    private const int PULL_STALL_SECONDS = 120;

    /** How long a deployment waits for services that started moments ago to be measured (a report comes at least every minute). */
    private const int MEASUREMENT_WAIT_SECONDS = 300;

    /**
     * Typed start failures (launchroomd, WorkloadFailureCode) that won't go
     * away by waiting: the rollout fails at once. `network` and
     * `rate_limited` keep waiting (the pull retries), `no_space` and
     * `mount_failed` too (cleanup or the next pass may fix them).
     */
    private const array FATAL_START_FAILURES = [
        WorkloadFailureCode::CommandNotFound,
        WorkloadFailureCode::NotExecutable,
        WorkloadFailureCode::WrongPlatform,
        WorkloadFailureCode::InvalidUser,
        WorkloadFailureCode::ImageNotFound,
        WorkloadFailureCode::Unauthorized,
    ];

    /** Docker's pause between restarts doubles; after a few it is well below this. */
    private const int RESTART_AFTER_WAIT_SECONDS = 60;

    public function __construct(
        private StartOrder $startOrder,
        private BuildOrchestrator $builds,
        private ReleaseRunner $releases,
        private ImageDigestResolver $digests,
        private Placer $placer,
        private RenderNodeState $renderNodeState,
        private MeshReadiness $meshReadiness,
        private EndDatabasePreparation $endPreparation,
        private AllocateMeshPorts $meshPorts,
        private GenerateDeclaredSecrets $generatedSecrets,
        private MissingRequiredSecrets $requiredSecrets,
        private CheckProbation $probation,
        private AdoptDetectedPort $adoptPort,
        private MirrorPrivateImage $privateImages,
        private ImageRegistry $registry,
        private RequestCronPlacements $requestCrons,
        private StaticRuntime $staticRuntime,
        private EdgeAssets $edgeAssets,
        private AttemptRedeploy $redeploy,
    ) {}

    public function handle(int $deploymentId): void
    {
        try {
            $this->advance($deploymentId);
            Cache::forget($this->errorKey($deploymentId));
        } catch (Throwable $e) {
            // Never hang silently (D68): an error that keeps coming back
            // (say, a build summary the rollout can't use) fails the
            // deployment with its reason instead of leaving it "Rolling out"
            // while every retry and sweep throws. A one-off error (a
            // deadlock, a lost connection) is retried as before.
            $errors = (int) Cache::increment($this->errorKey($deploymentId));
            Cache::put($this->errorKey($deploymentId), $errors, now()->addMinutes(30));

            if ($errors < self::MAX_ERRORS) {
                throw $e;
            }

            Log::error('A deployment failed on a repeated error while advancing.', ['deployment' => $deploymentId, 'exception' => $e]);
            $this->failOnError($deploymentId, $e);
        }
    }

    private function advance(int $deploymentId): void
    {
        $prefetched = $this->prefetch($deploymentId);

        $teamId = null;
        $portMismatch = false;
        $next = DB::transaction(function () use ($deploymentId, $prefetched, &$teamId, &$portMismatch): ?array {
            $deployment = Deployment::query()
                ->whereKey($deploymentId)
                ->with(['serviceInstance.service', 'environment.project', 'revision'])
                ->lockForUpdate()
                ->first();

            if ($deployment === null || $deployment->status->isFinished()) {
                return null;
            }

            $teamId = $deployment->team_id;

            // Several steps can complete in one call (e.g. queued → rolling_out).
            for ($i = 0; $i < 8 && $this->step($deployment, $prefetched); $i++);

            /** @var Deployment $deployment status changed by step() */
            $portMismatch = $deployment->status === DeploymentStatus::Failed && $deployment->failure_class === DeploymentFailureClass::PortMismatch;

            if (! $deployment->status->isFinished()) {
                return null;
            }

            // A first start may wait for this one (StartOrder).
            $waiting = $this->startOrder->dependents($deployment);
            $next = Deployment::nextQueuedId($deployment->service_instance_id);

            return $next === null && $waiting === [] ? null : [$next, ...$waiting];
        });

        // A finished deployment: a live one in probation is watched (reports
        // and the sweep call this), a failed one may adopt its app's port.
        if ($teamId === null) {
            $this->probation->handle($deploymentId);
        }

        if ($portMismatch) {
            $this->adoptPort->handle($deploymentId);
        }

        // Placements it created may need mesh ports; allocated after commit,
        // outside the deployment's transaction (the allocation lock is global).
        if ($teamId !== null) {
            NodeStateInvalidated::servers($this->meshPorts->handle([$teamId]));
        }

        foreach (array_filter($next ?? [], is_int(...)) as $id) {
            dispatch(new AdvanceDeploymentJob($id));
        }
    }

    /** Consecutive errors after which a deployment fails instead of being retried. */
    private const int MAX_ERRORS = 3;

    private function errorKey(int $deploymentId): string
    {
        return "advance-deployment-errors:{$deploymentId}";
    }

    /**
     * Fails an unfinished deployment that can't be advanced, with the error
     * in words (its class and message; the full trace is in the log).
     */
    private function failOnError(int $deploymentId, Throwable $e): void
    {
        DB::transaction(function () use ($deploymentId, $e): void {
            $deployment = Deployment::query()->whereKey($deploymentId)->with(['serviceInstance.service', 'environment.project', 'revision'])->lockForUpdate()->first();

            if ($deployment === null || $deployment->status->isFinished() || $deployment->status === DeploymentStatus::Routing) {
                return;
            }

            $this->fail($deployment, DeploymentFailureClass::ConfigError, 'launchroom couldn’t continue this deployment: '.mb_substr(class_basename($e).': '.$e->getMessage(), 0, 500).' The error is in the dashboard’s log. Deploy again after fixing it, or report it if it keeps happening.');
        });
        Cache::forget($this->errorKey($deploymentId));
    }

    /**
     * The registry and Git lookups the next step needs, made without any lock
     * or transaction (read-only; the deployment is re-checked under the lock).
     */
    private function prefetch(int $deploymentId): PrefetchedInputs
    {
        $deployment = Deployment::query()
            ->whereKey($deploymentId)
            ->with(['serviceInstance.service', 'revision'])
            ->first();

        if ($deployment === null || ! in_array($deployment->status, [DeploymentStatus::Queued, DeploymentStatus::Building], true)) {
            return new PrefetchedInputs;
        }

        $spec = $this->spec($deployment);

        if (! $spec instanceof ServiceSpec || ($deployment->status === DeploymentStatus::Queued && $this->isBlocked($deployment))) {
            return new PrefetchedInputs;
        }

        if ($spec->kind->isBuilt()) {
            return new PrefetchedInputs(head: $this->builds->lookupHead($deployment));
        }

        $source = $spec->source();
        $reference = $source instanceof ImageSource ? ImageReference::tryParse($source->reference) : null;

        if (! $reference instanceof ImageReference) {
            return new PrefetchedInputs;
        }

        // An image copied into the team's mirror path (the team's sign-in
        // details, D91, or a public registry the mirror doesn't serve, D129):
        // the public lookup would only fail on it. Its facts are read once the
        // copy has a digest; the deployment waits for the copy anyway.
        if (RegistryCredential::forImage($deployment->team_id, $reference) instanceof RegistryCredential || ! isset(RegistryLayout::MIRRORED[$reference->registry])) {
            $copy = $deployment->image === null ? RegistryImageCopy::succeededFor($deployment->team_id, $reference) : null;
            $runs = $copy?->image();

            return new PrefetchedInputs(imageFacts: $copy instanceof RegistryImageCopy && $runs !== null
                ? $this->registryImageFacts($deployment, $reference->withDigest((string) $copy->digest), $runs)
                : null);
        }

        // A digest-pinned image is set when the deployment is created.
        if ($deployment->image !== null) {
            return new PrefetchedInputs(imageFacts: $deployment->image_facts === null && $reference->isPinned() ? $this->registryImageFacts($deployment, $reference) : null);
        }

        try {
            $image = $this->digests->resolve($reference);
        } catch (ImageResolutionFailed $e) {
            return new PrefetchedInputs(imageError: $e->getMessage());
        }

        return new PrefetchedInputs(image: $image, imageFacts: $this->registryImageFacts($deployment, $image));
    }

    /**
     * The image's user and ports from its registry config, read only when no
     * deployment of the team has facts for this image yet (D133): a stock
     * image that starts as root (nginx, postgres-style entrypoints) then
     * gets the capabilities to switch users on its first start. Best
     * effort: without them the server's report fills them in after the first
     * start, as before.
     */
    private function registryImageFacts(Deployment $deployment, ImageReference $image, ?string $runs = null): ?ImageFacts
    {
        if ($image->digest === null || $this->knownImageFacts($deployment, $runs ?? $image->mirrored(RegistryLayout::mirrorPrefix())) instanceof Deployment) {
            return null;
        }

        $auth = $this->registry->auth($deployment->team_id, $image);
        // A registry that didn't answer isn't asked again on every advance.
        $missed = 'launchroom:image-facts-missed:'.hash('sha256', $image->canonical());

        if (! $auth instanceof UpstreamAuth || Cache::has($missed)) {
            return null;
        }

        try {
            return $this->registry->imageFacts($auth, $image, $image->digest);
        } catch (Throwable) {
            Cache::put($missed, true, now()->addMinutes(10));

            return null;
        }
    }

    /**
     * Performs at most one transition. Returns whether the status changed.
     */
    private function step(Deployment $deployment, PrefetchedInputs $prefetched): bool
    {
        $spec = $this->spec($deployment);

        if (! $spec instanceof ServiceSpec) {
            return $this->fail($deployment, DeploymentFailureClass::ConfigError, 'The deployment has no configuration snapshot.');
        }

        // A server's desired state that can't be rendered because of this
        // deployment is never published (RenderNodeState); the deployment
        // can't roll out, so it fails with the reason.
        $renderError = $this->renderError($deployment);

        if ($renderError !== null) {
            return $this->fail($deployment, DeploymentFailureClass::ConfigError, $renderError);
        }

        // An import or restore holds the service (docs/14 §12.5): its
        // workloads are out of the desired state, so a rollout can't finish.
        // The hold wins; a queued deployment waits for it instead (isBlocked),
        // so the same deployment is queued again (D194).
        if (in_array($deployment->status, DeploymentStatus::starting(), true)) {
            $hold = Holds::blocking($deployment->service_instance_id);

            if ($hold instanceof Hold) {
                return $this->endForHold($deployment, $hold);
            }
        }

        // A stopped service runs nothing (D68): its unfinished deployments
        // end (Start runs it again).
        if ($deployment->serviceInstance->stopped_at !== null && in_array($deployment->status, DeploymentStatus::beforeTraffic(), true)) {
            return $this->end($deployment, DeploymentStatus::Cancelled, null, 'Not deployed: the service is stopped. Start it to run it again.');
        }

        // A server that refused the desired state this rollout rendered
        // (launchroomd couldn't decode or validate it) never runs it: fail
        // now with its reason instead of waiting for the timeout (D68).
        if (in_array($deployment->status, [DeploymentStatus::RollingOut, DeploymentStatus::HealthChecking], true)) {
            $refused = $this->refusedBy($deployment);

            if ($refused !== null) {
                return $this->fail($deployment, DeploymentFailureClass::ConfigError, $refused);
            }
        }

        try {
            return match ($deployment->status) {
                DeploymentStatus::Queued => $this->start($deployment, $spec, $prefetched),
                DeploymentStatus::Building => $this->afterExternalStep($deployment, $spec, DeploymentStepName::Build, $this->builds->advance($deployment, $prefetched->head)),
                DeploymentStatus::Releasing => $this->afterExternalStep($deployment, $spec, DeploymentStepName::Release, $this->releases->advance($deployment, EffectiveDeploy::for($spec, $deployment)->releaseCommand ?? [])),
                DeploymentStatus::RollingOut => $this->rollOut($deployment, $spec),
                DeploymentStatus::HealthChecking => $this->checkHealth($deployment, $spec),
                DeploymentStatus::Routing => $this->route($deployment, $spec),
                default => false,
            };
        } catch (DesiredStateInvalid $e) {
            return $this->fail($deployment, DeploymentFailureClass::ConfigError, $e->getMessage());
        }
    }

    /**
     * The render error of a server whose last render was refused because of
     * this deployment (servers.render_error.deployments), if any.
     */
    private function renderError(Deployment $deployment): ?string
    {
        if (! in_array($deployment->status, DeploymentStatus::inFlight(), true)) {
            return null;
        }

        $server = Server::query()
            ->where('team_id', $deployment->team_id)
            ->whereJsonContains('render_error->deployments', $deployment->public_id)
            ->orderBy('id')
            ->first();

        return $server?->render_error?->message;
    }

    /**
     * A server this rollout placed workloads on refused the desired state
     * that has them (Report.stateRejected at or after the rendered version).
     */
    private function refusedBy(Deployment $deployment): ?string
    {
        /** @var array<int|string, int> $versions */
        $versions = (array) ($this->stepMeta($deployment, DeploymentStepName::Rollout)['versions'] ?? []);

        if ($versions === []) {
            return null;
        }

        $servers = Server::query()->where('team_id', $deployment->team_id)->whereKey(array_map(intval(...), array_keys($versions)))->whereNotNull('state_rejection')->get();

        foreach ($servers as $server) {
            $rejected = $server->state_rejection;
            $rendered = $versions[$server->id] ?? $versions[(string) $server->id] ?? 0;

            if ($rejected !== null && $rejected->version >= $rendered) {
                return "{$server->name} refused the new desired state, so it keeps running the previous version: ".$rejected->error;
            }
        }

        return null;
    }

    /**
     * Another deployment of the instance is in flight, or an older one is
     * queued, or an import or restore holds the instance, or it waits for
     * its commit's checks (D111, EvaluateDeploymentChecks lets it go).
     */
    private function isBlocked(Deployment $deployment): bool
    {
        if ($deployment->waitsForChecks() || Holds::blocking($deployment->service_instance_id) instanceof Hold) {
            return true;
        }

        return Deployment::query()
            ->where('service_instance_id', $deployment->service_instance_id)
            ->whereKeyNot($deployment->id)
            ->where(static function (Builder $query) use ($deployment): void {
                $query->whereIn('status', DeploymentStatus::values(DeploymentStatus::inFlight()))
                    ->orWhere(static fn (Builder $older) => $older->where('status', DeploymentStatus::Queued->value)->where('id', '<', $deployment->id));
            })
            ->exists();
    }

    private function start(Deployment $deployment, ServiceSpec $spec, PrefetchedInputs $prefetched): bool
    {
        // A database running alone for an import (docs/14 §12.9) gives way
        // to a deployment that goes live once no import waits or runs.
        if ($deployment->purpose->goesLive()) {
            $this->endPreparation->handle($deployment->serviceInstance);
        }

        if ($this->isBlocked($deployment)) {
            return false;
        }

        if ($deployment->image === null && $spec->kind->isBuilt()) {
            $this->beginStep($deployment, DeploymentStepName::Build);

            // A secret the service's last build asked for that nobody set
            // (RAILS_MASTER_KEY): stop now, not after the build (D118).
            $missing = $this->requiredSecrets->beforeBuild($deployment);

            if ($missing !== []) {
                return $this->missingSecrets($deployment, $missing);
            }

            $deployment->transitionTo(DeploymentStatus::Building);

            return true;
        }

        if ($deployment->image === null) {
            $source = $spec->source();
            $reference = $source instanceof ImageSource ? ImageReference::tryParse($source->reference) : null;

            if (! $reference instanceof ImageReference) {
                return $this->fail($deployment, DeploymentFailureClass::ConfigError, 'The service has no image to deploy.');
            }

            // A private image (the team has sign-in details for its host) is
            // copied into the team's mirror path first (D91). While the copy
            // runs the deployment waits: the sweep advances it every minute.
            $private = $this->privateImages->handle($deployment->team_id, $reference);

            if ($private instanceof PrivateImageResult) {
                if ($private->isPending()) {
                    return false;
                }

                if ($private->isFailed()) {
                    return $this->fail($deployment, DeploymentFailureClass::ConfigError, (string) $private->message);
                }

                $deployment->forceFill(['image' => $private->image])->save();
            } else {
                if ($prefetched->imageError !== null) {
                    return $this->fail($deployment, DeploymentFailureClass::ConfigError, $prefetched->imageError);
                }

                try {
                    // Resolved before the lock; resolving here is only the fallback.
                    $pinned = $prefetched->image ?? $this->digests->resolve($reference);
                } catch (ImageResolutionFailed $e) {
                    return $this->fail($deployment, DeploymentFailureClass::ConfigError, $e->getMessage());
                }

                $deployment->forceFill(['image' => $pinned->mirrored(RegistryLayout::mirrorPrefix())])->save();
            }
        }

        $this->carryImageFacts($deployment, $prefetched->imageFacts);

        // Crons of an image service wait for the digest it pinned (D152).
        $this->advanceWaitingForBuild($deployment);

        return $this->releaseOrRollOut($deployment, $spec);
    }

    /**
     * Advances the worker and cron deployments waiting for this deployment's
     * image, once it is committed: a job that ran before found no image and
     * waited for the next sweep, up to a minute.
     */
    private function advanceWaitingForBuild(Deployment $deployment): void
    {
        foreach (BuildOrchestrator::waitingFor($deployment) as $id) {
            dispatch(new AdvanceDeploymentJob($id))->afterCommit();
        }
    }

    private function afterExternalStep(Deployment $deployment, ServiceSpec $spec, DeploymentStepName $name, StepOutcome $outcome): bool
    {
        if ($outcome->isPending()) {
            return false;
        }

        // Its workers and crons run this image, or fail with this build.
        if ($name === DeploymentStepName::Build) {
            $this->advanceWaitingForBuild($deployment);
        }

        if ($outcome->isFailed()) {
            $this->finishStep($deployment, $name, DeploymentStepStatus::Failed, ['message' => $outcome->message]);

            return $this->fail($deployment, $outcome->failureClass ?? DeploymentFailureClass::BuildError, $outcome->message ?? 'The step failed.');
        }

        $this->finishStep($deployment, $name, DeploymentStepStatus::Succeeded, $outcome->message === null ? [] : ['message' => $outcome->message]);

        if ($name === DeploymentStepName::Build) {
            $deployment->refresh();

            if ($deployment->image === null) {
                return $this->fail($deployment, DeploymentFailureClass::BuildError, 'The build finished without an image.');
            }

            // The image is kept for the move's deployment to reuse (same
            // build key); nothing is rolled out.
            if ($deployment->purpose === DeploymentPurpose::Prebuild) {
                $deployment->transitionTo(DeploymentStatus::Superseded);

                return true;
            }

            // Secrets the build says the app needs (APP_KEY, D86), before
            // the release command or a workload runs with the env.
            try {
                $this->generatedSecrets->handle($deployment);
            } catch (DomainRuleViolation $e) {
                Log::warning('A declared secret could not be generated.', ['deployment' => $deployment->public_id, 'reason' => $e->getMessage()]);
            }

            // A secret the app can't start without that nobody set
            // (RAILS_MASTER_KEY): fail with the ask instead of a crash loop.
            $missing = $this->requiredSecrets->afterBuild($deployment);

            if ($missing !== []) {
                return $this->missingSecrets($deployment, $missing);
            }

            return $this->releaseOrRollOut($deployment, $spec);
        }

        return $this->beginRollOut($deployment);
    }

    /**
     * Fails with the ask for required secrets (MissingRequiredSecrets); the
     * Build step keeps their names (`missingSecrets`) for the failure
     * card's inline fields (D118).
     *
     * @param  non-empty-list<RequiredSecret>  $missing
     */
    private function missingSecrets(Deployment $deployment, array $missing): bool
    {
        $message = (string) $this->requiredSecrets->message($deployment, $missing);
        $this->stepMeta($deployment, DeploymentStepName::Build, ['missingSecrets' => array_map(static fn (RequiredSecret $secret): array => array_filter(['name' => $secret->name, 'reason' => $secret->reason]), $missing)]);

        return $this->fail($deployment, DeploymentFailureClass::ConfigError, $message);
    }

    private function releaseOrRollOut(Deployment $deployment, ServiceSpec $spec): bool
    {
        // Explicit release command, else the build summary's (docs/04 §13).
        // Rollbacks, restarts and starts don't re-run it: migrations are not
        // reverted (docs/04 §8), and they ran with this image already (D68).
        if (! $deployment->trigger->rerunsImage() && EffectiveDeploy::for($spec, $deployment)->releaseCommand !== null) {
            $this->beginStep($deployment, DeploymentStepName::Release);
            $deployment->transitionTo(DeploymentStatus::Releasing);

            return true;
        }

        return $this->beginRollOut($deployment);
    }

    private function beginRollOut(Deployment $deployment): bool
    {
        $this->beginStep($deployment, DeploymentStepName::Rollout);
        $deployment->transitionTo(DeploymentStatus::RollingOut);

        return true;
    }

    private function rollOut(Deployment $deployment, ServiceSpec $spec): bool
    {
        if ($deployment->placements()->exists()) {
            return $this->waitForRollOut($deployment, $spec);
        }

        // Served by the edge from the build's files (D149): no container.
        $static = $this->staticRuntime->decide($deployment, $spec);

        if ($static->site !== null) {
            return $this->rollOutStatic($deployment, $static->site);
        }

        // A static build kept in a container because an edge is outdated says so.
        $note = $static->note();

        if ($note !== null && ($this->stepMeta($deployment, DeploymentStepName::Rollout)['note'] ?? null) !== $note) {
            $this->stepMeta($deployment, DeploymentStepName::Rollout, ['note' => $note]);
        }

        if ($this->waitsForStartOrder($deployment)) {
            return false;
        }

        // Services with data, and a stateless one allowed a short gap
        // because its server has room for one copy only (D118). The new
        // major version of a database upgrade runs on its own volume next
        // to the old one, which keeps running until the switch (D148).
        $stopsFirst = $deployment->purpose !== DeploymentPurpose::DatabaseUpgrade
            && ($deployment->short_gap || $deployment->serviceInstance->stopsBeforeStart($spec));

        if ($stopsFirst) {
            $refusal = $this->placer->refusalAfterStop($deployment, $spec);

            if ($refusal instanceof PlacementFailed) {
                if ($this->waitsForMeasurement($deployment, $refusal)) {
                    return false;
                }

                return $this->failPlacement($deployment, $refusal);
            }

            $stopped = $this->previousStopped($deployment, $spec);

            if ($stopped !== true) {
                // null: the deployment failed (status changed); false: still waiting.
                return $stopped === null;
            }
        }

        $rolling = $this->startsRolling($deployment, $spec);

        try {
            if ($rolling) {
                // Max-surge 1: the first new replica only (rollNext() places the rest).
                $serverId = $this->placer->plan($deployment, $spec, 1)->serverIds[0];
                $this->placer->createPlacement($deployment, $spec, 0, $serverId);
                $servers = [$serverId];
                $this->stepMeta($deployment, DeploymentStepName::Rollout, ['rolling' => true, 'drained' => []]);
            } else {
                $servers = $this->placer->place($deployment, $spec, afterStop: $stopsFirst);
            }
        } catch (PlacementFailed $e) {
            if ($this->waitsForMeasurement($deployment, $e)) {
                return false;
            }

            if (! $stopsFirst && $e->memory instanceof MemoryShortfall && $this->shortGap($deployment, $spec, $e->memory)) {
                return true;
            }

            return $this->failPlacement($deployment, $e);
        }

        $this->endMeasurementWait($deployment);

        // The edges copy its hashed files meanwhile (D171); checkHealth waits a moment for them.
        $assets = EdgeAssets::siteOf($deployment, $spec->kind);

        if ($assets !== null) {
            $deployment->forceFill(['asset_site' => $assets])->save();
            // Not the servers rendered here: the queued render would repeat it while the app starts.
            NodeStateInvalidated::edges($deployment->team_id, except: $servers);
        }

        $versions = $this->render($servers, $deployment);
        // The versions let the step say "Waiting for server-2 to pick up the change" (D68).
        $this->stepMeta($deployment, DeploymentStepName::Rollout, ['servers' => $this->serverPublicIds($servers), 'versions' => (object) $versions]);

        return $servers === [] && $this->completeRollOut($deployment);
    }

    /**
     * Services that started moments ago count with a set share of memory
     * until the server reports what is free again. When that share is all
     * that is missing, the deployment waits for the report instead of
     * failing: twelve small services started at once on a 2 GB server all fit.
     */
    private function waitsForMeasurement(Deployment $deployment, PlacementFailed $e): bool
    {
        if ($e->memory?->unmeasured !== true) {
            return false;
        }

        $since = $this->stepMeta($deployment, DeploymentStepName::Rollout)['waitingForMemorySince'] ?? null;

        if (! is_string($since)) {
            $this->stepMeta($deployment, DeploymentStepName::Rollout, ['waitingForMemorySince' => CarbonImmutable::now()->toIso8601String()]);

            return true;
        }

        return CarbonImmutable::parse($since)->addSeconds(self::MEASUREMENT_WAIT_SECONDS)->isFuture();
    }

    /** The rollout's own timeout starts once its containers have a server. */
    private function endMeasurementWait(Deployment $deployment): void
    {
        $step = $this->findStep($deployment, DeploymentStepName::Rollout);

        if ($step instanceof DeploymentStep && array_key_exists('waitingForMemorySince', $step->meta)) {
            $step->forceFill(['started_at' => now(), 'meta' => array_diff_key($step->meta, ['waitingForMemorySince' => true])])->save();
        }
    }

    private function failPlacement(Deployment $deployment, PlacementFailed $e): bool
    {
        $this->finishStep($deployment, DeploymentStepName::Rollout, DeploymentStepStatus::Failed, ['message' => $e->getMessage(), ...$this->memoryMeta($deployment, $e->memory)]);

        return $this->fail($deployment, DeploymentFailureClass::PlacementError, $e->getMessage());
    }

    /**
     * A static site (D149): recorded on the deployment and rendered to every
     * edge, which pulls the image and copies the files; the health check
     * waits for their reports (checkStatic).
     */
    private function rollOutStatic(Deployment $deployment, string $site): bool
    {
        $deployment->forceFill(['static_site' => $site])->save();
        $edges = EdgeServers::ids($deployment->team_id);
        $versions = $this->render($edges, $deployment);
        $this->stepMeta($deployment, DeploymentStepName::Rollout, ['servers' => $this->serverPublicIds($edges), 'versions' => (object) $versions, 'static' => true]);

        return $this->completeRollOut($deployment);
    }

    /**
     * A first start waits for the services it connects to that start for
     * the first time too (StartOrder, docs/04 §8), at most
     * StartOrder::MAX_WAIT_SECONDS. The step says what it waits for; once
     * the wait ends, the rollout's own timeout starts from then.
     */
    private function waitsForStartOrder(Deployment $deployment): bool
    {
        $meta = $this->stepMeta($deployment, DeploymentStepName::Rollout);
        $since = is_string($meta['waitingSince'] ?? null) ? CarbonImmutable::parse($meta['waitingSince']) : null;
        $waitingFor = $since instanceof CarbonImmutable && $since->addSeconds(StartOrder::MAX_WAIT_SECONDS)->isPast()
            ? null
            : $this->startOrder->waitingFor($deployment);

        if ($waitingFor !== null) {
            if (($meta['waitingFor'] ?? null) !== $waitingFor || ! $since instanceof CarbonImmutable) {
                $this->stepMeta($deployment, DeploymentStepName::Rollout, ['waitingFor' => $waitingFor, 'waitingSince' => ($since ?? CarbonImmutable::now())->toIso8601String()]);
            }

            return true;
        }

        if (array_key_exists('waitingFor', $meta)) {
            $step = $this->findStep($deployment, DeploymentStepName::Rollout);
            $step?->forceFill(['started_at' => now(), 'meta' => array_diff_key($step->meta, ['waitingFor' => true])])->save();
        }

        return false;
    }

    /**
     * No room for the new copy next to the old one (D118). When the server
     * has room once the old copy stops, the service's short-gap policy
     * decides: `allow` stops it first (a few seconds offline) and the
     * rollout goes on; `ask` fails with the ask, and "Apply with a short
     * gap" deploys again with it (ApplyFailureFix). True when it handled
     * the failure either way; false for `never` or when it wouldn't fit.
     */
    private function shortGap(Deployment $deployment, ServiceSpec $spec, MemoryShortfall $memory): bool
    {
        $policy = $spec->deploy->shortGap;

        if ($policy === ShortGapPolicy::Never || ! $this->placer->shortGapPlan($deployment, $spec) instanceof PlacementPlan) {
            return false;
        }

        if ($policy === ShortGapPolicy::Allow) {
            $deployment->forceFill(['short_gap' => true])->save();
            $this->stepMeta($deployment, DeploymentStepName::Rollout, ['shortGap' => 'allowed']);

            return true;
        }

        $meta = $this->memoryMeta($deployment, $memory);
        $server = $meta['memory']['serverName'] ?? null;
        $name = $deployment->serviceInstance->service->name;
        $message = "There isn't enough free memory for a second copy of {$name} while the current one runs. "
            .(is_string($server) ? "{$server} has room for one copy" : 'The server has room for one copy')
            .': the update can stop the current one first, with a few seconds offline.';

        $this->finishStep($deployment, DeploymentStepName::Rollout, DeploymentStepStatus::Failed, ['message' => $message, 'shortGap' => 'ask', ...$meta]);
        $this->fail($deployment, DeploymentFailureClass::PlacementError, $message);

        return true;
    }

    /**
     * Where memory was short, for the failure card's list of what uses it
     * (FailureExplanations): the server with the most room and the numbers.
     *
     * @return array{memory?: array{server: string, serverName: string, needMb: int, freeMb: int}}
     */
    private function memoryMeta(Deployment $deployment, ?MemoryShortfall $memory): array
    {
        if (! $memory instanceof MemoryShortfall || $memory->serverId === null) {
            return [];
        }

        $server = Server::query()->where('team_id', $deployment->team_id)->whereKey($memory->serverId)->first(['id', 'public_id', 'name']);

        return $server instanceof Server
            ? ['memory' => ['server' => $server->public_id, 'serverName' => $server->name, 'needMb' => $memory->needMb, 'freeMb' => $memory->mostFreeMb]]
            : [];
    }

    private function waitForRollOut(Deployment $deployment, ServiceSpec $spec): bool
    {
        $placements = $deployment->placements()->get();
        $status = $this->rolloutStatus($deployment, $spec, $placements);
        $broken = $placements->first(static fn (Placement $placement): bool => $placement->phase->isStopped());

        if ($broken !== null) {
            $message = str_starts_with((string) $broken->message, 'pull failed') ? (string) $broken->message : $status->stopped($broken);
            $fatal = $this->fatalStartFailure($broken);
            $this->finishStep($deployment, DeploymentStepName::Rollout, DeploymentStepStatus::Failed, [...$status->failureMeta($broken), 'message' => $message]);

            return $this->fail($deployment, str_starts_with($message, 'pull failed') && ! $fatal instanceof WorkloadFailureCode ? DeploymentFailureClass::Transient : DeploymentFailureClass::RuntimeError, $message);
        }

        if ($this->failFast($deployment, $spec, $placements, $status, DeploymentStepName::Rollout)) {
            return true;
        }

        if ($placements->every(static fn (Placement $placement): bool => $placement->phase->isObserved())) {
            return $this->completeRollOut($deployment);
        }

        // A download that moved no bytes for a while is stuck (D68): the
        // connection to the registry stalled. launchroomd's own bound is
        // longer (5 minutes without progress messages), so the dashboard
        // says it first and names the path.
        $stalled = $status->stalledPull(self::PULL_STALL_SECONDS);

        if ($stalled !== null) {
            $this->finishStep($deployment, DeploymentStepName::Rollout, DeploymentStepStatus::Failed, ['message' => $stalled]);

            return $this->fail($deployment, DeploymentFailureClass::Transient, $stalled);
        }

        // The step's timeout (D68), from its start: a slow download ends
        // too. Only an upstream image the registry mirror is still fetching
        // from the internet extends it (launchroomd bounds that at 45
        // minutes, docs/04 §11).
        $step = $this->findStep($deployment, DeploymentStepName::Rollout);
        $mirroring = $status->mirroringSince();
        $since = $mirroring instanceof CarbonInterface && $step?->started_at !== null && $mirroring->greaterThan($step->started_at) ? $mirroring : $step?->started_at;
        $timeout = $spec->deploy->rolloutTimeout();

        if ($since !== null && $since->copy()->addSeconds($timeout)->isPast()) {
            $message = $status->rolloutTimeout($timeout);
            $this->finishStep($deployment, DeploymentStepName::Rollout, DeploymentStepStatus::Failed, ['message' => $message]);

            return $this->fail($deployment, DeploymentFailureClass::Transient, $message);
        }

        return false;
    }

    /**
     * An app often exits when it can't reach its database, and one on another
     * server isn't reachable before that server applied its new firewall
     * rules. So a crash loop doesn't count until they are applied and the
     * container had time to start once more (D194); the health timeout still
     * applies.
     */
    private function waitsForServers(Deployment $deployment, DeploymentStepName $step, Placement $placement): bool
    {
        if (! $this->meshReadiness->ready($placement)) {
            $this->stepMeta($deployment, $step, ['waitedForServersAt' => now()->toIso8601ZuluString()]);

            return true;
        }

        $waited = $this->stepMeta($deployment, $step)['waitedForServersAt'] ?? null;

        return is_string($waited) && CarbonImmutable::parse($waited)->addSeconds(self::RESTART_AFTER_WAIT_SECONDS)->isFuture();
    }

    /**
     * What the rollout is doing and why it failed, in words (D68).
     *
     * @param  Collection<int, Placement>  $placements
     */
    private function rolloutStatus(Deployment $deployment, ServiceSpec $spec, Collection $placements): RolloutStatus
    {
        $effective = EffectiveDeploy::for($spec, $deployment);
        /** @var array<int|string, int> $versions */
        $versions = (array) ($this->stepMeta($deployment, DeploymentStepName::Rollout)['versions'] ?? []);

        return new RolloutStatus($placements, $versions, $effective->port, $effective->healthcheck, $deployment->image, $spec->kind === ServiceKind::Database);
    }

    /**
     * Fails the deployment right away when launchroomd found a placement
     * clearly misconfigured (a crash loop, a port mismatch, D68): waiting
     * for the deadline would change nothing.
     *
     * A port mismatch with exactly one other port the app listens on, while
     * the service has no port of its own, records that port in the step
     * (`adoptPort`): AdoptDetectedPort sets it and deploys again (OD14).
     *
     * @param  Collection<int, Placement>  $placements
     */
    private function failFast(Deployment $deployment, ServiceSpec $spec, Collection $placements, RolloutStatus $status, DeploymentStepName $step): bool
    {
        foreach ($placements as $placement) {
            // A start command that can't run (exit 127 from the container's
            // init, a wrong platform, an unknown user) only restarts in a loop.
            $fatal = $this->fatalStartFailure($placement);

            if ($fatal instanceof WorkloadFailureCode) {
                $message = $status->stopped($placement);
                $this->finishStep($deployment, $step, DeploymentStepStatus::Failed, [
                    'message' => $message,
                    ...$status->failureMeta($placement),
                ]);

                return $this->fail($deployment, DeploymentFailureClass::RuntimeError, $message);
            }

            $failure = $status->issue($placement);

            if ($failure !== null && $failure[0] === DeploymentFailureClass::RuntimeError && $this->waitsForServers($deployment, $step, $placement)) {
                continue;
            }

            if ($failure !== null) {
                [$class, $message] = $failure;
                $adopt = $class === DeploymentFailureClass::PortMismatch ? DetectedPort::adoptable($spec, $placement) : null;
                $this->finishStep($deployment, $step, DeploymentStepStatus::Failed, [
                    'message' => $message,
                    ...$status->failureMeta($placement),
                    ...($adopt === null ? [] : ['adoptPort' => $adopt]),
                ]);

                return $this->fail($deployment, $class, $message);
            }
        }

        return false;
    }

    /**
     * The placement's typed start failure when waiting can't fix it
     * (`last_exit.failure`, from launchroomd's create_failed and exited
     * events and WorkloadStatus.failure).
     */
    private function fatalStartFailure(Placement $placement): ?WorkloadFailureCode
    {
        $code = $placement->last_exit?->failure;

        return $code instanceof WorkloadFailureCode && in_array($code, self::FATAL_START_FAILURES, true) ? $code : null;
    }

    private function completeRollOut(Deployment $deployment): bool
    {
        if (! $this->isRolling($deployment)) {
            $this->finishStep($deployment, DeploymentStepName::Rollout, DeploymentStepStatus::Succeeded);
        }

        return $this->beginHealthCheck($deployment);
    }

    /**
     * A rolling update replaces serving replicas of a stateless service one
     * at a time; single replicas, first deploys, staged deployments and
     * services that stop before they start run all their replicas at once.
     */
    private function startsRolling(Deployment $deployment, ServiceSpec $spec): bool
    {
        return ! $deployment->serviceInstance->stopsBeforeStart($spec)
            && ! $deployment->short_gap
            && ! $deployment->hold_traffic
            && $spec->scaling->replicas > 1
            && Placement::query()
                ->where('service_instance_id', $deployment->service_instance_id)
                ->where('deployment_id', '!=', $deployment->id)
                ->where('role', WorkloadRole::Serving->value)
                ->exists();
    }

    private function isRolling(Deployment $deployment): bool
    {
        return ($this->stepMeta($deployment, DeploymentStepName::Rollout)['rolling'] ?? false) === true;
    }

    /**
     * Every new replica placed so far is healthy (and routed): drain as many
     * old replicas as new ones are healthy, then place the next new replica.
     *
     * @param  Collection<int, Placement>  $placements  the deployment's placements
     */
    private function rollNext(Deployment $deployment, ServiceSpec $spec, Collection $placements): bool
    {
        $meta = $this->stepMeta($deployment, DeploymentStepName::Rollout);
        /** @var list<string> $drained */
        $drained = is_array($meta['drained'] ?? null) ? array_values(array_filter($meta['drained'], is_string(...))) : [];
        $newServers = array_values($placements->map(static fn (Placement $placement): int => $placement->server_id)->all());

        try {
            $serverId = $this->placer->plan($deployment, $spec, 1, $newServers)->serverIds[0];
        } catch (PlacementFailed $e) {
            $this->finishStep($deployment, DeploymentStepName::Health, DeploymentStepStatus::Failed, ['message' => $e->getMessage(), ...$this->memoryMeta($deployment, $e->memory)]);

            return $this->fail($deployment, DeploymentFailureClass::PlacementError, $e->getMessage());
        }

        // Old replicas on the servers that now run new ones go first.
        $old = Placement::query()
            ->where('service_instance_id', $deployment->service_instance_id)
            ->where('deployment_id', '!=', $deployment->id)
            ->where('role', WorkloadRole::Serving->value)
            ->orderByDesc('slot')
            ->get()
            ->sortBy(static fn (Placement $placement): int => in_array($placement->server_id, $newServers, true) ? 0 : 1)
            ->values();

        $drain = $old->take(max(0, $placements->count() - count($drained)));
        $touched = [$serverId, ...$drain->pluck('server_id')->all()];

        if ($drain->isNotEmpty()) {
            Placement::query()->whereKey($drain->modelKeys())->update([
                'role' => WorkloadRole::Draining->value,
                'drain_until' => now()->addSeconds($spec->deploy->drainSeconds),
            ]);
            $drained = [...$drained, ...$drain->map(static fn (Placement $placement): string => $placement->workload_id)->values()->all()];
        }

        $slot = $placements->map(static fn (Placement $placement): int => $placement->slot)->max() + 1;
        $this->placer->createPlacement($deployment, $spec, $slot, $serverId);
        $this->stepMeta($deployment, DeploymentStepName::Rollout, ['drained' => $drained]);
        $this->stepMeta($deployment, DeploymentStepName::Health, ['slotStartedAt' => now()->toIso8601String(), 'placed' => $slot + 1]);

        // The edges route the healthy new replicas next to the old ones.
        $versions = $this->render($this->ids([...$touched, ...EdgeServers::ids($deployment->team_id)]), $deployment);
        $this->stepMeta($deployment, DeploymentStepName::Rollout, [
            'versions' => (object) ($versions + (array) ($meta['versions'] ?? [])),
            'servers' => array_values(array_unique([...array_filter(is_array($meta['servers'] ?? null) ? $meta['servers'] : [], is_string(...)), ...$this->serverPublicIds([$serverId])])),
        ]);

        return false;
    }

    /**
     * Stop-then-start for services with data (docs/04 §8): the previous
     * workloads drain immediately; the new one starts only once the daemon
     * reported them stopped. Returns true once nothing runs anymore, false
     * while waiting, null when it gave up (the deployment failed). The wait
     * is at least the service's stop timeout plus a minute.
     */
    private function previousStopped(Deployment $deployment, ServiceSpec $spec): ?bool
    {
        $previous = Placement::query()
            ->where('service_instance_id', $deployment->service_instance_id)
            ->where('deployment_id', '!=', $deployment->id)
            ->lockForUpdate()
            ->get();

        if ($previous->isEmpty()) {
            return true;
        }

        $toStop = $previous->filter(static fn (Placement $placement): bool => $placement->role === WorkloadRole::Serving);

        if ($toStop->isNotEmpty()) {
            Placement::query()->whereKey($toStop->modelKeys())->update(['role' => WorkloadRole::Draining->value, 'drain_until' => now()]);
            $this->stepMeta($deployment, DeploymentStepName::Rollout, ['stopping' => $toStop->pluck('workload_id')->values()->all(), 'stoppingSince' => now()->toIso8601String()]);
            $this->render($this->ids($toStop->pluck('server_id')->all()));

            return false;
        }

        if ($previous->every(static fn (Placement $placement): bool => $placement->phase->runsNothing())) {
            return true;
        }

        $since = $this->stepMeta($deployment, DeploymentStepName::Rollout)['stoppingSince'] ?? null;

        $wait = max(config()->integer('launchroom.deployments.stop_timeout_seconds'), $spec->deploy->stopTimeout($spec->kind) + 60);

        if (is_string($since) && CarbonImmutable::parse($since)->addSeconds($wait)->isPast()) {
            $this->fail($deployment, DeploymentFailureClass::RuntimeError, 'The previous version did not stop in time, so the new one was not started: two copies must never run on the same data.');

            return null;
        }

        return false;
    }

    private function beginHealthCheck(Deployment $deployment): bool
    {
        $this->beginStep($deployment, DeploymentStepName::Health);
        $deployment->transitionTo(DeploymentStatus::HealthChecking);

        return true;
    }

    private function checkHealth(Deployment $deployment, ServiceSpec $spec): bool
    {
        if ($deployment->static_site !== null) {
            return $this->checkStatic($deployment, $deployment->static_site);
        }

        $placements = $deployment->placements()->get();

        if ($placements->isEmpty()) {
            // Scaled to zero: nothing to check.
            $this->finishStep($deployment, DeploymentStepName::Health, DeploymentStepStatus::Skipped);

            return $this->beginRouting($deployment);
        }

        $status = $this->rolloutStatus($deployment, $spec, $placements);
        $broken = $placements->first(static fn (Placement $placement): bool => in_array($placement->phase, [WorkloadPhase::Failed, WorkloadPhase::Exited, WorkloadPhase::Removed], true));

        if ($broken !== null) {
            $message = str_starts_with((string) $broken->message, 'pull failed') ? (string) $broken->message : $status->stopped($broken);
            $fatal = $this->fatalStartFailure($broken);
            $this->finishStep($deployment, DeploymentStepName::Health, DeploymentStepStatus::Failed, [...$status->failureMeta($broken), 'message' => $message]);

            // The daemon reports registry trouble as "pull failed: …" (docs/04 §6:
            // transient), unless it typed it as one a retry can't fix.
            return $this->fail($deployment, str_starts_with($message, 'pull failed') && ! $fatal instanceof WorkloadFailureCode ? DeploymentFailureClass::Transient : DeploymentFailureClass::RuntimeError, $message);
        }

        if ($this->failFast($deployment, $spec, $placements, $status, DeploymentStepName::Health)) {
            return true;
        }

        // Healthy and reachable: its servers' cross-server dependencies
        // admit it on the mesh (docs/05 §3), else requests touching them fail.
        $allHealthy = $placements->every(fn (Placement $placement): bool => $placement->phase === WorkloadPhase::Healthy && $this->meshReadiness->ready($placement));

        if ($allHealthy && ! $this->edgeAssets->ready($deployment)) {
            return false;
        }

        if ($allHealthy && $placements->count() < $spec->scaling->replicas && $this->isRolling($deployment)) {
            return $this->rollNext($deployment, $spec, $placements);
        }

        if ($allHealthy) {
            if ($this->isRolling($deployment)) {
                $this->finishStep($deployment, DeploymentStepName::Rollout, DeploymentStepStatus::Succeeded);
            }
            $this->finishStep($deployment, DeploymentStepName::Health, DeploymentStepStatus::Succeeded);

            if ($deployment->hold_traffic) {
                // Staged: the previous version keeps serving until Promote.
                $deployment->transitionTo(DeploymentStatus::Ready);

                return true;
            }

            return $this->beginRouting($deployment);
        }

        // Rolling updates: the deadline applies to each new replica.
        $meta = $this->stepMeta($deployment, DeploymentStepName::Health);
        $slotStarted = $meta['slotStartedAt'] ?? null;
        $started = is_string($slotStarted) ? CarbonImmutable::parse($slotStarted) : $this->findStep($deployment, DeploymentStepName::Health)?->started_at;

        // A large first pull (the registry mirror fetching it, then the
        // download) must not eat the health deadline while it moves.
        $pulling = $placements->contains(static fn (Placement $placement): bool => $placement->phase === WorkloadPhase::Pulling
            && $placement->observed_at !== null
            && $placement->observed_at->greaterThan(now()->subSeconds(self::PULL_FRESH_SECONDS)));
        $pullSeen = is_string($meta['pullSeenAt'] ?? null) ? CarbonImmutable::parse($meta['pullSeenAt']) : null;

        if ($pulling && (! $pullSeen instanceof CarbonImmutable || $pullSeen->lessThan(now()->subSeconds(30)))) {
            $pullSeen = CarbonImmutable::now();
            $this->stepMeta($deployment, DeploymentStepName::Health, ['pullSeenAt' => $pullSeen->toIso8601ZuluString()]);
        }

        if ($pullSeen instanceof CarbonImmutable && ($started === null || $pullSeen->greaterThan($started))) {
            $started = $pullSeen;
        }
        // The step's timeout (D68): the service's setting, else the health
        // check's own bound; per replica in rolling updates, and counted
        // again from a pull that still makes progress.
        $deadline = $spec->deploy->healthTimeout();

        if ($started !== null && $started->copy()->addSeconds($deadline)->isPast()) {
            $unhealthy = $placements->first(static fn (Placement $placement): bool => $placement->phase !== WorkloadPhase::Healthy);
            $message = $status->healthTimeout($deadline, $unhealthy);
            $this->finishStep($deployment, DeploymentStepName::Health, DeploymentStepStatus::Failed, ['message' => $message, ...$status->failureMeta($unhealthy)]);

            return $this->fail($deployment, DeploymentFailureClass::HealthTimeout, $message);
        }

        return false;
    }

    /**
     * A static site is healthy once every online edge that applied the
     * state listing it reports its files ready (D149). An edge that isn't
     * online serves the files once it is back; one that failed the copy
     * fails the deployment with the reason in words.
     */
    private function checkStatic(Deployment $deployment, string $site): bool
    {
        /** @var array<int|string, int> $versions */
        $versions = (array) ($this->stepMeta($deployment, DeploymentStepName::Rollout)['versions'] ?? []);
        $servers = $versions === [] ? [] : Server::query()->whereKey(array_map(intval(...), array_keys($versions)))->online()->orderBy('name')->get();
        $root = $deployment->plan?->summary?->static->root ?? '/';
        $ready = null;
        $waiting = null;

        foreach ($servers as $server) {
            $status = $server->observed_version >= ($versions[$server->id] ?? $versions[(string) $server->id] ?? 0) ? $server->static_sites?->site($site) : null;

            if ($status?->state === StaticSiteState::Failed) {
                $failure = $status->failure ?? StaticSiteFailure::Internal;
                $message = $failure->sentence($server->name, $root, $status->message);
                $this->finishStep($deployment, DeploymentStepName::Health, DeploymentStepStatus::Failed, ['message' => $message, 'server' => $server->public_id]);

                return $this->fail($deployment, match ($failure) {
                    StaticSiteFailure::Image => DeploymentFailureClass::Transient,
                    StaticSiteFailure::NoRoot, StaticSiteFailure::TooLarge, StaticSiteFailure::TooManyFiles => DeploymentFailureClass::BuildError,
                    StaticSiteFailure::Disk => DeploymentFailureClass::PlacementError,
                    StaticSiteFailure::Internal => DeploymentFailureClass::RuntimeError,
                }, $message);
            }

            if ($status?->state === StaticSiteState::Ready) {
                $ready ??= $status;
            } else {
                $waiting ??= $server;
            }
        }

        if ($waiting === null) {
            $this->finishStep($deployment, DeploymentStepName::Health, DeploymentStepStatus::Succeeded, $this->staticMeta($ready));

            if ($deployment->hold_traffic) {
                // Staged: its immutable URL serves the files (NodeStateContent).
                $deployment->transitionTo(DeploymentStatus::Ready);
                NodeStateInvalidated::edges($deployment->team_id);

                return true;
            }

            return $this->beginRouting($deployment);
        }

        $started = $this->findStep($deployment, DeploymentStepName::Health)?->started_at;
        $timeout = config()->integer('launchroom.deployments.static_timeout_seconds');

        if ($started !== null && $started->copy()->addSeconds($timeout)->isPast()) {
            $message = "{$waiting->name} didn’t finish copying the build’s files within ".intdiv($timeout, 60).' minutes.';
            $this->finishStep($deployment, DeploymentStepName::Health, DeploymentStepStatus::Failed, ['message' => $message, 'server' => $waiting->public_id]);

            return $this->fail($deployment, DeploymentFailureClass::HealthTimeout, $message);
        }

        return false;
    }

    /**
     * The files and bytes of a ready site for the step (from the first edge
     * that reported it ready; every edge copies the same files).
     *
     * @return array{files?: int, bytes?: int}
     */
    private function staticMeta(?StaticSiteStatus $ready): array
    {
        if (! $ready instanceof StaticSiteStatus) {
            return [];
        }

        return array_filter(['files' => $ready->files, 'bytes' => $ready->bytes], is_int(...));
    }

    private function beginRouting(Deployment $deployment): bool
    {
        $this->beginStep($deployment, DeploymentStepName::Route);
        $deployment->transitionTo(DeploymentStatus::Routing);

        return true;
    }

    private function route(Deployment $deployment, ServiceSpec $spec): bool
    {
        $meta = $this->stepMeta($deployment, DeploymentStepName::Route);

        if (! isset($meta['versions'])) {
            $instance = $deployment->serviceInstance;
            $previousId = $instance->active_deployment_id;

            $instance->forceFill(['active_deployment_id' => $deployment->id])->save();

            $previous = Placement::query()
                ->where('service_instance_id', $instance->id)
                ->where('deployment_id', '!=', $deployment->id)
                ->where('role', WorkloadRole::Serving->value)
                ->get();

            // The drain countdown starts once the edges route to the new
            // version (below); until then the old one keeps running, bounded
            // by the routing timeout.
            Placement::query()->whereKey($previous->modelKeys())->update([
                'role' => WorkloadRole::Draining->value,
                'drain_until' => now()->addSeconds($spec->deploy->drainSeconds + config()->integer('launchroom.deployments.routing_timeout_seconds')),
            ]);

            // Every edge gets the new routes (an offline one serves them when
            // it is back); the step waits only for the online ones.
            $edges = EdgeServers::ids($deployment->team_id);
            $online = $this->ids(Server::query()->whereKey($edges)->online()->pluck('id')->all());
            $servers = $this->ids([
                ...$deployment->placements()->pluck('server_id')->all(),
                ...$previous->pluck('server_id')->all(),
                ...$edges,
                // Its request-path crons go where it serves now (D139), in this render.
                ...$this->requestCrons->follow([$instance->id]),
            ]);

            $versions = [];

            foreach ($this->render($servers, $deployment) as $serverId => $version) {
                if (in_array($serverId, $online, true)) {
                    $versions[(string) $serverId] = $version;
                }
            }

            $this->stepMeta($deployment, DeploymentStepName::Route, ['versions' => (object) $versions, 'previous' => $previousId]);
            $meta = $this->stepMeta($deployment, DeploymentStepName::Route);
        }

        /** @var array<string, int> $versions */
        $versions = is_array($meta['versions'] ?? null) ? $meta['versions'] : [];
        $observed = Server::query()->whereKey(array_map(intval(...), array_keys($versions)))->pluck('observed_version', 'id')->all();
        $applied = true;

        foreach ($versions as $serverId => $version) {
            $current = $observed[(int) $serverId] ?? 0;
            $applied = $applied && is_numeric($current) && (int) $current >= $version;
        }

        $started = $this->findStep($deployment, DeploymentStepName::Route)?->started_at;
        $timedOut = $started !== null && $started->copy()->addSeconds(config()->integer('launchroom.deployments.routing_timeout_seconds'))->isPast();

        if (! $applied && ! $timedOut) {
            return false;
        }

        $this->finishStep($deployment, DeploymentStepName::Route, DeploymentStepStatus::Succeeded, $applied ? [] : ['note' => 'Some edge servers haven’t applied the new routes yet. They apply them when they reconnect.']);
        $deployment->transitionTo(DeploymentStatus::Active);
        $this->startDrain($deployment, $spec);

        $previousId = $meta['previous'] ?? null;

        if (is_int($previousId) && ProbationScope::watches($deployment, $spec)) {
            $deployment->forceFill(['probation_until' => now()->addSeconds(config()->integer('launchroom.deployments.probation_seconds'))])->save();
        }

        if ($previousId === null && $spec->deploy->seedCommand !== null) {
            // First deploy of this instance: seed it once.
            $this->releases->seed($deployment, $spec->deploy->seedCommand);
        }

        if (is_int($previousId)) {
            $previous = Deployment::query()->whereKey($previousId)->lockForUpdate()->first();

            if ($previous !== null && $previous->status === DeploymentStatus::Active) {
                $previous->forceFill(['superseded_by_id' => $deployment->id]);
                $previous->transitionTo(DeploymentStatus::Superseded);

                // The edges keep the last superseded static sites only (StaticSites::RETAINED).
                if ($previous->static_site !== null) {
                    NodeStateInvalidated::edges($deployment->team_id);
                }
            }
        }

        return true;
    }

    /**
     * Old workloads drain for `drainSeconds` from now: the edges route to the
     * new version, so in-flight requests get the full drain period (docs/04 §8).
     */
    private function startDrain(Deployment $deployment, ServiceSpec $spec): void
    {
        $until = now()->addSeconds($spec->deploy->drainSeconds);
        $draining = Placement::query()
            ->where('service_instance_id', $deployment->service_instance_id)
            ->where('deployment_id', '!=', $deployment->id)
            ->where('role', WorkloadRole::Draining->value)
            ->where('drain_until', '>', $until)
            ->get();

        if ($draining->isEmpty()) {
            return;
        }

        Placement::query()->whereKey($draining->modelKeys())->update(['drain_until' => $until]);
        $this->render($this->ids($draining->pluck('server_id')->all()));
    }

    /**
     * New workloads are removed and the old version keeps serving. A stateful
     * predecessor stopped for this rollout is started again (as new workloads
     * of its deployment).
     */
    private function fail(Deployment $deployment, DeploymentFailureClass $class, string $message): bool
    {
        return $this->end($deployment, DeploymentStatus::Failed, $class, $message);
    }

    /**
     * Ends an unfinished deployment, failed or (for a hold, docs/14 §12.5)
     * cancelled with $message: the running step ends with it (failed, or
     * skipped when cancelled), and the cleanup is the same as for a failure.
     */
    private function endForHold(Deployment $deployment, Hold $hold): bool
    {
        // A staged version is someone's to promote, a rollback runs an image as it is.
        $again = ! $deployment->hold_traffic
            && ! in_array($deployment->trigger, [DeploymentTrigger::Rollback, DeploymentTrigger::Promote], true)
            && ! Deployment::query()->where('service_instance_id', $deployment->service_instance_id)->where('id', '>', $deployment->id)->unfinished()->exists();

        $ended = $this->end($deployment, DeploymentStatus::Cancelled, null, $again ? $hold->postponeMessage() : $hold->cancelMessage());

        if ($again && $this->redeploy->handle($deployment->serviceInstance, $deployment, $deployment->actor, AuditActor::system(), $deployment->trigger) instanceof Refusal) {
            $deployment->forceFill(['failure_message' => $hold->cancelMessage()])->save();
        }

        return $ended;
    }

    private function end(Deployment $deployment, DeploymentStatus $to, ?DeploymentFailureClass $class, string $message): bool
    {
        if ($deployment->status === DeploymentStatus::Building) {
            $this->builds->cancel($deployment);
        }

        if ($deployment->status === DeploymentStatus::Releasing) {
            $this->releases->cancel($deployment);
        }

        $drained = $this->stepMeta($deployment, DeploymentStepName::Rollout)['drained'] ?? [];
        foreach ($deployment->steps()->where('status', DeploymentStepStatus::Running->value)->get() as $step) {
            $this->finishStep($deployment, $step->name, $to === DeploymentStatus::Failed ? DeploymentStepStatus::Failed : DeploymentStepStatus::Skipped, ['message' => $message]);
        }

        if ($class instanceof DeploymentFailureClass) {
            $deployment->fail($class, $message);
        } else {
            // Shown like a failure's summary, without a failure class.
            $deployment->forceFill(['failure_message' => mb_substr($message, 0, Deployment::FAILURE_MESSAGE_LIMIT)]);
            $deployment->transitionTo($to);
        }

        $servers = $this->ids([
            ...$deployment->placements()->pluck('server_id')->all(),
            // A static site's or a new version's files leave the edges (D149, D171).
            ...($deployment->static_site === null && $deployment->asset_site === null ? [] : EdgeServers::ids($deployment->team_id)),
        ]);
        // Their last events and output lines still arrive (D68).
        RetiredWorkloads::remember($deployment->placements()->get());
        $deployment->placements()->delete();

        // A rolling update drained old replicas for healthy new ones: they serve again.
        if (is_array($drained) && $drained !== []) {
            $restore = Placement::query()
                ->where('service_instance_id', $deployment->service_instance_id)
                ->whereIn('workload_id', array_values(array_filter($drained, is_string(...))))
                ->where('role', WorkloadRole::Draining->value)
                ->get();

            Placement::query()->whereKey($restore->modelKeys())->update(['role' => WorkloadRole::Serving->value, 'drain_until' => null]);
            $servers = $this->ids([...$servers, ...$restore->pluck('server_id')->all(), ...EdgeServers::ids($deployment->team_id)]);
        }

        $instance = $deployment->serviceInstance;
        // The predecessor this rollout stopped first (previousStopped).
        $stopping = $this->stepMeta($deployment, DeploymentStepName::Rollout)['stopping'] ?? [];

        if (is_array($stopping) && $stopping !== [] && $instance->stopped_at === null && $instance->active_deployment_id !== null && $instance->active_deployment_id !== $deployment->id) {
            $stopped = Placement::query()
                ->where('deployment_id', $instance->active_deployment_id)
                ->whereIn('workload_id', array_values(array_filter($stopping, is_string(...))))
                ->where('role', WorkloadRole::Draining->value)
                ->get();

            foreach ($stopped as $placement) {
                $servers[] = $placement->server_id;
                $this->placer->recreatePlacement($placement);
            }
        }

        $this->render($this->ids($servers));

        return true;
    }

    /**
     * An image launchroom didn't build keeps what a server reported about
     * it (its user, for capabilities and volume owners): a new deployment
     * of the same image starts with the facts of the last one.
     */
    private function carryImageFacts(Deployment $deployment, ?ImageFacts $fromRegistry = null): void
    {
        if ($deployment->image_facts !== null || $deployment->image === null || $deployment->plan?->summary !== null) {
            return;
        }

        $facts = $this->knownImageFacts($deployment, $deployment->image)->image_facts ?? $fromRegistry;

        if ($facts instanceof ImageFacts) {
            $deployment->forceFill(['image_facts' => $facts])->save();
        }
    }

    /**
     * The newest deployment of the team that knows the facts of $image (the
     * digest-pinned reference, so the facts are the same).
     */
    private function knownImageFacts(Deployment $deployment, string $image): ?Deployment
    {
        return Deployment::query()
            ->where('team_id', $deployment->team_id)
            ->where('image', $image)
            ->whereNotNull('image_facts')
            ->latest('id')
            ->first(['id', 'image_facts']);
    }

    private function spec(Deployment $deployment): ?ServiceSpec
    {
        return $deployment->revision?->spec->service($deployment->serviceInstance->service->public_id);
    }

    /**
     * Renders the NodeStates of $serverIds (approved servers only).
     *
     * @param  list<int>  $serverIds
     * @return array<int, int> server id => rendered version
     *
     * @throws DesiredStateInvalid when a render was refused because of $for
     */
    private function render(array $serverIds, ?Deployment $for = null): array
    {
        if ($serverIds === []) {
            return [];
        }

        $versions = [];
        $failure = null;
        $servers = Server::query()->whereKey(array_values(array_unique($serverIds)))->orderBy('id')->get();

        foreach ($servers as $server) {
            if ($server->status->isApproved()) {
                $render = $this->renderNodeState->handle($server);
                $versions[$server->id] = $render->version->version;

                if ($for instanceof Deployment && $render->failed() && in_array($for->id, $render->deployments, true)) {
                    $failure ??= $render->error;
                }
            }
        }

        if ($failure !== null) {
            throw new DesiredStateInvalid($failure);
        }

        return $versions;
    }

    /**
     * @param  array<mixed>  $values
     * @return list<int>
     */
    private function ids(array $values): array
    {
        return array_values(array_unique(array_map(static fn (mixed $value): int => is_numeric($value) ? (int) $value : 0, $values)));
    }

    /**
     * @param  list<int>  $serverIds
     * @return list<string>
     */
    private function serverPublicIds(array $serverIds): array
    {
        /** @var list<string> $ids */
        $ids = Server::query()->whereKey($serverIds)->orderBy('id')->pluck('public_id')->all();

        return $ids;
    }

    private function findStep(Deployment $deployment, DeploymentStepName $name): ?DeploymentStep
    {
        return DeploymentStep::query()->where('deployment_id', $deployment->id)->where('name', $name->value)->first();
    }

    private function beginStep(Deployment $deployment, DeploymentStepName $name): void
    {
        DeploymentStep::begin($deployment, $name);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function finishStep(Deployment $deployment, DeploymentStepName $name, DeploymentStepStatus $status, array $meta = []): void
    {
        DeploymentStep::finish($deployment, $name, $status, $meta);
    }

    /**
     * Reads (and with $merge, updates) a step's bookkeeping.
     *
     * @param  array<string, mixed>|null  $merge
     * @return array<string, mixed>
     */
    private function stepMeta(Deployment $deployment, DeploymentStepName $name, ?array $merge = null): array
    {
        $step = $this->findStep($deployment, $name);

        if (! $step instanceof DeploymentStep) {
            return [];
        }

        if ($merge !== null) {
            $step->forceFill(['meta' => [...$step->meta, ...$merge]])->save();
        }

        return $step->meta;
    }
}
