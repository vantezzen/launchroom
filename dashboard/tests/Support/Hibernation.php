<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Actions\Servers\RecordReport;
use App\Actions\Servers\RenderNodeState;
use App\Data\Protocol\V1\Report;
use App\Enums\DaemonFeature;
use App\Enums\Hibernation\HibernationState;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Hibernation\HibernationGroup;
use App\Models\Placement;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceInstance;
use Carbon\CarbonImmutable;

/**
 * Builders for hibernation tests (D115, docs/24): servers that announce the
 * feature, groups as a server reported them, reports with the hibernation
 * fields, start samples and build facts.
 */
final class Hibernation
{
    private static int $seq = 0;

    /** Every feature this dashboard knows, `hibernation` included. */
    public static function supports(Server $server, bool $hibernation = true): Server
    {
        $features = array_map(static fn (DaemonFeature $feature): string => $feature->value, DaemonFeature::cases());

        $server->forceFill(['daemon_features' => $hibernation ? $features : array_values(array_diff($features, [DaemonFeature::Hibernation->value]))])->save();

        return $server->refresh();
    }

    /** A deployed world whose server can hibernate. */
    public static function world(): DeploymentUi
    {
        $world = DeploymentUi::make();
        self::supports($world->server);

        return $world;
    }

    public static function instance(DeploymentUi $world, ?Service $service = null, ?Environment $environment = null): ServiceInstance
    {
        return ServiceInstance::query()
            ->where('environment_id', ($environment ?? $world->production)->id)
            ->where('service_id', ($service ?? $world->web)->id)
            ->sole();
    }

    public static function placement(ServiceInstance $instance): Placement
    {
        return Placement::query()->where('service_instance_id', $instance->id)->where('deployment_id', $instance->refresh()->active_deployment_id)->orderBy('slot')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function group(Server $server, ServiceInstance|Environment $owner, HibernationState $state = HibernationState::Asleep, array $attributes = []): HibernationGroup
    {
        $instance = $owner instanceof ServiceInstance ? $owner : null;

        return HibernationGroup::query()->create([
            'team_id' => $server->team_id,
            'server_id' => $server->id,
            'key' => $owner->public_id,
            'environment_id' => $instance instanceof ServiceInstance ? $instance->environment_id : $owner->id,
            'service_instance_id' => $instance?->id,
            'state' => $state,
            'since' => now()->subMinutes(10),
            'freed_mb' => 180,
            ...$attributes,
        ]);
    }

    /**
     * A full report like Projects::report, with Report.hibernation and
     * Report.hibernationEvents.
     *
     * @param  list<array<string, mixed>>|null  $groups
     * @param  list<array<string, mixed>>  $hibernationEvents
     * @param  array<string, string>  $phases  workload id => phase
     * @param  list<array<string, mixed>>  $events  Report.events
     */
    public static function report(Server $server, ?array $groups = [], array $hibernationEvents = [], array $phases = [], array $events = [], ?int $seq = null): void
    {
        $server->refresh();
        self::$seq++;

        $workloads = Placement::query()->where('server_id', $server->id)->orderBy('id')->get()->map(static fn (Placement $placement): array => [
            'id' => $placement->workload_id,
            'phase' => $phases[$placement->workload_id] ?? 'healthy',
            // Newer than what the placement holds, whatever earlier reports said.
            'observedAt' => CarbonImmutable::parse(max(now()->addMilliseconds(self::$seq), $placement->observed_at?->addMillisecond() ?? now()))->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'restartCount' => 0,
        ])->values()->all();

        resolve(RecordReport::class)->handle($server, Report::validateAndCreate([
            'apiVersion' => 'launchroom.vantezzen.io/v1',
            'kind' => 'Report',
            'serverId' => $server->public_id,
            'observedAt' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'seq' => $seq ?? (int) (microtime(true) * 1_000_000) + self::$seq,
            'full' => $seq === null,
            'appliedVersion' => $server->desired_version,
            'workloads' => $workloads,
            ...($groups === null || $groups === [] ? [] : ['hibernation' => $groups]),
            ...($hibernationEvents === [] ? [] : ['hibernationEvents' => $hibernationEvents]),
            ...($events === [] ? [] : ['events' => $events]),
        ]));
    }

    public static function time(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * Puts in-process schedulers into the live deployment's build summary.
     *
     * @param  list<array{library: string, source?: string}>  $schedulers
     */
    public static function schedulers(ServiceInstance $instance, array $schedulers): void
    {
        $deployment = Deployment::query()->whereKey($instance->refresh()->active_deployment_id)->firstOrFail();
        $plan = $deployment->plan?->toArray() ?? [];
        $plan['summary'] = [...($plan['summary'] ?? ['builder' => 'railpack', 'builderReason' => 'preset']), 'schedulers' => $schedulers];
        $deployment->forceFill(['plan' => $plan])->save();
    }

    public static function render(Server $server): array
    {
        resolve(RenderNodeState::class)->handle($server->refresh());

        return Projects::nodeState($server);
    }
}
