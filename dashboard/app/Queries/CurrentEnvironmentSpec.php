<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Protocol\V1\PhpExtension;
use App\Data\Services\DatabaseSource;
use App\Data\Services\ExternalSource;
use App\Data\Services\ServiceSources;
use App\Data\Specs\BucketBackingSpec;
use App\Data\Specs\ConnectionSpec;
use App\Data\Specs\DomainSpec;
use App\Data\Specs\EnvironmentMetaSpec;
use App\Data\Specs\EnvironmentSpec;
use App\Data\Specs\ServiceSpec;
use App\Data\Specs\VariableSpec;
use App\Data\Specs\VolumeSpec;
use App\Data\Variables\VariableTargetRow;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\ConnectionStyle;
use App\Enums\DatabaseEngine;
use App\Enums\EnvironmentKind;
use App\Enums\PreviewStrategy;
use App\Enums\ServiceKind;
use App\Enums\VariableLayer;
use App\Enums\VariableType;
use App\Models\Buckets\BucketBacking;
use App\Models\Connection;
use App\Models\Domain;
use App\Models\Environment;
use App\Models\ServiceInstance;
use App\Models\Variable;
use App\Models\Volume;
use App\Models\VolumeMount;
use App\Support\Builds\PhpExtensions;
use App\Support\Variables\VariableTargeting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Snapshots an environment's current intent (docs/06 §4: "intent tables are
 * the draft") as an EnvironmentSpec. A fixed number of queries regardless of
 * the number of services (no N+1). `$stagedRemoval` keeps one service whose
 * removal is staged in the snapshot, for read views of it (RouteScope).
 */
