<?php

declare(strict_types=1);

namespace App\Services\NodeStates;

use App\Data\Hibernation\HibernationReasonData;
use App\Data\Protocol\V1\HibernationGroupSpec;
use App\Data\Protocol\V1\RouteSpec;
use App\Data\Protocol\V1\WorkloadSpec;
use App\Data\Specs\EnvironmentSpec;
use App\Data\Specs\ServiceSpec;
use App\Enums\EnvironmentKind;
use App\Enums\Hibernation\HibernationMode;
use App\Enums\NodeStateField;
use App\Enums\ServiceKind;
use App\Models\Environment;
use App\Models\Placement;
use App\Models\Previews\PreviewSettings;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Services\Hibernation\HibernationEligibility;
use App\Support\Hibernation\WakeStages;
use App\Support\Protocol\Limits;
use Illuminate\Support\Facades\Log;

/**
 * NodeState `hibernation.groups` of one server (docs/24 §4.1, §5):
 *
 * - one `env_` group per preview environment whose previews hibernate (the
 *   project's setting, not turned off for it) and that may (every service
 *   on the one edge): every service with a workload here, databases
 *   included, in wake stages;
 * - one `sin_` group per service of a lasting environment with hibernation
 *   on that may hibernate in its mode (HibernationEligibility).
 *
 * A group the rendered state would make invalid (a member published on the
 * mesh, a route that also reaches something else) is left out with a
 * warning: those members stay awake. Servers without the feature get none.
 */
