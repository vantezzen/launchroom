<?php

declare(strict_types=1);

namespace App\Services\Hibernation;

use App\Data\Hibernation\HibernationCheckData;
use App\Data\Hibernation\HibernationEligibilityData;
use App\Data\Hibernation\HibernationModeOptionData;
use App\Data\Hibernation\HibernationReasonData;
use App\Data\Hibernation\SchedulerCheckData;
use App\Data\Protocol\V1\SchedulerFact;
use App\Data\Specs\EnvironmentSpec;
use App\Data\Specs\ServiceSpec;
use App\Enums\DaemonFeature;
use App\Enums\EnvironmentKind;
use App\Enums\Hibernation\HibernationBlocker;
use App\Enums\Hibernation\HibernationMode;
use App\Enums\ServiceKind;
use App\Enums\WorkloadRole;
use App\Models\Environment;
use App\Models\Hibernation\WorkloadStartSample;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\NodeStates\MeshLinks;
use App\Support\Deployments\EffectiveDeploy;
use App\Support\Network\Mesh;
use Illuminate\Support\Facades\DB;

/**
 * Whether a service or a preview may hibernate (docs/24 §3), evaluated when
 * the setting renders and at every NodeState render. A service hibernates
 * only when every replica runs on the one server that serves its domains,
 * nothing reaches it over the private network, it starts fast enough for
 * its mode and nobody overlooked a scheduler inside its process.
 */