final readonly class CurrentEnvironmentSpec
{
    private const array INSTANCE_RELATIONS = ['service', 'domains', 'volumes', 'volumeMounts.volume'];

    private const array VARIABLE_RELATIONS = ['targets', 'usedBy:services.id', 'connection:id,public_id,to_service_id'];

    private const array CONNECTION_RELATIONS = ['from:id,public_id', 'to:id,public_id'];

    public function __construct(
        private DatabaseEngines $engines,
    ) {}

    public function get(Environment $environment, ?ServiceInstance $stagedRemoval = null): EnvironmentSpec
    {
        $environment->loadMissing('project');

        $instances = ServiceInstance::query()
            ->where('environment_id', $environment->id)
            ->where(static function (Builder $query) use ($stagedRemoval): void {
                $query->whereNull('removed_at');

                if ($stagedRemoval instanceof ServiceInstance) {
                    $query->orWhere('id', $stagedRemoval->id);
                }
            })
            ->with(self::INSTANCE_RELATIONS)
            ->get();
        $serviceIds = $instances->pluck('service_id')->all();

        $variables = Variable::query()
            ->where('project_id', $environment->project_id)
            ->with(self::VARIABLE_RELATIONS)
            ->orderBy('id')
            ->get();

        $connections = Connection::query()
            ->where('project_id', $environment->project_id)
            ->whereIn('from_service_id', $serviceIds)
            ->whereIn('to_service_id', $serviceIds)
            ->with(self::CONNECTION_RELATIONS)
            ->get();

        return $this->build($environment, $instances, $variables, $connections, $this->backings($instances));
    }

    /**
     * The same for several environments, in a fixed number of queries
     * regardless of how many there are (the projects list).
     *
     * @param  EloquentCollection<int, Environment>  $environments
     * @return array<int, EnvironmentSpec> environment id => spec
     */
    public function many(EloquentCollection $environments): array
    {
        $environments->loadMissing('project');
        $projectIds = $environments->pluck('project_id')->unique()->values()->all();

        $instances = ServiceInstance::query()
            ->whereIn('environment_id', $environments->modelKeys())
            ->whereNull('removed_at')
            ->with(self::INSTANCE_RELATIONS)
            ->get();
        $backings = $this->backings($instances);
        $variables = Variable::query()->whereIn('project_id', $projectIds)->with(self::VARIABLE_RELATIONS)->orderBy('id')->get();
        $connections = Connection::query()->whereIn('project_id', $projectIds)->with(self::CONNECTION_RELATIONS)->get();
        $specs = [];

        foreach ($environments as $environment) {
            $own = $instances->where('environment_id', $environment->id);
            $serviceIds = $own->pluck('service_id')->all();

            $specs[$environment->id] = $this->build(
                $environment,
                $own,
                $variables->where('project_id', $environment->project_id),
                $connections->whereIn('from_service_id', $serviceIds)->whereIn('to_service_id', $serviceIds),
                $backings,
            );
        }

        return $specs;
    }

    /**
     * @param  EloquentCollection<int, ServiceInstance>  $instances
     * @param  EloquentCollection<int, Variable>  $variables  of the project, by id
     * @param  EloquentCollection<int, Connection>  $connections  between these instances' services
     * @param  array<int, BucketBackingSpec>  $backings  instance id => backing
     */
    private function build(Environment $environment, EloquentCollection $instances, EloquentCollection $variables, EloquentCollection $connections, array $backings): EnvironmentSpec
    {
        $project = $environment->project;
        // The branch of a preview environment (branch-targeted variables).
        $branch = $environment->kind === EnvironmentKind::Preview ? $environment->pr_head_ref : null;

        /** @var array<int, ServiceInstance> $byServiceId */
        $byServiceId = $instances->keyBy('service_id')->all();
        $owners = $instances->keyBy('id');
        $connections = $connections->keyBy('id');

        $serviceVariables = [];
        $connectionVariables = [];
        $sharedVariables = [];
        $usages = [];

        foreach ($variables as $variable) {
            $spec = $this->variableSpec($variable, $environment, $branch);

            if ($variable->connection_id !== null) {
                // Connection-owned variables apply wherever the connection exists (docs/06 §3.2).
                if ($variable->service_id !== null && $connections->has($variable->connection_id)) {
                    $connectionVariables[$variable->service_id][$variable->public_id] = $this->connectionVariableSpec($variable);
                }

                continue;
            }

            if (! $spec instanceof VariableSpec) {
                continue;
            }

            if ($variable->service_id === null) {
                $sharedVariables[$variable->public_id] = $spec;

                foreach ($variable->usedBy as $service) {
                    $usages[$service->id][] = $variable->public_id;
                }
            } else {
                $serviceVariables[$variable->service_id][$variable->public_id] = $spec;
            }
        }

        // An external service without values here (D159): its connections
        // inject nothing in this environment (a preview it is left out of),
        // instead of failing the deploy. Rows people wrote themselves that
        // reference it still fail loudly.
        foreach ($connections as $connection) {
            $target = $byServiceId[$connection->to_service_id] ?? null;

            if ($target !== null && $target->service->kind === ServiceKind::External && ($serviceVariables[$connection->to_service_id] ?? []) === []) {
                foreach ($connectionVariables[$connection->from_service_id] ?? [] as $id => $spec) {
                    if ($spec->connectionId === $connection->public_id) {
                        unset($connectionVariables[$connection->from_service_id][$id]);
                    }
                }
            }
        }

        $phpExtensions = $this->phpExtensions($byServiceId, $connections);
        $services = [];

        foreach ($byServiceId as $serviceId => $instance) {
            $service = $instance->service;
            $parent = $service->parent_service_id === null ? null : ($byServiceId[$service->parent_service_id] ?? null)?->service;

            $domains = [];

            foreach ($instance->domains->sortBy('hostname') as $domain) {
                /** @var Domain $domain */
                $domains[$domain->hostname] = DomainSpec::fromDomain($domain);
            }

            $volumes = [];

            foreach ($instance->volumes->sortBy('public_id') as $volume) {
                /** @var Volume $volume */
                $volumes[$volume->public_id] = new VolumeSpec($volume->public_id, $volume->mount_path);
            }

            // Volumes of other services it mounts too (D73): only while the
            // owner and its volume are part of this environment's intent.

            foreach ($instance->volumeMounts->sortBy(static fn (VolumeMount $mount): string => $mount->volume->public_id) as $mount) {
                /** @var VolumeMount $mount */
                $owner = $owners->get($mount->volume->service_instance_id);

                if ($mount->volume->removed_at === null && $owner instanceof ServiceInstance && $owner->id !== $instance->id) {
                    $volumes[$mount->volume->public_id] = new VolumeSpec($mount->volume->public_id, $mount->mount_path, $owner->service->public_id);
                }
            }

            $own = $serviceVariables[$serviceId] ?? [];
            $owned = $connectionVariables[$serviceId] ?? [];
            $shared = $usages[$serviceId] ?? [];
            ksort($own);
            ksort($owned);
            sort($shared);

            $services[$service->public_id] = new ServiceSpec(
                id: $service->public_id,
                instanceId: $instance->public_id,
                slug: $service->slug,
                name: $service->name,
                kind: $service->kind,
                parentId: $parent?->public_id,
                // A database at its own major version after an upgrade here (D148).
                source: ServiceSources::toArray($instance->databaseSource() ?? $service->source),
                icon: $service->icon,
                enabled: $instance->enabled,
                branchOverride: $instance->branch_override,
                build: $instance->build,
                deploy: $instance->deploy,
                scaling: $instance->scaling,
                variables: $own,
                connectionVariables: $owned,
                sharedVariableIds: $shared,
                domains: $domains,
                volumes: $volumes,
                phpExtensions: $phpExtensions[$serviceId] ?? [],
                backing: $backings[$instance->id] ?? null,
            );
        }

        ksort($services);
        ksort($sharedVariables);

        $connectionSpecs = [];

        foreach ($connections as $connection) {
            /** @var Connection $connection */
            $connectionSpecs[$connection->public_id] = new ConnectionSpec($connection->public_id, $connection->from->public_id, $connection->to->public_id, $connection->mode, $connection->style);
        }

        ksort($connectionSpecs);

        // Previews: stateful services set to "share base instance" resolve to
        // the base environment's instance (docs/06 §5). Never for fork
        // previews (docs/09 R20): they get neither the base's credentials nor
        // its network.
        $sharedServices = [];

        if ($environment->kind === EnvironmentKind::Preview && $environment->base_environment_id !== null && ! $environment->secrets_withheld) {
            $basePublicId = Environment::query()->whereKey($environment->base_environment_id)->value('public_id');

            foreach ($byServiceId as $instance) {
                if (is_string($basePublicId) && $instance->preview_strategy === PreviewStrategy::Share && $instance->service->kind->isStateful()) {
                    $sharedServices[$instance->service->public_id] = $basePublicId;
                }
            }

            ksort($sharedServices);
        }

        return new EnvironmentSpec(
            environment: new EnvironmentMetaSpec(
                id: $environment->public_id,
                slug: $environment->slug,
                name: $environment->name,
                kind: $environment->kind,
                projectId: $project->public_id,
                projectSlug: $project->slug,
                triggers: $environment->triggers,
                branch: $branch,
            ),
            services: $services,
            connections: $connectionSpecs,
            sharedVariables: $sharedVariables,
            sharedServices: $sharedServices,
        );
    }

    /**
     * The PHP database drivers each PHP app's build adds (docs/04 §3.1): one
     * per engine it, or one of its processes (which run its image), is
     * connected to. A service counts as a PHP app when its last plan detected
     * Railpack's PHP provider or one of its connections uses Laravel names.
     *
     * @param  array<int, ServiceInstance>  $byServiceId
     * @param  Collection<int, Connection>  $connections
     * @return array<int, list<PhpExtension>> keyed by service id
     */
    private function phpExtensions(array $byServiceId, Collection $connections): array
    {
        /** @var array<int, list<DatabaseEngine>> $engines */
        $engines = [];
        $laravel = [];

        foreach ($connections as $connection) {
            $from = $byServiceId[$connection->from_service_id] ?? null;
            $to = $byServiceId[$connection->to_service_id] ?? null;

            if ($from === null || $to === null) {
                continue;
            }

            $app = $from->service->parent_service_id ?? $from->service_id;

            if ($to->service->source instanceof DatabaseSource) {
                $engines[$app][] = $to->service->source->engine;
            }

            // A database at a provider needs the same driver (D159).
            $external = $to->service->source instanceof ExternalSource ? $to->service->source->definition()->engine() : null;

            if ($external instanceof DatabaseEngine) {
                $engines[$app][] = $external;
            }

            if ($connection->style === ConnectionStyle::Laravel) {
                $laravel[$app] = true;
            }
        }

        $extensions = [];

        foreach ($engines as $app => $list) {
            $instance = $byServiceId[$app] ?? null;
            $kind = $instance?->service->kind;

            if ($instance === null || $kind === null || ! $kind->isBuilt() || $kind->requiresParent()) {
                continue;
            }

            if (isset($laravel[$app]) || $this->detectedPhp($instance)) {
                $extensions[$app] = PhpExtensions::forEngines($this->engines, $list);
            }
        }

        return $extensions;
    }

    private function detectedPhp(ServiceInstance $instance): bool
    {
        return $instance->plan?->summary?->provider === 'php';
    }

    private function variableSpec(Variable $variable, Environment $environment, ?string $branch): ?VariableSpec
    {
        $targets = array_values($variable->targets->map(VariableTargetRow::of(...))->all());

        $layer = VariableTargeting::layer($targets, $environment->id, $environment->kind, $branch);

        if (! $layer instanceof VariableLayer) {
            return null;
        }

        // Fork previews get no secrets (docs/09 R20): every secret not created
        // for this very environment (its own generated database credentials)
        // resolves to an empty value.
        $withheld = $environment->secrets_withheld
            && $variable->type === VariableType::Secret
            && ! array_any($targets, static fn (VariableTargetRow $target): bool => $target->environmentId === $environment->id);

        return $this->toSpec($variable, $layer, $withheld);
    }

    /**
     * Bucket services whose apps use a provider here (D150), one query and
     * only when the environment has a Bucket service.
     *
     * @param  EloquentCollection<int, ServiceInstance>  $instances
     * @return array<int, BucketBackingSpec> instance id => backing
     */
    private function backings(EloquentCollection $instances): array
    {
        $buckets = $instances->filter(static fn (ServiceInstance $instance): bool => $instance->service->kind === ServiceKind::Bucket);

        if ($buckets->isEmpty()) {
            return [];
        }

        $out = [];

        foreach (BucketBacking::query()->whereIn('service_instance_id', $buckets->modelKeys())->get() as $backing) {
            if (! $backing->status->appsUseProvider()) {
                continue;
            }

            $map = $backing->buckets;
            ksort($map);
            $out[$backing->service_instance_id] = new BucketBackingSpec(
                provider: $backing->provider,
                endpoint: $backing->endpoint,
                region: $backing->region,
                pathStyle: $backing->path_style,
                buckets: $map,
                returning: $backing->status->runsOnServer(),
            );
        }

        return $out;
    }

    private function connectionVariableSpec(Variable $variable): VariableSpec
    {
        return $this->toSpec($variable, VariableLayer::Environment);
    }

    private function toSpec(Variable $variable, VariableLayer $layer, bool $withheld = false): VariableSpec
    {
        return new VariableSpec(
            id: $variable->public_id,
            key: $variable->key,
            type: $variable->type,
            version: $variable->version,
            exposure: $variable->exposure(),
            ciphertext: $variable->value,
            layer: $layer,
            generated: $variable->generated,
            references: $variable->references,
            connectionId: $variable->connection?->public_id,
            withheld: $withheld,
        );
    }
}