final readonly class HibernationGroups
{
    public function __construct(
        private HibernationEligibility $eligibility,
    ) {}

    /**
     * @param  iterable<Placement>  $placements  this server's placements (with serviceInstance.service, serviceInstance.environment.lastAppliedRevision)
     * @param  list<WorkloadSpec>  $workloads  the rendered workloads
     * @param  list<RouteSpec>  $routes  the rendered routes
     * @return list<HibernationGroupSpec>
     */
    public function for(Server $server, iterable $placements, array $workloads, array $routes): array
    {
        if (! FeatureGate::accepts($server, NodeStateField::Hibernation)) {
            return [];
        }

        $rendered = [];

        foreach ($workloads as $workload) {
            $rendered[$workload->id] = $workload;
        }

        /** @var array<int, ServiceInstance> $instances */
        $instances = [];

        foreach ($placements as $placement) {
            if (isset($rendered[$placement->workload_id])) {
                $instances[$placement->service_instance_id] = $placement->serviceInstance;
            }
        }

        $groups = [];
        /** @var array<int, list<ServiceInstance>> $previews */
        $previews = [];

        foreach ($instances as $instance) {
            if ($instance->environment->kind === EnvironmentKind::Preview) {
                $previews[$instance->environment_id][] = $instance;

                continue;
            }

            $mode = $instance->hibernationMode();

            if ($mode->isOn() && $this->eligibility->forInstance($instance)->allows($mode)) {
                $groups[] = new HibernationGroupSpec(
                    key: $instance->public_id,
                    environment: $instance->environment->public_id,
                    members: [['service' => $instance->service->public_id, 'stage' => 0]],
                    idleMinutes: $instance->hibernationIdleMinutes(),
                    wakeScreen: $mode === HibernationMode::WakeScreen,
                );
            }
        }

        foreach ($previews as $members) {
            $group = $this->preview($members[0]->environment, $members);

            if ($group instanceof HibernationGroupSpec) {
                $groups[] = $group;
            }
        }

        return array_slice($this->consistent($server, $groups, $workloads, $routes), 0, Limits::HIBERNATION_GROUPS);
    }

    /**
     * @param  list<ServiceInstance>  $members
     */
    private function preview(Environment $environment, array $members): ?HibernationGroupSpec
    {
        $settings = PreviewSettings::query()->where('project_id', $environment->project_id)->first() ?? new PreviewSettings;

        if (! $settings->hibernation_enabled || $environment->hibernation === 'off' || $this->eligibility->forPreview($environment) instanceof HibernationReasonData) {
            return null;
        }

        $members = array_slice($members, 0, Limits::HIBERNATION_MEMBERS);
        $stages = $this->stages($environment->lastAppliedRevision?->spec, $members);

        return new HibernationGroupSpec(
            key: $environment->public_id,
            environment: $environment->public_id,
            members: array_map(static fn (ServiceInstance $instance): array => ['service' => $instance->service->public_id, 'stage' => $stages[$instance->service->public_id] ?? 1], $members),
            idleMinutes: $settings->hibernation_idle_minutes,
            wakeScreen: $settings->hibernation_mode === HibernationMode::WakeScreen,
        );
    }

    /**
     * Databases first, then every member after what it connects to (docs/24 §4.1).
     *
     * @param  list<ServiceInstance>  $members
     * @return array<string, int> service public id => stage
     */
    private function stages(?EnvironmentSpec $spec, array $members): array
    {
        $graph = [];
        $bySlug = [];

        foreach ($members as $instance) {
            $bySlug[$instance->service->slug] = $instance->service->public_id;
        }

        foreach ($members as $instance) {
            $id = $instance->service->public_id;
            $service = $spec?->service($id);
            $needs = [];

            if ($service instanceof ServiceSpec) {
                foreach ($spec->variablesInPrecedence($service) as $variable) {
                    foreach ($variable->references as $reference) {
                        $scope = str_contains($reference, '.') ? explode('.', $reference, 2)[0] : null;

                        if ($scope !== null && isset($bySlug[$scope]) && $bySlug[$scope] !== $id) {
                            $needs[$bySlug[$scope]] = true;
                        }
                    }
                }

                foreach ($spec->connections as $connection) {
                    if ($connection->fromServiceId === $id && $connection->toServiceId !== $id) {
                        $needs[$connection->toServiceId] = true;
                    }
                }

                // A worker or cron runs the app's code: it needs what the app needs.
                if ($service->parentId !== null && ($parent = $spec->service($service->parentId)) instanceof ServiceSpec) {
                    foreach ($spec->variablesInPrecedence($parent) as $variable) {
                        foreach ($variable->references as $reference) {
                            $scope = str_contains($reference, '.') ? explode('.', $reference, 2)[0] : null;

                            if ($scope !== null && isset($bySlug[$scope]) && $bySlug[$scope] !== $id) {
                                $needs[$bySlug[$scope]] = true;
                            }
                        }
                    }
                }
            }

            $graph[$id] = ['database' => $instance->service->kind === ServiceKind::Database, 'needs' => array_keys($needs)];
        }

        return WakeStages::of($graph);
    }

    /**
     * Leaves out groups the protocol would refuse (docs/24 §4.1): a member
     * published on the mesh, or a route that reaches a member and anything
     * else. The dashboard never publishes a NodeState launchroomd refuses.
     *
     * @param  list<HibernationGroupSpec>  $groups
     * @param  list<WorkloadSpec>  $workloads
     * @param  list<RouteSpec>  $routes
     * @return list<HibernationGroupSpec>
     */
    private function consistent(Server $server, array $groups, array $workloads, array $routes): array
    {
        $groupOf = [];

        foreach ($groups as $group) {
            foreach ($group->members as $member) {
                $groupOf[$group->environment.'|'.$member['service']] = $group->key;
            }
        }

        $byWorkload = [];
        $refused = [];

        foreach ($workloads as $workload) {
            $key = $groupOf[$workload->environment.'|'.$workload->service] ?? null;

            if ($key === null) {
                continue;
            }

            $byWorkload[$workload->id] = $key;

            if ($workload->publishOnMesh !== null) {
                $refused[$key] = 'a member is published on the private mesh';
            }
        }

        foreach ($routes as $route) {
            $keys = [];
            $others = 0;

            foreach ($route->upstreams as $upstream) {
                $key = isset($upstream['workload']) ? ($byWorkload[$upstream['workload']] ?? null) : null;

                if ($key === null) {
                    $others++;
                } else {
                    $keys[$key] = true;
                }
            }

            if ($keys !== [] && ($others > 0 || count($keys) > 1)) {
                foreach (array_keys($keys) as $key) {
                    $refused[$key] = 'a route reaches a member and other upstreams';
                }
            }
        }

        if ($refused !== []) {
            Log::warning('Hibernation groups left out: they stay awake', ['server' => $server->public_id, 'groups' => $refused]);
        }

        return array_values(array_filter($groups, static fn (HibernationGroupSpec $group): bool => ! isset($refused[$group->key])));
    }
}
