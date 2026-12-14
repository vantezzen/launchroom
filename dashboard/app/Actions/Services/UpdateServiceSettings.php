<?php

declare(strict_types=1);

namespace App\Actions\Services;

use App\Actions\Scaling\AddNextCache;
use App\Data\Services\ConfigFile;
use App\Data\Services\CronRequest;
use App\Data\Services\DeploySettings;
use App\Data\Services\ScheduleSettings;
use App\Data\Services\UpdateServiceSettingsData;
use App\Enums\ServiceKind;
use App\Events\CanvasChanged;
use App\Exceptions\DomainRuleViolation;
use App\Jobs\PlanServiceJob;
use App\Models\ServiceInstance;
use App\Models\Volume;
use App\Models\VolumeMount;
use App\Services\Deployments\PlacementConstraints;
use App\Services\Dockerfiles\GeneratedDockerfiles;
use App\Support\Cron\CronGrammar;
use App\Support\Cron\CronRequestRules;
use App\Support\Services\ConfigFileRules;
use App\Support\Services\RuntimeOptionRules;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelData\Optional;

/**
 * Edits a service instance's settings. The edit is staged: it goes live with
 * the next Deploy (docs/06 §4). A Next.js app going above one replica also
 * gets its shared cache node and connection (AddNextCache, D155).
 */
