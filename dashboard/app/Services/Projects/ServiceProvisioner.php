<?php

declare(strict_types=1);

namespace App\Services\Projects;

use App\Data\Services\BucketSource;
use App\Data\Services\BuildSettings;
use App\Data\Services\DatabaseSource;
use App\Data\Services\DeploySettings;
use App\Data\Services\HealthcheckSettings;
use App\Data\Services\ScalingSettings;
use App\Data\Variables\VariableTargetRow;
use App\Drivers\DatabaseEngines\DatabaseEngineDriver;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Drivers\StorageEngines\StorageEngineDriver;
use App\Drivers\StorageEngines\StorageEngines;
use App\Enums\DomainKind;
use App\Enums\EnvironmentKind;
use App\Enums\PreviewStrategy;
use App\Enums\Security\WafExclusionOrigin;
use App\Enums\ServiceKind;
use App\Models\Domain;
use App\Models\Environment;
use App\Models\Security\WafExclusion;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Models\Volume;
use App\Services\Buckets\BucketBackings;
use App\Services\Domains\GeneratedDomains;
use App\Services\Storage\StorageChoices;
use App\Services\Variables\VariableStore;
use App\Support\NextCache\NextCache;

/**
 * Creates a service's instance in one environment with everything it needs
 * there: settings (defaults per kind, or copied from a template instance),
 * the engine's volume and per-environment generated credentials for
 * databases (docs/06 §3.1: generated once per environment), and a generated
 * domain for app services and image services with a port (docs/05 §5), and
 * the firewall exceptions a template brought (D137). A Bucket service's
 * files live on the server unless a preview's base opted in to sharing
 * its provider (D150). Callers own the
 * transaction and authorization.
 */
final readonly class ServiceProvisioner
{
    public function __construct(
        private DatabaseEngines $engines,
        private StorageEngines $storage,
        private VariableStore $variables,
        private GeneratedDomains $domains,
        private BucketBackings $backings,
        private StorageChoices $storageChoices,
    ) {}

    public function provision(Service $service, Environment $environment, ?ServiceInstance $template = null, ?DeploySettings $deploy = null, ?User $actor = null, ?string $storage = null): ServiceInstance
    {
        $environment->loadMissing('project');
        $project = $environment->project;
        $source = $service->source;
        $database = $source instanceof DatabaseSource ? $source : null;
        $driver = $database instanceof DatabaseSource ? $this->engines->for($database->engine) : null;
        $bucket = $source instanceof BucketSource ? $this->storage->for($source->engine) : null;

        $deploy = $template->deploy ?? $deploy ?? match (true) {
            $driver instanceof DatabaseEngineDriver => new DeploySettings(
                port: $driver->port(),
                startCommand: $this->engines->startCommand($database),
                healthcheck: $driver->health(),
            ),
            $bucket instanceof StorageEngineDriver => new DeploySettings(
                port: $bucket->port(),
                startCommand: $bucket->args(),
                healthcheck: $bucket->health(),
            ),
            $service->kind->requiresParent() => new DeploySettings(healthcheck: HealthcheckSettings::none()),
            default => new DeploySettings,
        };

        // A preview's Next.js cache is half the size of its base's (D155).
        $previewCache = $database?->isCache() === true && $environment->kind === EnvironmentKind::Preview;

        if ($previewCache) {
            $deploy = DeploySettings::from([...$deploy->toArray(), 'startCommand' => $this->engines->startCommand($database, preview: true)]);
        }

        $instance = ServiceInstance::query()->create([
            'team_id' => $service->team_id,
            'environment_id' => $environment->id,
            'service_id' => $service->id,
            'build' => new BuildSettings,
            // A cache (D155) needs its 64 MB and Valkey's own memory, not an app's 512 MB.
            'scaling' => $database?->isCache() === true ? new ScalingSettings(cpus: NextCache::CPUS, memoryMb: NextCache::CONTAINER_MEMORY_MB) : new ScalingSettings,
            ...($template?->copyableSettings() ?? []),
            ...($previewCache ? ['scaling' => ScalingSettings::from([...($template->scaling ?? new ScalingSettings(cpus: NextCache::CPUS))->toArray(), 'memoryMb' => NextCache::PREVIEW_CONTAINER_MEMORY_MB])] : []),
            'deploy' => $deploy,
            'preview_strategy' => $template->preview_strategy ?? ($service->kind->isStateful() ? PreviewStrategy::NewEmpty : null),
        ]);

        $managed = match (true) {
            $driver instanceof DatabaseEngineDriver => ['mount' => $driver->volumeMountPath($database->version), 'variables' => $driver->variables()],
            $bucket instanceof StorageEngineDriver => ['mount' => $bucket->volumeMountPath(), 'variables' => $bucket->variables()],
            default => null,
        };

        if ($managed !== null) {
            Volume::query()->create([
                'team_id' => $service->team_id,
                'service_instance_id' => $instance->id,
                'mount_path' => $managed['mount'],
                ...$this->storageChoices->columns($service->team_id, $storage, $service->kind),
            ]);

            $target = [VariableTargetRow::environment($environment->id)];

            $this->variables->write($project, function () use ($managed, $project, $service, $target, $actor): void {
                foreach ($managed['variables'] as $variable) {
                    $this->variables->create($project, $service, $variable->key, $variable->value, $variable->type, $target, actor: $actor);
                }
            });
        }

        // A preview of an environment whose files live at a provider gets its
        // own bucket on the server, unless previews opted in (D150).
        if ($bucket instanceof StorageEngineDriver && $template instanceof ServiceInstance) {
            $this->backings->inherit($template, $instance, $environment, $actor);
        }

        // Firewall exceptions a template brought (D137) belong to the service:
        // a new environment or preview copied from another keeps them.
        // Exceptions people added stay with their environment.
        if ($template instanceof ServiceInstance) {
            foreach (WafExclusion::query()->where('service_instance_id', $template->id)->where('origin', WafExclusionOrigin::Template->value)->orderBy('id')->get() as $exclusion) {
                WafExclusion::query()->create([
                    'team_id' => $service->team_id,
                    'service_instance_id' => $instance->id,
                    'rule_id' => $exclusion->rule_id,
                    'path_prefix' => $exclusion->path_prefix,
                    'target' => $exclusion->target,
                    'note' => $exclusion->note,
                    'created_by' => $exclusion->created_by,
                    'origin' => WafExclusionOrigin::Template,
                ]);
            }
        }

        // Built apps usually learn their port from the build (docs/04 §13), so
        // they always get a domain; image services only with a port.
        // A Bucket service is private until someone adds a domain (D144).
        if ($service->kind->isWeb() && $service->kind !== ServiceKind::Bucket && ($deploy->port !== null || $service->kind === ServiceKind::App)) {
            $hostname = $this->domains->hostnameFor($service, $environment, $project);

            if ($hostname !== null) {
                Domain::query()->create([
                    'team_id' => $service->team_id,
                    'service_instance_id' => $instance->id,
                    'hostname' => $hostname,
                    'kind' => DomainKind::Generated,
                ]);
            }
        }

        return $instance;
    }
}