final readonly class HibernationEligibility
{
    /** At most this many seconds of start-to-ready per mode (docs/24 §3.4) are in the texts. */
    private const int HOLD_CAP_SECONDS = 30;

    public function __construct(
        private MeshLinks $meshLinks,
    ) {}

    public function forInstance(ServiceInstance $instance): HibernationEligibilityData
    {
        $instance->loadMissing(['service', 'environment.lastAppliedRevision', 'activeDeployment.revision']);
        $name = $instance->service->name;
        $offered = $instance->environment->kind !== EnvironmentKind::Preview && $instance->service->kind->isWeb();
        $startMs = $this->startMs($instance);
        $scheduler = $this->scheduler($instance);

        $checks = $offered ? $this->checks($instance) : [];
        $general = null;

        foreach ($checks as $check) {
            $general ??= $check->reason;
        }

        return new HibernationEligibilityData(
            offered: $offered,
            general: $general,
            startMs: $startMs,
            scheduler: $scheduler,
            modes: [
                $this->mode(HibernationMode::Hold, $name, $startMs),
                $this->mode(HibernationMode::WakeScreen, $name, $startMs),
            ],
            warnings: $offered ? $this->warnings($instance) : [],
            monitorHint: $offered ? $this->monitorHint($instance) : null,
            checks: $checks,
        );
    }

    /**
     * The first reason a preview can't hibernate, null when it can: every
     * service of it runs on the one server that serves its domains, which
     * understands hibernation (docs/24 §3.2). Connections inside it are
     * fine: they hibernate together.
     */
    public function forPreview(Environment $environment): ?HibernationReasonData
    {
        $placements = Placement::query()
            ->whereIn('service_instance_id', ServiceInstance::query()->select('id')->where('environment_id', $environment->id)->whereNull('removed_at'))
            ->where('role', WorkloadRole::Serving->value)
            ->with(['server:id,name,daemon_features,mesh_ip', 'serviceInstance.service', 'deployment.revision'])
            ->orderBy('id')
            ->get();

        foreach ($placements as $placement) {
            $reason = $this->serverReason($placement->serviceInstance->service->name, $placement->server, $this->edges($environment->team_id), preview: true);

            if ($reason instanceof HibernationReasonData) {
                return $reason;
            }
        }

        foreach ($placements as $placement) {
            if ($this->meshPublished($placement)) {
                return $this->meshReason($placement->serviceInstance->service->name);
            }
        }

        return null;
    }

    /**
     * The domain, server and consumer checks (docs/24 §3.2), mode-independent,
     * each with what it found.
     *
     * @return list<HibernationCheckData>
     */
    private function checks(ServiceInstance $instance): array
    {
        // Served by the edge from its files (D149): no process, nothing to wake.
        if ($instance->activeDeployment?->static_site !== null) {
            return [$this->failed('server', new HibernationReasonData(HibernationBlocker::StaticSite, 'Served by the edge, so there is nothing to wake.', HibernationBlocker::StaticSite->fix()))];
        }

        $name = $instance->service->name;
        $spec = $instance->environment->lastAppliedRevision?->spec;
        $service = $spec?->service($instance->service->public_id);
        $host = $instance->domains()->orderBy('id')->value('hostname') ?? ($service === null ? null : array_key_first($service->domains));
        $checks = [];

        $checks[] = is_string($host)
            ? new HibernationCheckData('domain', true, "Requests arrive at {$host}.")
            : $this->failed('domain', new HibernationReasonData(HibernationBlocker::NoDomain, "Hibernation wakes {$name} when a request arrives at its domain. Add a domain to use it.", HibernationBlocker::NoDomain->fix()));

        $edges = $this->edges($instance->team_id);
        $placements = Placement::query()
            ->where('service_instance_id', $instance->id)
            ->where('role', WorkloadRole::Serving->value)
            ->with(['server:id,name,daemon_features,mesh_ip', 'serviceInstance.service', 'deployment.revision'])
            ->orderBy('slot')
            ->get();
        $servers = $placements
            ->map(static fn (Placement $placement): Server => $placement->server)
            ->unique('id');
        $serverCheck = null;

        foreach ($servers as $server) {
            $reason = $this->serverReason($name, $server, $edges, preview: false);

            if ($reason instanceof HibernationReasonData) {
                $serverCheck = $this->failed('server', $reason);

                break;
            }
        }

        $first = $servers->first();
        $checks[] = $serverCheck ?? ($first instanceof Server
            ? new HibernationCheckData('server', true, "Runs on {$first->name}, the server that receives its requests.")
            : new HibernationCheckData('server', null, "Checked once {$name} runs on a server."));

        $consumer = $spec instanceof EnvironmentSpec && $service instanceof ServiceSpec ? $this->privateConsumer($spec, $service) : null;

        $published = $placements->contains(fn (Placement $placement): bool => $this->meshPublished($placement));

        $checks[] = $consumer === null
            ? ($published
                ? $this->failed('network', $this->meshReason($name))
                : new HibernationCheckData('network', true, "Nothing connects to {$name} over the private network."))
            : $this->failed('network', new HibernationReasonData(
                HibernationBlocker::PrivateConsumers,
                "{$consumer['name']} connects to {$name} over the private network".($consumer['variable'] !== null ? " ({$consumer['variable']})" : '').". That traffic doesn’t pass the domain, so it couldn’t wake {$name}.",
                HibernationBlocker::PrivateConsumers->fix(),
            ));

        return $checks;
    }

    private function failed(string $kind, HibernationReasonData $reason): HibernationCheckData
    {
        return new HibernationCheckData($kind, false, $reason->text, $reason);
    }

    /**
     * @param  list<Server>  $edges
     */
    private function serverReason(string $name, Server $server, array $edges, bool $preview): ?HibernationReasonData
    {
        if (! $server->supportsDaemonFeature(DaemonFeature::Hibernation)) {
            return new HibernationReasonData(HibernationBlocker::ServerUnsupported, "{$server->name} runs an older launchroom. Update it to use hibernation.", HibernationBlocker::ServerUnsupported->fix());
        }

        if (count($edges) > 1) {
            $owner = $preview ? 'This preview’s' : "{$name}’s";

            return new HibernationReasonData(HibernationBlocker::SeveralEdges, "{$owner} domains are served by ".count($edges).' servers. Hibernation works when one server serves them.', HibernationBlocker::SeveralEdges->fix());
        }

        $edge = $edges[0] ?? null;

        if (! $edge instanceof Server || $edge->id !== $server->id) {
            $at = $edge instanceof Server ? "arrive at {$edge->name}" : 'don’t arrive at any server yet';

            return new HibernationReasonData(HibernationBlocker::OtherServer, "{$name} runs on {$server->name}, but its requests {$at}. Hibernation needs both on the same server.", HibernationBlocker::OtherServer->fix());
        }

        return null;
    }

    /**
     * Published on its server's mesh IP (docs/05 §3), as the render would
     * publish it: other servers reach it there without passing the domain.
     * The port stays with the placement (AllocateMeshPorts), so this lasts
     * until a deploy places it anew where nothing else needs it.
     */
    private function meshPublished(Placement $placement): bool
    {
        return Mesh::isPublishedPort($placement->mesh_port)
            && Mesh::ip($placement->server->mesh_ip) !== null
            && $this->meshLinks->active()
            && MeshLinks::containerPort($placement) !== null;
    }

    private function meshReason(string $name): HibernationReasonData
    {
        return new HibernationReasonData(
            HibernationBlocker::PrivateConsumers,
            "{$name} is reachable over the private network between your servers. That traffic doesn’t pass the domain, so it couldn’t wake {$name}. Redeploy once it runs on one server only.",
            HibernationBlocker::PrivateConsumers->fix(),
        );
    }

    /**
     * @return list<Server>
     */
    private function edges(int $teamId): array
    {
        return array_values(Server::query()->where('team_id', $teamId)->edges()->orderBy('id')->get(['id', 'name'])->all());
    }

    /**
     * Another service of the environment that reaches $service over the
     * private network: a canvas connection to it, or a reference to its
     * private host or URL.
     *
     * @return array{name: string, variable: ?string}|null
     */
    private function privateConsumer(EnvironmentSpec $spec, ServiceSpec $service): ?array
    {
        foreach ($spec->services as $other) {
            if ($other->id === $service->id || $other->parentId === $service->id) {
                continue;
            }

            foreach ($spec->variablesInPrecedence($other) as $variable) {
                foreach ($variable->references as $reference) {
                    [$scope, $key] = str_contains($reference, '.') ? explode('.', $reference, 2) : [null, $reference];

                    if ($scope === $service->slug && ($variable->connectionId !== null || in_array($key, ['PRIVATE_URL', 'PRIVATE_HOST'], true))) {
                        return ['name' => $other->name, 'variable' => $variable->key];
                    }
                }
            }

            foreach ($spec->connections as $connection) {
                if ($connection->fromServiceId === $other->id && $connection->toServiceId === $service->id) {
                    return ['name' => $other->name, 'variable' => null];
                }
            }
        }

        return null;
    }

    /**
     * The slowest of the last five starts (docs/24 §3.4): one slow start counts.
     */
    public function startMs(ServiceInstance $instance): ?int
    {
        $max = WorkloadStartSample::query()
            ->where('service_instance_id', $instance->id)
            ->latest('started_at')
            ->limit(WorkloadStartSample::WINDOW)
            ->pluck('ready_ms')
            ->max();

        return is_numeric($max) ? (int) $max : null;
    }

    private function mode(HibernationMode $mode, string $name, ?int $startMs): HibernationModeOptionData
    {
        if ($startMs === null || $startMs <= $mode->fineStartMs()) {
            return new HibernationModeOptionData($mode, true);
        }

        $seconds = (int) round($startMs / 1000);

        if ($startMs > $mode->blockedStartMs()) {
            return new HibernationModeOptionData($mode, false, $mode === HibernationMode::Hold
                ? "{$name} took {$seconds} s to pass its health check after a recent start. Requests can wait ".self::HOLD_CAP_SECONDS.' s at most. Use the wake screen, or make it start faster.'
                : "{$name} took {$seconds} s to pass its health check after a recent start. That’s longer than visitors should wait on the wake screen. Make it start faster.");
        }

        return new HibernationModeOptionData($mode, true, note: $mode === HibernationMode::Hold
            ? "Visitors wait about {$seconds} s for the first page after hibernation. The wake screen tells them what’s happening."
            : "Visitors see the wake screen for about {$seconds} s.");
    }

    /**
     * Schedulers the live deployment's build found, and whether every one of
     * them was confirmed.
     */
    private function scheduler(ServiceInstance $instance): ?SchedulerCheckData
    {
        /** @var list<SchedulerFact> $libraries */
        $libraries = $instance->activeDeployment->plan->summary->schedulers ?? [];

        if ($libraries === []) {
            return null;
        }

        $named = implode(', ', array_map(static fn (SchedulerFact $fact): string => $fact->source !== null ? "{$fact->library} in {$fact->source}" : $fact->library, array_slice($libraries, 0, 3)));
        $acked = $instance->hibernation_scheduler_ack ?? [];
        $acknowledged = $instance->hibernation_scheduler_ack_at !== null && array_all($libraries, static fn (SchedulerFact $fact): bool => in_array($fact->library, $acked, true));
        $by = $acknowledged && $instance->hibernation_scheduler_ack_by_id !== null ? User::query()->whereKey($instance->hibernation_scheduler_ack_by_id)->value('name') : null;

        return new SchedulerCheckData(
            libraries: $libraries,
            text: "{$instance->service->name} runs scheduled jobs in its own process ({$named}). They don’t run while it hibernates.",
            acknowledged: $acknowledged,
            acknowledgedBy: is_string($by) ? $by : null,
        );
    }

    /**
     * Warnings that never block (docs/24 §3.5).
     *
     * @return list<string>
     */
    private function warnings(ServiceInstance $instance): array
    {
        $name = $instance->service->name;
        $warnings = [];

        $row = DB::table('request_metric_samples')
            ->where('service_instance_id', $instance->id)
            ->where('resolution', 10)
            ->where('at', '>=', now()->subDays(7))
            ->selectRaw('coalesce(sum(requests - status_2xx - status_3xx - status_4xx - status_5xx), 0) as open')
            ->first();
        $open = is_object($row) && is_numeric($row->open ?? null) ? (int) $row->open : 0;

        if ($open > 0) {
            $connections = $open === 1 ? '1 long-lived connection' : number_format($open).' long-lived connections';
            $warnings[] = "{$name} had {$connections} (WebSockets or event streams) in the last 7 days. An open connection keeps {$name} awake, and connections close when it hibernates.";
        }

        if ($instance->service->kind === ServiceKind::Image && $instance->volumes()->exists()) {
            $warnings[] = "{$name} keeps its files in a volume. They stay while it hibernates.";
        }

        return $warnings;
    }

    /**
     * A service with the implicit `/` check has no health path the edge can
     * answer while it hibernates (docs/24 §6.4 step 3).
     */
    private function monitorHint(ServiceInstance $instance): ?string
    {
        $spec = $instance->environment->lastAppliedRevision?->spec->service($instance->service->public_id);

        if (! $spec instanceof ServiceSpec || ! EffectiveDeploy::for($spec, $instance->activeDeployment)->healthcheck->implicitPath()) {
            return null;
        }

        $name = $instance->service->name;

        return "An uptime monitor on / keeps {$name} awake. Point it at a health path such as /up.";
    }
}
