<?php

declare(strict_types=1);

namespace App\Queries\Hibernation;

use App\Data\Hibernation\HibernatingServiceData;
use App\Data\Hibernation\HibernationRecommendationData;
use App\Data\Hibernation\ServerHibernationData;
use App\Enums\EnvironmentKind;
use App\Enums\Hibernation\HibernationState;
use App\Enums\WorkloadRole;
use App\Models\Hibernation\HibernationGroup;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Services\Hibernation\HibernationEligibility;
use App\Services\Hibernation\HibernationRecommendation;
use App\Support\Links;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Memory freed by hibernation (docs/24 §8.3, §13.5): per server, the groups
 * that sleep there with what each freed; per environment, the sum.
 */
final readonly class HibernationSummary
{
    /** At most this many services are checked for the server's recommendation line. */
    private const int RECOMMENDATION_CANDIDATES = 20;

    public function __construct(
        private HibernationEligibility $eligibility,
        private HibernationRecommendation $recommendation,
    ) {}

    public function forServer(Server $server): ?ServerHibernationData
    {
        $groups = HibernationGroup::query()
            ->where('server_id', $server->id)
            ->whereIn('state', [HibernationState::Asleep->value, HibernationState::Hibernating->value])
            ->with(['environment.project', 'serviceInstance.service', 'serviceInstance.environment.project'])
            ->orderByDesc('freed_mb')
            ->get();

        $services = [];

        foreach ($groups as $group) {
            $environment = $group->environment;
            $instance = $group->serviceInstance;

            $services[] = new HibernatingServiceData(
                name: $instance instanceof ServiceInstance ? $instance->service->name : $environment->name,
                project: $environment->project->name,
                environment: $environment->name,
                since: $group->since->toIso8601ZuluString(),
                freedMb: $group->freed_mb,
                href: $instance instanceof ServiceInstance ? Links::service($instance) : Links::environment($environment),
            );
        }

        [$recommendation, $href] = $this->recommendation($server);

        if ($services === [] && $recommendation === null) {
            return null;
        }

        return new ServerHibernationData(
            freedMb: array_sum(array_map(static fn (HibernatingServiceData $service): int => $service->freedMb, $services)),
            services: $services,
            recommendation: $recommendation,
            recommendationHref: $href,
        );
    }

    /**
     * Memory freed per environment, for the project list's summaries.
     *
     * @param  list<int>  $environmentIds
     * @return array<int, int> environment id => MB
     */
    public static function freedByEnvironment(array $environmentIds): array
    {
        if ($environmentIds === []) {
            return [];
        }

        /** @var array<int, int> */
        return HibernationGroup::query()
            ->whereIn('environment_id', $environmentIds)
            ->whereIn('state', [HibernationState::Asleep->value, HibernationState::Hibernating->value])
            ->groupBy('environment_id')
            ->selectRaw('environment_id, sum(freed_mb) as freed')
            ->pluck('freed', 'environment_id')
            ->map(static fn (mixed $mb): int => is_numeric($mb) ? (int) $mb : 0)
            ->all();
    }

    /**
     * The first lasting web service on this server that is a good fit
     * (HibernationRecommendation), as one line.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function recommendation(Server $server): array
    {
        $instances = ServiceInstance::query()
            ->whereIn('id', Placement::query()->select('service_instance_id')->where('server_id', $server->id)->where('role', WorkloadRole::Serving->value))
            ->whereNull('removed_at')
            ->whereNull('hibernation_mode')
            ->whereNull('stopped_at')
            ->whereHas('environment', static fn (Builder $query) => $query->where('kind', '!=', EnvironmentKind::Preview->value))
            ->whereHas('service', static fn ($query) => $query->whereIn('kind', ['app', 'image']))
            ->with(['service', 'environment.project', 'environment.lastAppliedRevision', 'activeDeployment.revision'])
            ->orderBy('id')
            ->limit(self::RECOMMENDATION_CANDIDATES)
            ->get();

        foreach ($instances as $instance) {
            $found = $this->recommendation->for($instance, $this->eligibility->forInstance($instance));

            if ($found instanceof HibernationRecommendationData) {
                return [$found->text, Links::serviceSettings($instance, 'hibernation')];
            }
        }

        return [null, null];
    }
}