final readonly class UpdateServiceSettings
{
    public function __construct(
        private PlacementConstraints $constraints,
        private GeneratedDockerfiles $generated,
        private AddNextCache $nextCache,
    ) {}

    public function handle(ServiceInstance $instance, UpdateServiceSettingsData $data): ServiceInstance
    {
        return DB::transaction(function () use ($instance, $data): ServiceInstance {
            $instance = ServiceInstance::query()->whereKey($instance->id)->with('service')->lockForUpdate()->firstOrFail();
            $replicasBefore = $instance->scaling->replicas;

            if (! $data->scaling instanceof Optional && $instance->service->kind->isStateful() && $data->scaling->replicas > 1) {
                throw DomainRuleViolation::on('scaling.replicas', 'Databases run a single replica: two instances can\'t share one data directory.');
            }

            if (! $data->deploy instanceof Optional && $data->deploy->schedule instanceof ScheduleSettings) {
                $this->checkSchedule($instance->service->kind, $data->deploy->schedule);
            }

            if (! $data->deploy instanceof Optional && $data->deploy->privatePorts !== []) {
                $this->checkPrivatePorts($instance, $data->deploy);
            }

            if (! $data->deploy instanceof Optional && $data->deploy->files !== []) {
                $this->checkFiles($instance, $data->deploy->files);
            }

            if (! $data->deploy instanceof Optional || ! $data->scaling instanceof Optional) {
                $this->checkRuntimeOptions(
                    $instance,
                    $data->deploy instanceof Optional ? $instance->deploy : $data->deploy,
                    $data->scaling instanceof Optional ? $instance->scaling->memoryMb : $data->scaling->memoryMb,
                    $data->scaling instanceof Optional ? 'deploy' : 'scaling.memoryMb',
                );
            }

            // A generated Dockerfile (docs/20 §5) only from a verified run of this service.
            if (! $data->build instanceof Optional && $data->build->generatedDockerfile !== null && $data->build->generatedDockerfile !== $instance->build->generatedDockerfile) {
                $this->generated->contentFor($instance->team_id, $instance->service->public_id, $data->build->generatedDockerfile);
            }

            if (! $data->scaling instanceof Optional) {
                // Label grammar, known servers, and at least one server satisfying them.
                $data->scaling = $this->constraints->validate($instance, $data->scaling);
            }

            $instance->forceFill(array_filter([
                'build' => $data->build,
                'deploy' => $data->deploy,
                'scaling' => $data->scaling,
                'enabled' => $data->enabled,
                'branch_override' => $data->branchOverride,
            ], static fn (mixed $value): bool => ! $value instanceof Optional));

            // Build inputs changed: refresh the plan preview (docs/04 §4).
            $replan = $instance->isDirty(['build', 'branch_override']) && $instance->service->kind === ServiceKind::App;
            $instance->save();

            if ($replan) {
                dispatch(new PlanServiceJob($instance->id))->afterCommit();
            }

            // A Next.js app going above one replica gets its shared cache in
            // the same staged change (D155).
            if ($instance->service->kind === ServiceKind::App && $replicasBefore <= 1 && $instance->scaling->replicas > 1) {
                $this->nextCache->handle($instance);
            }

            CanvasChanged::forInstance($instance);

            return $instance;
        });
    }

    /**
     * Private ports (D137): app and image services only, each once and
     * never the main port.
     */
    private function checkPrivatePorts(ServiceInstance $instance, DeploySettings $deploy): void
    {
        if (! $instance->service->kind->isWeb()) {
            throw DomainRuleViolation::on('deploy.privatePorts', 'Only app and image services have private ports.');
        }

        if ($deploy->port !== null && in_array($deploy->port, $deploy->privatePorts, true)) {
            throw DomainRuleViolation::on('deploy.privatePorts', "Port {$deploy->port} is already the service’s port.");
        }
    }

    /**
     * Config files (D65): the rules launchroomd enforces, never into a
     * volume of the instance; managed databases configure themselves.
     *
     * @param  list<ConfigFile>  $files
     */
    private function checkFiles(ServiceInstance $instance, array $files): void
    {
        if ($instance->service->kind->isManaged()) {
            throw DomainRuleViolation::on('deploy.files', 'Managed databases and Bucket services have no config files: launchroom configures the engine.');
        }

        /** @var list<string> $mounts */
        $mounts = [
            ...Volume::query()->where('service_instance_id', $instance->id)->whereNull('removed_at')->pluck('mount_path')->all(),
            // Shared volumes it mounts (D73).
            ...VolumeMount::query()->where('service_instance_id', $instance->id)->pluck('mount_path')->all(),
        ];
        $errors = ConfigFileRules::errors($files, $mounts);

        if ($errors !== []) {
            throw DomainRuleViolation::on('deploy.files', $errors[0]);
        }
    }

    /**
     * Shared memory, in-memory folders and the user (D130): within the
     * memory limit together, never on a volume. A managed database may get
     * more shared memory (larger Postgres needs it) but keeps its own user
     * and folders. A memory change that would leave them too big is refused
     * on the memory field.
     */
    private function checkRuntimeOptions(ServiceInstance $instance, DeploySettings $deploy, int $memoryMb, string $field): void
    {
        if ($deploy->shmSizeMb === null && $deploy->tmpfs === [] && $deploy->user === null) {
            return;
        }

        if ($instance->service->kind->isManaged() && ($deploy->tmpfs !== [] || $deploy->user !== null)) {
            throw DomainRuleViolation::on('deploy.'.($deploy->user !== null ? 'user' : 'tmpfs'), 'Managed databases run as the engine’s own user and keep their data on their volume.');
        }

        /** @var list<string> $mounts */
        $mounts = [
            ...Volume::query()->where('service_instance_id', $instance->id)->whereNull('removed_at')->pluck('mount_path')->all(),
            ...VolumeMount::query()->where('service_instance_id', $instance->id)->pluck('mount_path')->all(),
        ];
        $errors = RuntimeOptionRules::errors($deploy->shmSizeMb, $deploy->tmpfs, $deploy->user, $memoryMb, $mounts);

        if ($errors !== []) {
            $key = array_key_first($errors);

            throw DomainRuleViolation::on($field === 'deploy' ? "deploy.{$key}" : $field, $errors[$key]);
        }
    }

    /**
     * Every entry point (settings, API, launchroom.json) goes through here:
     * the same grammar launchroomd enforces (docs/04 §1).
     */
    private function checkSchedule(ServiceKind $kind, ScheduleSettings $schedule): void
    {
        if ($kind !== ServiceKind::Cron) {
            throw DomainRuleViolation::on('deploy.schedule', 'Only cron services run on a schedule.');
        }

        if (($problem = CronGrammar::error($schedule->cron)) !== null) {
            throw DomainRuleViolation::on('deploy.schedule.cron', $problem);
        }

        if (($problem = CronGrammar::timeZoneError($schedule->timeZone)) !== null) {
            throw DomainRuleViolation::on('deploy.schedule.timeZone', $problem);
        }

        if ($schedule->timeoutSeconds !== null && ($schedule->timeoutSeconds < ScheduleSettings::MIN_TIMEOUT_SECONDS || $schedule->timeoutSeconds > ScheduleSettings::MAX_TIMEOUT_SECONDS)) {
            throw DomainRuleViolation::on('deploy.schedule.timeoutSeconds', 'Use a timeout from 1 minute to 24 hours, or none.');
        }

        if ($schedule->request instanceof CronRequest && ($errors = CronRequestRules::errors($schedule->request)) !== []) {
            $key = array_key_first($errors);

            throw DomainRuleViolation::on("deploy.schedule.request.{$key}", $errors[$key]);
        }
    }
}
