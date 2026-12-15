<?php

declare(strict_types=1);

namespace App\Actions\Deployments;

use App\Actions\Servers\FreeDiskSpace;
use App\Actions\Services\ChangeRootDirectory;
use App\Actions\Services\UpdateServiceSettings;
use App\Data\Audit\AuditActor;
use App\Data\Deployments\FailureFixData;
use App\Data\Protocol\V1\ImageFacts;
use App\Data\Services\DeploySettings;
use App\Data\Services\UpdateServiceSettingsData;
use App\Enums\DaemonTaskType;
use App\Enums\DeploymentStepName;
use App\Enums\FailureFixAction;
use App\Enums\HealthcheckType;
use App\Enums\WorkloadCapability;
use App\Exceptions\DomainRuleViolation;
use App\Models\DaemonTask;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\Environment;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Queries\CurrentEnvironmentSpec;
use App\Support\Changes\SpecDiff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The one-click fix of an explained failure (flows §6, FailureCatalogue):
 * stages the suggested setting on the failed deployment's service (port, a
 * longer health check start period, a TCP check, 4xx accepted, the
 * capabilities to switch users) and deploys it right away when it is the
 * environment's only staged change. With other changes already staged it
 * only stages, so a fix never ships someone else's work unreviewed.
 *
 * `short_gap` deploys again with the running copy stopped first (D118).
 *
 * Two fixes change no setting: `fix_volume_owner` redeploys the service
 * (launchroom gives a new, empty volume to the image's numeric user on its
 * first start, NodeStateContent `initOwner`), and `free_disk` queues a
 * `cleanup` task on the server that ran out of disk (its build server or a
 * replica's server) and deploys nothing: the user deploys again once it
 * has run. Like "Free space now" it needs `servers.manage` on that server.
 *
 * Returns the new deployment of the service, or null when only staged (or
 * for `free_disk`).
 */
final readonly class ApplyFailureFix
{
    public function __construct(
        private UpdateServiceSettings $settings,
        private DeployEnvironment $deploy,
        private CurrentEnvironmentSpec $currentSpec,
        private RedeployService $redeploy,
        private FreeDiskSpace $freeSpace,
        private ChangeRootDirectory $rootDirectory,
    ) {}

    public function handle(Deployment $deployment, FailureFixData $fix, User $user, AuditActor $actor): ?Deployment
    {
        if ($fix->action === FailureFixAction::FreeDisk) {
            $this->freeDisk($deployment, $fix, $user);

            return null;
        }

        return DB::transaction(function () use ($deployment, $fix, $user, $actor): ?Deployment {
            $environment = Environment::query()->whereKey($deployment->environment_id)->with('lastAppliedRevision')->lockForUpdate()->firstOrFail();
            $instance = ServiceInstance::query()->current()->whereKey($deployment->service_instance_id)->with('service')->first();

            if (! $instance instanceof ServiceInstance) {
                throw DomainRuleViolation::on('action', 'This service is no longer part of the environment.');
            }

            if ($fix->action === FailureFixAction::FixVolumeOwner) {
                return $this->volumeOwner($deployment, $instance, $user, $actor);
            }

            if ($fix->action === FailureFixAction::ShortGap) {
                return $this->shortGap($deployment, $instance, $user, $actor);
            }

            $alreadyStaged = ! SpecDiff::between($environment->lastAppliedRevision?->spec, $this->currentSpec->get($environment))->isEmpty();

            if ($fix->action === FailureFixAction::SetRootDirectory) {
                return $this->rootDirectory($deployment, $instance, (string) $fix->directory, $alreadyStaged, $environment, $user, $actor);
            }

            $settings = $instance->deploy->toArray();
            $healthcheck = $instance->deploy->healthcheck->toArray();
            $name = $instance->service->name;
            [$settings, $message] = match ($fix->action) {
                FailureFixAction::SetPort => [[...$settings, 'port' => $fix->port], "Use port {$fix->port} for {$name}"],
                FailureFixAction::RaiseHealthTimeout => [[...$settings, 'healthcheck' => [...$healthcheck, 'startPeriodSeconds' => $fix->seconds]], "Give {$name} {$fix->seconds}s to start"],
                FailureFixAction::UseTcpHealthcheck => [[...$settings, 'healthcheck' => [...$healthcheck, 'type' => HealthcheckType::Tcp->value]], "Check {$name} over TCP"],
                FailureFixAction::Accept4xx => [[...$settings, 'healthcheck' => [...$healthcheck, 'expectStatus' => '2xx-4xx']], "Accept 4xx answers from {$name}’s health check"],
                FailureFixAction::AddCapabilities => [[...$settings, 'capabilities' => WorkloadCapability::values()], "Let {$name} switch users"],
                FailureFixAction::AddVariable => throw DomainRuleViolation::on('action', 'Add the variable in the service’s variables.'),
                FailureFixAction::GenerateDockerfile => throw DomainRuleViolation::on('action', 'Generate the Dockerfile in the service’s build settings.'),
                FailureFixAction::ProvideSecrets => throw DomainRuleViolation::on('action', 'Fill in the secrets on the deployment page.'),
                FailureFixAction::OpenSetting => throw DomainRuleViolation::on('action', 'Change the setting in the service’s settings.'),
            };

            $this->settings->handle($instance, new UpdateServiceSettingsData(deploy: DeploySettings::from($settings)));

            if ($alreadyStaged) {
                return null;
            }

            $result = $this->deploy->handle($environment, $user, $actor, $message);

            foreach ($result->deployments as $created) {
                if ($created->service_instance_id === $instance->id) {
                    return $created;
                }
            }

            return null;
        });
    }

    /**
     * "Build from web/" (a plan that found nothing in the root directory but
     * an app below it): stages the root directory the failed build named,
     * never another folder, and deploys it when nothing else is staged.
     */
    private function rootDirectory(Deployment $deployment, ServiceInstance $instance, string $directory, bool $alreadyStaged, Environment $environment, User $user, AuditActor $actor): ?Deployment
    {
        $build = DaemonTask::query()->where('team_id', $deployment->team_id)->where('deployment_id', $deployment->id)
            ->where('type', DaemonTaskType::Build->value)->latest('id')->first(['id', 'result']);

        if (! in_array($directory, $build?->result?->failure->summary->rootCandidates ?? [], true)) {
            throw DomainRuleViolation::on('directory', 'This deployment didn’t find an app in that folder.');
        }

        $this->rootDirectory->handle($instance->service, $directory);

        if ($alreadyStaged) {
            return null;
        }

        foreach ($this->deploy->handle($environment, $user, $actor, "Build {$instance->service->name} from {$directory}/")->deployments as $created) {
            if ($created->service_instance_id === $instance->id) {
                return $created;
            }
        }

        return null;
    }

    /**
     * "Apply with a short gap" (D118, docs/04 §8): deploys the same
     * configuration again, stopping the running copy first. Only after a
     * rollout that stopped because its server has room for one copy.
     */
    private function shortGap(Deployment $deployment, ServiceInstance $instance, User $user, AuditActor $actor): Deployment
    {
        $step = DeploymentStep::query()->where('deployment_id', $deployment->id)->where('name', DeploymentStepName::Rollout->value)->first();

        if (($step?->meta['shortGap'] ?? null) !== 'ask') {
            throw DomainRuleViolation::on('action', 'This deployment didn’t stop for memory. Deploy it again instead.');
        }

        $created = $this->redeploy->handle($instance, $deployment, $user, $actor);
        // Same change as the deployment it retries, so the same title.
        $created->forceFill(['short_gap' => true, 'title' => $deployment->title])->save();

        return $created;
    }

    /**
     * Redeploys when launchroom can give a new volume to the image's user:
     * only a numeric user that isn't root (NodeStateContent `initOwner`).
     */
    private function volumeOwner(Deployment $deployment, ServiceInstance $instance, User $user, AuditActor $actor): Deployment
    {
        $facts = $deployment->imageFacts();

        if (! $facts instanceof ImageFacts || $facts->startsAsRoot() || preg_match('/^\d{1,10}(?::\d{1,10})?$/D', (string) $facts->user) !== 1) {
            throw DomainRuleViolation::on('action', 'launchroom can only give a volume to an image that runs as a numeric user. Change the owner in the Dockerfile instead.');
        }

        return $this->redeploy->handle($instance, null, $user, $actor);
    }

    /**
     * Queues "Free space now" on the server named by the fix, if it ran this
     * deployment (its build or one of its replicas) and can do it.
     */
    private function freeDisk(Deployment $deployment, FailureFixData $fix, User $user): void
    {
        $server = $fix->server === null ? null : Server::query()
            ->where('team_id', $deployment->team_id)
            ->where('public_id', $fix->server)
            ->first();

        $ranHere = $server instanceof Server && (
            $deployment->build_server_id === $server->id
            || DaemonTask::query()->where('deployment_id', $deployment->id)->where('server_id', $server->id)->exists()
            || Placement::query()->where('deployment_id', $deployment->id)->where('server_id', $server->id)->exists()
        );

        if (! $server instanceof Server || ! $ranHere) {
            throw DomainRuleViolation::on('server', 'This deployment didn’t run on that server.');
        }

        // The same check as "Free space now" on the server page: cleaning a
        // server (other projects' rollback images, the build cache) is
        // server management, not a project setting (docs/09 R9).
        if (! Gate::forUser($user)->allows('update', $server)) {
            throw DomainRuleViolation::forbidden("Freeing space on {$server->name} needs an owner or admin. Ask one to use Free space now on the server’s page.");
        }

        // Feature and online checks, and an open cleanup is reused.
        $this->freeSpace->handle($server, $user);
    }
}
