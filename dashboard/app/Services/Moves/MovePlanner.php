<?php

declare(strict_types=1);

namespace App\Services\Moves;

use App\Data\Moves\MoveDnsRecordData;
use App\Data\Moves\MovePlanData;
use App\Data\Moves\MovePlanItemData;
use App\Data\Moves\MoveServerData;
use App\Data\Services\DatabaseSource;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\Backups\BackupRunStatus;
use App\Enums\Backups\BackupSubject;
use App\Enums\Backups\RestoreRunStatus;
use App\Enums\DaemonFeature;
use App\Enums\DatabaseEngine;
use App\Enums\Databases\DatabasePasswordStatus;
use App\Enums\DomainKind;
use App\Enums\Moves\MoveImagePlatform;
use App\Enums\Moves\MoveItemKind;
use App\Enums\Moves\ServerMoveStatus;
use App\Enums\NodeStateField;
use App\Enums\ServerRole;
use App\Enums\ServerStatus;
use App\Enums\ServiceKind;
use App\Enums\Storage\StoragePlanPurpose;
use App\Enums\Transfers\ImportRunStatus;
use App\Models\Backups\BackupDestination;
use App\Models\Backups\BackupRun;
use App\Models\Backups\RestoreRun;
use App\Models\Databases\DatabasePasswordRun;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\InstanceSettings;
use App\Models\Moves\ServerMove;
use App\Models\Moves\ServerMoveItem;
use App\Models\Placement;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Storage\StorageMove;
use App\Models\Transfers\DataImportRun;
use App\Models\Volume;
use App\Scheduling\BuildCandidate;
use App\Services\Backups\DatabaseWorkloads;
use App\Services\Builds\BuildRouting;
use App\Services\Dns\DnsCheck;
use App\Services\Holds\MoveHolds;
use App\Services\Instance\DashboardOrigin;
use App\Services\NodeStates\FeatureGate;
use App\Services\Storage\DataSizes;
use App\Services\Storage\StorageStep;
use App\Services\Storage\StorageStepResult;
use App\Services\Transfers\ImportTarget;
use App\Services\Transfers\TransferStore;
use App\Support\ByteSize;
use App\Support\Hostname;
use App\Support\Images\ImageReference;
use App\Support\Network\MeshMembership;
use App\Support\ServerPlatform;
use App\Support\Servers\HostRoleLimits;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Plans a server move (docs/14 §13.2): every service instance with a
 * workload or a volume on the source, how it moves ({@see MoveItemKind}),
 * what it costs (downtime from the data's size at an assumed transfer
 * rate, rebuilds on an architecture change), which DNS records
 * change, and what refuses the move (blockers) or deserves a look
 * (warnings). The wizard shows it; StartServerMove
 * checks it again under a lock.
 */
final readonly class MovePlanner
{
    /** Assumed throughput through the dashboard (export, then import): 20 MB/s each way. */
    public const int BYTES_PER_SECOND = 20 * 1000 * 1000;

    /** Reading the copy back from the target's disk before it counts (D170). */
    public const int CHECKED_BYTES_PER_SECOND = 100 * 1000 * 1000;

    /** Stopping, starting and the health check of one stateful service. */
    public const int OVERHEAD_SECONDS = 45;

    /** Free space kept on the target and the control plane on top of the data. */
    public const int MARGIN_BYTES = 1024 * 1024 * 1024;

    public function __construct(
        private DnsCheck $dns,
        private BuildRouting $routing,
        private TransferStore $transfers,
        private StorageStep $storage,
        private DatabaseEngines $engines,
        private MoveImages $images,
    ) {}

    /**
     * The services on $source and how each moves, stateless first (apps
     * before their workers), then stateful ones (databases before the
     * services with volumes).
     *
     * @return list<array{instance: ServiceInstance, kind: MoveItemKind, expectedBytes: int|null}>
     */
    public function services(Server $source): array
    {
        /** @var list<int> $fromPlacements */
        $fromPlacements = Placement::query()->present()->where('server_id', $source->id)->distinct()->pluck('service_instance_id')->all();
        /** @var list<int> $fromVolumes */
        $fromVolumes = Volume::query()->where('server_id', $source->id)->distinct()->pluck('service_instance_id')->all();

        $instances = ServiceInstance::query()
            ->whereKey(array_values(array_unique([...$fromPlacements, ...$fromVolumes])))
            ->where('team_id', $source->team_id)
            ->whereNull('removed_at')
            ->with(['service', 'environment.project', 'volumes.storage'])
            ->orderBy('id')
            ->get();

        $out = [];

        foreach ($instances as $instance) {
            $kind = self::kindOf($instance, $source);
            $out[] = ['instance' => $instance, 'kind' => $kind, 'expectedBytes' => $kind->isStateful() ? $this->expectedBytes($instance) : null];
        }

        usort($out, static fn (array $a, array $b): int => [self::order($a['instance'], $a['kind']), $a['instance']->id] <=> [self::order($b['instance'], $b['kind']), $b['instance']->id]);

        return $out;
    }

    public static function kindOf(ServiceInstance $instance, Server $source): MoveItemKind
    {
        $onSource = $instance->volumes->contains(static fn (Volume $volume): bool => $volume->server_id === $source->id);

        if (! $onSource) {
            return MoveItemKind::Stateless;
        }

        $database = DatabaseWorkloads::source($instance);

        // Redis and Valkey take imports (RESTORE into the running database),
        // but a move copies their stopped volume: the AOF and RDB as they
        // are, with no newer launchroomd needed on the target (docs/14 §13.2).
        if ($database instanceof DatabaseSource && in_array($database->engine, [DatabaseEngine::Redis, DatabaseEngine::Valkey], true)) {
            return MoveItemKind::Files;
        }

        return $database instanceof DatabaseSource && ImportTarget::accepts($database->engine) ? MoveItemKind::Dump : MoveItemKind::Files;
    }

    /**
     * Where the data goes on the target (D170), from what each volume holds now.
     *
     * @param  array<string, string>  $choices  {@see StorageStep}
     */
    public function places(Server $source, Server $target, array $choices = []): StorageStepResult
    {
        $instances = [];
        $sizes = [];

        foreach ($this->services($source) as $entry) {
            if ($entry['kind']->isStateful()) {
                $instances[] = $entry['instance'];
                $sizes += DataSizes::live($entry['instance'], array_values($entry['instance']->volumes->where('server_id', $source->id)->all()));
            }
        }

        return $this->storage->plan($source, $target, StoragePlanPurpose::ServerMove, $instances, $sizes, $choices);
    }

    /**
     * Whether there is room on the target is in {@see self::places()} as
     * soon as one of the servers has a storage, not among the blockers.
     *
     * @param  StorageStepResult|null  $places  leaves out what it leaves out
     * @param  array<int, MoveImagePlatform>|null  $images  {@see self::imageAnswers()}, asked here when null
     */
    public function plan(Server $source, ?Server $target, bool $controlPlane = false, bool $checkDns = false, ?StorageStepResult $places = null, ?array $images = null): MovePlanData
    {
        $services = $this->services($source);
        $changing = DatabasePasswordRun::query()->whereIn('service_instance_id', array_map(static fn (array $entry): int => $entry['instance']->id, $services))->whereIn('status', DatabasePasswordStatus::open())->with('serviceInstance.service')->orderBy('id')->get();
        $leftOut = [];
        $places ??= $target instanceof Server ? $this->places($source, $target) : null;

        if ($places instanceof StorageStepResult) {
            $leftOut = array_values(array_filter($services, static fn (array $entry): bool => $places->leavesOut($entry['instance'])));
            $services = array_values(array_filter($services, static fn (array $entry): bool => ! $places->leavesOut($entry['instance'])));
        }

        // Files go straight through to the target when both servers can (D170).
        $streams = $target instanceof Server && MoveStreams::between($source, $target);
        $tooLarge = [];
        $maybe = [];

        foreach ($services as $index => $entry) {
            if ($entry['kind'] === MoveItemKind::Dump && $target instanceof Server && $this->tooLargeForDump($entry['instance'], $source, $target, $entry['expectedBytes'])) {
                $refusal = $this->filesRefusal($entry['instance'], $source, $target) ?? ($streams ? null : 'version');

                if ($refusal === null) {
                    $services[$index]['kind'] = $entry['kind'] = MoveItemKind::Files;
                } elseif ($entry['expectedBytes'] !== null) {
                    $tooLarge[] = $this->dumpRefusal($entry['instance'], $source, $target, $entry['expectedBytes'], $refusal);
                } else {
                    // How large its dump gets is unknown: only its data is measured.
                    $maybe[] = "{$entry['instance']->service->name} may be too large to pass through the dashboard as a dump: it has ".ByteSize::format($this->liveBytes($entry['instance'], $source) ?? 0).' of data. If the dump doesn’t fit, the move stops and the service runs on '.$source->name.' again. A backup shows how large it gets.';
                }
            }

            if ($streams && $entry['kind'] === MoveItemKind::Files) {
                $services[$index]['expectedBytes'] = $this->liveBytes($entry['instance'], $source) ?? $entry['expectedBytes'];
            }
        }

        $blockers = $tooLarge;
        $warnings = $maybe;
        $sourcePlatform = ServerPlatform::of($source);
        $targetPlatform = $target instanceof Server ? ServerPlatform::of($target) : null;
        $platformChange = $sourcePlatform !== null && $targetPlatform !== null && $sourcePlatform !== $targetPlatform;
        $stateful = array_values(array_filter($services, static fn (array $entry): bool => $entry['kind']->isStateful()));
        $files = array_values(array_filter($services, static fn (array $entry): bool => $entry['kind'] === MoveItemKind::Files));

        $blockers = [...$blockers, ...$this->sourceBlockers($source, $controlPlane)];

        // Also on a disk that comes along: its own move starts later, without asking again.
        foreach ($changing as $run) {
            $blockers[] = "The password of {$run->serviceInstance->service->name} is being changed. Finish that first.";
        }

        if ($target instanceof Server) {
            $blockers = [...$blockers, ...$this->targetBlockers($source, $target, $services !== [], $stateful !== [], $files !== [])];
        }

        if ($stateful !== [] && ! $source->supportsDaemonFeature(DaemonFeature::DataTransfer)) {
            $blockers[] = "{$source->name} runs an older version that can’t copy data off the server. Update it in Settings → Updates first.";
        }

        foreach ($stateful as $entry) {
            if (StorageMove::openFor($entry['instance']->id) instanceof StorageMove) {
                $blockers[] = "The data of {$entry['instance']->service->name} is moving to another storage. Wait for it to finish.";
            }

            if (ServerMoveItem::query()->where('kind', MoveItemKind::InPlace->value)->where('service_instance_id', $entry['instance']->id)->whereHas('move', static fn (Builder $move) => $move->whereIn('status', ServerMoveStatus::values(ServerMoveStatus::open())))->exists()) {
                $blockers[] = "{$entry['instance']->service->name} is already moving to another server together with its storage. Wait for it to finish.";
            }

            if ($this->busy($entry['instance'])) {
                $blockers[] = "A restore or import into {$entry['instance']->service->name} is running. Wait for it to finish.";
            }
        }

        // An edge that is the team's only one: the target becomes an edge first.
        $edges = $this->edges($source->team_id);
        $sourceIsEdge = $source->hasRole(ServerRole::Edge);
        $onlyEdge = $sourceIsEdge && count(array_filter($edges, static fn (Server $edge): bool => $edge->id !== $source->id)) === 0;
        $addsEdge = $target instanceof Server && $onlyEdge && ! $target->hasRole(ServerRole::Edge);

        if ($addsEdge && ($refusal = HostRoleLimits::refusal($target, ServerRole::Edge)) !== null) {
            $blockers[] = "{$source->name} is the only server that serves your domains, and {$target->name} can’t take over: {$refusal}";
        }

        $rebuilds = [];

        if ($platformChange) {
            foreach ($services as $entry) {
                if ($this->needsRebuild($entry['instance'], $targetPlatform)) {
                    $rebuilds[$entry['instance']->id] = true;
                }
            }

            if ($rebuilds !== [] && ! $this->canBuild($source->team_id, $targetPlatform, $target)) {
                $blockers[] = "No build server builds {$targetPlatform} images. Give {$target->name} the build role, or add a build server for {$targetPlatform}.";
            }
        }

        $answers = $target instanceof Server && $platformChange ? ($images ?? $this->imageAnswers($source, $target)) : [];
        $unknownImages = [];
        $checkAgain = false;

        foreach ($stateful as $entry) {
            if (! $target instanceof Server) {
                break;
            }

            $answer = $answers[$entry['instance']->id] ?? MoveImagePlatform::Fits;
            $problem = $this->images->platformProblem($answer, $entry['instance'], $target);

            if ($problem === null) {
                continue;
            }

            if ($answer === MoveImagePlatform::Unknown) {
                $unknownImages[] = $problem;
            } else {
                $blockers[] = $problem;
                $checkAgain = $checkAgain || $answer === MoveImagePlatform::Unreachable;
            }
        }

        // Every app built from a repository is deployed again on the target,
        // and a deployment needs an online build server for the target's
        // platform even when it reuses the image (BuildRouting::platformFor).
        if ($rebuilds === [] && ($refusal = $this->buildBlocker($source, $target, $targetPlatform, services: $services)) !== null) {
            $blockers[] = $refusal;
        }

        // Disk space: the target holds the data, the dashboard each file while it passes through.
        $copyBytes = null;
        $unknown = false;
        $largest = 0;
        // A Bucket's content types are kept beside the data until its files are there.
        $details = 0;

        foreach ($stateful as $entry) {
            if ($entry['expectedBytes'] === null) {
                $unknown = true;

                continue;
            }

            $copyBytes = ($copyBytes ?? 0) + $entry['expectedBytes'];
            $through = $streams && $entry['kind'] === MoveItemKind::Files;
            $largest = max($largest, $through
                ? min($entry['expectedBytes'], count($this->volumesOn($entry['instance'], $source)) * config()->integer('launchroom.transfers.stream_window') * config()->integer('launchroom.transfers.chunk_bytes'))
                : $entry['expectedBytes']);
            $limit = config()->integer('launchroom.transfers.'.($through ? 'stream_max_bytes' : 'max_bytes'));

            if ($entry['kind'] === MoveItemKind::Files && $entry['expectedBytes'] > $limit) {
                $blockers[] = "{$entry['instance']->service->name} has ".ByteSize::format($entry['expectedBytes']).' of data. The largest copy between servers is '.ByteSize::format($limit).($through ? '.' : '. Update both servers in Settings → Updates to copy more.');
            }

            if ($through && $entry['instance']->service->kind === ServiceKind::Bucket) {
                $details += max(100 * 1000 * 1000, intdiv($entry['expectedBytes'], 100));
            }
        }

        if ($target instanceof Server && $copyBytes !== null && ($places?->storages !== true || $details > 0)) {
            $free = $target->host_status?->volumeDiskFreeMb();
            // With a storage its plan checks the data itself.
            $needed = ($places?->storages === true ? 0 : $copyBytes) + $details + self::MARGIN_BYTES;

            if ($free !== null && $free * 1024 * 1024 < $needed) {
                $blockers[] = "{$target->name} has ".ByteSize::format($free * 1024 * 1024).' free on its built-in disk, but the move needs about '.ByteSize::format($needed).'. Free up space or pick a bigger server.';
            }
        }

        $dashboardFree = $this->transfers->freeBytes();

        if ($largest > 0 && $dashboardFree !== null && $dashboardFree < $largest + self::MARGIN_BYTES) {
            $blockers[] = 'Each copy passes through the dashboard’s disk, which has '.ByteSize::format($dashboardFree).' free; the largest needs about '.ByteSize::format($largest + self::MARGIN_BYTES).'.';
        }

        $items = [];
        $total = 0;

        foreach ($services as $entry) {
            $instance = $entry['instance'];
            $kind = $entry['kind'];
            $downtime = match (true) {
                ! $kind->isStateful() => 0,
                $entry['expectedBytes'] === null => null,
                default => self::downtimeFor($entry['expectedBytes'], $streams && $kind === MoveItemKind::Files),
            };
            $total = $downtime === null || $total === null ? null : $total + $downtime;
            $stops = $kind->isStateful() ? $this->stops($instance, $kind) : [];

            $items[] = new MovePlanItemData(
                $instance->public_id,
                $instance->service->name,
                "{$instance->service->name} ({$instance->environment->project->name} / {$instance->environment->name})",
                $kind,
                $kind === MoveItemKind::Stateless ? null : (DatabaseWorkloads::source($instance)?->engine->label() ?? 'Files'),
                $entry['expectedBytes'],
                $downtime,
                isset($rebuilds[$instance->id]),
                $stops,
                $this->note($kind, isset($rebuilds[$instance->id]), $targetPlatform),
                $kind->isStateful() ? $this->volumesOn($instance, $source) : [],
            );
        }

        if ($unknown) {
            $warnings[] = 'Some data has never been backed up, so its size is unknown and the downtime estimate is missing for it. It still moves. Back it up first for an exact estimate.';
        }

        $sslip = $this->sslipDomains($source);

        if ($sslip > 0) {
            $warnings[] = "{$sslip} generated ".($sslip === 1 ? 'address contains' : 'addresses contain')." {$source->name}’s IP address (….sslip.io). They stop working once {$source->name} is gone: set a platform domain in Settings → Network and add the apps’ domains there, or add custom domains.";
        }

        return new MovePlanData(
            MoveServerData::fromServer($source),
            $target instanceof Server ? MoveServerData::fromServer($target) : null,
            $items,
            array_values(array_unique($blockers)),
            $warnings,
            $target instanceof Server && $sourceIsEdge ? $this->dnsRecords($source, $target, $edges, $onlyEdge, $controlPlane, $checkDns) : [],
            $platformChange ? $sourcePlatform : null,
            $platformChange ? $targetPlatform : null,
            $addsEdge,
            $stateful === [] ? 0 : $total,
            $copyBytes,
            BackupDestination::defaultFor($source->team_id) instanceof BackupDestination,
            array_map(fn (array $entry): MovePlanItemData => new MovePlanItemData(
                $entry['instance']->public_id,
                $entry['instance']->service->name,
                "{$entry['instance']->service->name} ({$entry['instance']->environment->project->name} / {$entry['instance']->environment->name})",
                $entry['kind'],
                DatabaseWorkloads::source($entry['instance'])?->engine->label() ?? 'Files',
                $this->liveBytes($entry['instance'], $source) ?? $entry['expectedBytes'],
                null,
                false,
                [],
                null,
                $this->volumesOn($entry['instance'], $source),
            ), $leftOut),
            $unknownImages,
            $checkAgain,
        );
    }

    /**
     * Whether the images of the services with data run on $target's
     * processor, asked at their registries. Nothing is asked when both
     * servers have the same one.
     *
     * @return array<int, MoveImagePlatform> by service instance id
     */
    public function imageAnswers(Server $source, Server $target): array
    {
        $from = ServerPlatform::of($source);
        $to = ServerPlatform::of($target);

        if ($from === null || $to === null || $from === $to) {
            return [];
        }

        $answers = [];

        foreach ($this->services($source) as $entry) {
            if ($entry['kind']->isStateful()) {
                $answers[$entry['instance']->id] = $this->images->platform($entry['instance'], $to);
            }
        }

        return $answers;
    }

    /**
     * Why the apps built from a repository on $source can't be deployed on
     * the target of a move, or null (docs/14 §13.3). Each one is deployed
     * again there, and BuildRouting needs an online build server for the
     * target's platform for that, even when the image is reused. Before the
     * target exists (a control-plane move before its new server joined),
     * $platform is its platform when known and $inheritsBuild says whether it
     * gets the build role (it takes the dashboard server's roles): it then
     * builds its own platform once it joined.
     *
     * @param  list<array{instance: ServiceInstance, kind: MoveItemKind, expectedBytes: int|null}>|null  $services
     */
    public function buildBlocker(Server $source, ?Server $target, ?string $platform = null, bool $inheritsBuild = false, ?array $services = null): ?string
    {
        $count = $this->builtApps($source, $services);

        if ($count === 0) {
            return null;
        }

        $platform = $target instanceof Server ? ServerPlatform::of($target) : $platform;
        $builders = $this->routing->builders($source->team_id);
        $ok = match (true) {
            $target instanceof Server => $this->canBuild($source->team_id, $platform, $target),
            $inheritsBuild => true,
            $platform === null => $builders !== [],
            default => array_any($builders, static fn (BuildCandidate $builder): bool => $builder->builds($platform)),
        };

        if ($ok) {
            return null;
        }

        $apps = $count === 1 ? '1 app' : "{$count} apps";
        $there = $target instanceof Server ? $target->name : 'the new server';
        $fix = $target instanceof Server
            ? "turn on Build for {$target->name} in Servers"
            : "turn on Build for {$source->name} in Servers (the new server takes over its roles)";

        return $builders === [] || $platform === null
            ? "No build server is online. The move deploys {$apps} from {$source->name} again on {$there}, and each deployment needs one. Bring a build server online, or {$fix}."
            : "No online build server builds {$platform} images. The move deploys {$apps} from {$source->name} again on {$there}, which runs {$platform}. Bring a {$platform} build server online, or {$fix}.";
    }

    /**
     * How many apps built from a repository move off $source.
     *
     * @param  list<array{instance: ServiceInstance, kind: MoveItemKind, expectedBytes: int|null}>|null  $services
     */
    public function builtApps(Server $source, ?array $services = null): int
    {
        return count(array_filter($services ?? $this->services($source), static fn (array $entry): bool => $entry['instance']->service->kind === ServiceKind::App));
    }

    /**
     * Seconds a stateful service is down for $bytes of data: copied out and
     * in at the assumed rate, plus stopping and starting. $through: both at
     * once, then read back.
     */
    public static function downtimeFor(int $bytes, bool $through = false): int
    {
        if ($through) {
            return self::OVERHEAD_SECONDS + (int) ceil($bytes / self::BYTES_PER_SECOND + $bytes / self::CHECKED_BYTES_PER_SECOND);
        }

        return self::OVERHEAD_SECONDS + (int) ceil(2 * $bytes / self::BYTES_PER_SECOND);
    }

    /**
     * Whether $instance's image must be built again for $platform: an app
     * built from source whose current image is for another platform.
     * Workers and crons run their app's image and follow it.
     */
    public function needsRebuild(ServiceInstance $instance, string $platform): bool
    {
        if ($instance->service->kind !== ServiceKind::App || $instance->active_deployment_id === null) {
            return false;
        }

        $active = Deployment::query()->find($instance->active_deployment_id);
        $current = $active?->plan?->platform;

        return $current !== null && $current !== $platform;
    }

    /**
     * @return list<string>
     */
    private function sourceBlockers(Server $source, bool $controlPlane): array
    {
        return array_values(array_filter([
            match (true) {
                $source->status === ServerStatus::Revoked => "{$source->name} was revoked, so there is nothing left to move.",
                $source->status === ServerStatus::PendingApproval => "{$source->name} was never approved.",
                $source->status !== ServerStatus::Online => "{$source->name} is {$source->status->value}. A move copies data off a running server. For a server that is gone, use Replace server.",
                default => null,
            },
            $source->is_control_plane && ! $controlPlane ? "{$source->name} runs the dashboard. Move it with Settings → Move launchroom, which also moves the dashboard." : null,
            $this->openMove($source) instanceof ServerMove ? "{$source->name} is already part of a move." : null,
        ]));
    }

    /**
     * @return list<string>
     */
    private function targetBlockers(Server $source, Server $target, bool $hasServices, bool $hasStateful, bool $hasFiles): array
    {
        $mesh = InstanceSettings::current()->mesh_enabled_at !== null;

        return array_values(array_filter([
            $target->id === $source->id || $target->team_id !== $source->team_id ? 'Pick another server of the same team.' : null,
            $target->status !== ServerStatus::Online ? "{$target->name} must be online." : null,
            $target->replaced_by_server_id !== null ? "{$target->name} was replaced." : null,
            $this->openMove($target) instanceof ServerMove ? "{$target->name} is already part of a move." : null,
            $hasServices && HostRoleLimits::refusal($target, ServerRole::Runtime) !== null ? "{$target->name} can’t run apps: ".HostRoleLimits::refusal($target, ServerRole::Runtime) : null,
            $hasServices && ! $target->hasRole(ServerRole::Runtime) ? "{$target->name} doesn’t run apps. Turn on Run apps in its settings first." : null,
            $hasStateful && ! $target->supportsDaemonFeature(DaemonFeature::DataTransfer) ? "{$target->name} runs an older version that can’t receive data. Update it in Settings → Updates first." : null,
            $hasFiles && ! FeatureGate::accepts($target, NodeStateField::PreparedVolume) ? "{$target->name} runs an older version that can’t receive volumes. Update it in Settings → Updates first." : null,
            $hasServices && ! $mesh ? 'The private network between your servers is off. Turn it on in Servers → Private network first.' : null,
            $hasServices && $mesh ? $this->networkBlocker($target) ?? $this->networkBlocker($source) : null,
        ]));
    }

    /** A stored address isn't enough: a server that is logged out keeps it. */
    public function networkBlocker(Server $server): ?string
    {
        return match (true) {
            $server->status !== ServerStatus::Online || MeshMembership::connected($server) => null,
            MeshMembership::needsHelp($server) => "{$server->name} is logged out of the private network. Open its page and pick Connect again under Private network.",
            $server->mesh_ip === null && $server->mesh_login_lost_at === null => "{$server->name} hasn’t joined the private network yet. Wait a minute and check again.",
            default => "{$server->name} isn’t connected to the private network right now. Wait a minute and check again.",
        };
    }

    public function openMove(Server $server): ?ServerMove
    {
        return ServerMove::query()
            ->wholeServer()
            ->whereIn('status', ServerMoveStatus::values(ServerMoveStatus::open()))
            ->where(static fn (Builder $query) => $query->where('source_server_id', $server->id)->orWhere('target_server_id', $server->id))
            ->first();
    }

    private function busy(ServiceInstance $instance): bool
    {
        return DataImportRun::query()
            ->where('service_instance_id', $instance->id)
            ->whereIn('status', ImportRunStatus::nonTerminal())
            ->exists()
            || RestoreRun::query()
                ->where('target_service_instance_id', $instance->id)
                ->whereIn('status', RestoreRunStatus::nonTerminal())
                ->exists();
    }

    /**
     * Bytes to copy: the latest successful backup's size (the dump, or the
     * sum of the volumes' snapshots); null when there is none.
     */
    private function expectedBytes(ServiceInstance $instance): ?int
    {
        $runs = BackupRun::query()
            ->where('service_instance_id', $instance->id)
            ->where('status', BackupRunStatus::Succeeded->value)
            ->whereNotNull('size_bytes')
            ->latest('finished_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get(['id', 'volume_id', 'size_bytes', 'subject']);

        if (DatabaseWorkloads::source($instance) instanceof DatabaseSource) {
            // The latest dump (base backups for point-in-time recovery are physical, and bigger).
            $run = $runs->first(static fn (BackupRun $run): bool => $run->volume_id === null && $run->subject === BackupSubject::Database);

            return $run?->size_bytes;
        }

        $total = 0;

        foreach ($instance->volumes as $volume) {
            $run = $runs->first(static fn (BackupRun $run): bool => $run->volume_id === $volume->id);

            if (! $run instanceof BackupRun || $run->size_bytes === null) {
                return null;
            }

            $total += $run->size_bytes;
        }

        return $total;
    }

    /** What $instance keeps on $source as measured there, or null while one volume isn't known. */
    private function liveBytes(ServiceInstance $instance, Server $source): ?int
    {
        $total = 0;

        foreach (DataSizes::live($instance, array_values($instance->volumes->where('server_id', $source->id)->all())) as $size) {
            if ($size->bytes === null) {
                return null;
            }

            $total += $size->bytes;
        }

        return $total;
    }

    /**
     * @return list<string> public ids
     */
    private function volumesOn(ServiceInstance $instance, Server $source): array
    {
        return array_values($instance->volumes->where('server_id', $source->id)->map(static fn (Volume $volume): string => $volume->public_id)->all());
    }

    /** Whether a dump of $bytes (unknown: the data's size) finds no room on its way (contract-2 §2.6). */
    private function tooLargeForDump(ServiceInstance $instance, Server $source, Server $target, ?int $bytes): bool
    {
        $bytes ??= $this->liveBytes($instance, $source);

        return $bytes !== null && ($bytes > config()->integer('launchroom.transfers.max_bytes') || $bytes + self::MARGIN_BYTES > min($this->transfers->freeBytes() ?? PHP_INT_MAX, $this->freeOn($target)));
    }

    private function freeOn(Server $target): int
    {
        $free = $target->host_status?->volumeDiskFreeMb();

        return $free === null ? PHP_INT_MAX : $free * 1024 * 1024;
    }

    /**
     * Why a database's files can't be copied to $target: they only work with
     * the same processor and the same image.
     *
     * @return 'engine'|'platform'|'image'|null
     */
    private function filesRefusal(ServiceInstance $instance, Server $source, Server $target): ?string
    {
        $database = DatabaseWorkloads::source($instance);

        if (! $database instanceof DatabaseSource || ! in_array($database->engine, [DatabaseEngine::Postgres, DatabaseEngine::MySql, DatabaseEngine::MariaDb, DatabaseEngine::MongoDb], true)) {
            return 'engine';
        }

        if (ServerPlatform::of($source) === null || ServerPlatform::of($source) !== ServerPlatform::of($target)) {
            return 'platform';
        }

        $image = $instance->active_deployment_id === null ? null : Deployment::query()->find($instance->active_deployment_id)?->image;
        $running = $image === null ? null : ImageReference::tryParse($image)?->digest;

        return $running !== null && $running === $this->engines->image($database)->digest ? null : 'image';
    }

    /** @param  'engine'|'platform'|'image'|'version'  $why */
    private function dumpRefusal(ServiceInstance $instance, Server $source, Server $target, int $bytes, string $why): string
    {
        $name = $instance->service->name;
        $limit = config()->integer('launchroom.transfers.max_bytes');
        $dashboard = $this->transfers->freeBytes() ?? PHP_INT_MAX;
        $there = $this->freeOn($target);
        $room = $bytes > $limit ? 'the largest is '.ByteSize::format($limit) : ByteSize::format(min($dashboard, $there)).' free';
        $where = $there < $dashboard ? "on {$target->name}" : 'on the dashboard’s server';
        $files = match ($why) {
            'platform' => "{$source->name} and {$target->name} have different processors, so its files can’t be copied",
            'image' => 'its current version isn’t the one it would start with there, so its files can’t be copied. Redeploy it first',
            'version' => 'its files can only be copied once both servers are updated in Settings → Updates',
            'engine' => 'its files can’t be copied instead',
        };

        return "{$name} is too large to pass through the dashboard as a dump (".ByteSize::format($bytes).", {$room}), and {$files}. ".($bytes > $limit ? "Restore a backup on {$target->name} instead." : "Free up space {$where}, or restore a backup on {$target->name}.");
    }

    /**
     * @return list<string> names of the other services that stop while it is copied
     */
    private function stops(ServiceInstance $instance, MoveItemKind $kind): array
    {
        $ids = array_values(array_diff(MoveHolds::wouldHold($instance, $kind), [$instance->id]));

        if ($ids === []) {
            return [];
        }

        /** @var list<string> $names */
        $names = ServiceInstance::query()->whereKey($ids)->with('service')->get()->map(static fn (ServiceInstance $i): string => $i->service->name)->unique()->values()->all();

        return $names;
    }

    private function note(MoveItemKind $kind, bool $rebuild, ?string $platform): string
    {
        return match ($kind) {
            MoveItemKind::Stateless => $rebuild ? "Built for {$platform}, then switched over without downtime." : 'Starts on the new server before the old copy stops, so there is no downtime.',
            MoveItemKind::Dump => 'Its apps stop, a final dump is copied over and loaded, then they start against the new server.',
            MoveItemKind::Files, MoveItemKind::InPlace => ($rebuild ? "Built for {$platform} first, while it still runs. " : '').'It stops, its files are copied over, then it starts on the new server.',
        };
    }

    /**
     * Whether something online builds $platform (any platform when null):
     * the team's build servers, or $target once it has the build role.
     */
    private function canBuild(int $teamId, ?string $platform, ?Server $target): bool
    {
        if ($target instanceof Server && $target->status === ServerStatus::Online && $target->hasRole(ServerRole::Build) && ($platform === null || in_array($platform, ServerPlatform::buildable($target), true))) {
            return true;
        }

        $builders = $this->routing->builders($teamId);

        return $platform === null ? $builders !== [] : array_any($builders, static fn (BuildCandidate $builder): bool => $builder->builds($platform));
    }

    /**
     * @return list<Server>
     */
    private function edges(int $teamId): array
    {
        return array_values(Server::query()
            ->where('team_id', $teamId)
            ->edges()
            ->orderBy('id')
            ->get()
            ->all());
    }

    /**
     * The records to change after a control-plane move (docs/14 §13.4),
     * without live checks: the dashboard's host points at the new server
     * only (the control plane's own Caddy serves it); when the old server
     * served your domains, the apps wildcard and every custom domain point
     * at the remaining edges and the new server, which takes over its roles.
     *
     * @return list<MoveDnsRecordData>
     */
    public function dnsSwitch(Server $source, Server $target): array
    {
        $own = array_values(array_filter([$target->public_ipv4, $target->public_ipv6], is_string(...)));
        $records = $this->dnsRecords($source, $target, $this->edges($source->team_id), true, true, false);
        $out = [];

        foreach ($records as $record) {
            if ($record->kind === 'dashboard') {
                $out[] = new MoveDnsRecordData('dashboard', $record->host, $own, $record->remove, null);
            } elseif ($source->hasRole(ServerRole::Edge)) {
                $out[] = $record;
            }
        }

        return $out;
    }

    /**
     * Records that point at the source and must point at the target (or at
     * the remaining edges) once the source is gone.
     *
     * @param  list<Server>  $edges
     * @return list<MoveDnsRecordData>
     */
    private function dnsRecords(Server $source, Server $target, array $edges, bool $onlyEdge, bool $controlPlane, bool $check): array
    {
        $remove = array_values(array_filter([$source->public_ipv4, $source->public_ipv6], is_string(...)));
        $after = [];

        foreach ($edges as $edge) {
            if ($edge->id !== $source->id) {
                $after = [...$after, ...array_filter([$edge->public_ipv4, $edge->public_ipv6], is_string(...))];
            }
        }

        if ($onlyEdge || $target->hasRole(ServerRole::Edge)) {
            $after = [...$after, ...array_filter([$target->public_ipv4, $target->public_ipv6], is_string(...))];
        }

        $after = array_values(array_unique($after));
        $hosts = [];

        if ($controlPlane) {
            $host = parse_url(resolve(DashboardOrigin::class)->canonical(), PHP_URL_HOST);

            if (is_string($host) && $host !== '' && ! Hostname::isLocal($host) && ! str_ends_with($host, '.sslip.io')) {
                $hosts[] = ['dashboard', $host];
            }
        }

        $apps = InstanceSettings::current()->apps_domain;

        if (is_string($apps) && $apps !== '') {
            $hosts[] = ['apps', '*.'.$apps];
        }

        $custom = Domain::query()
            ->where('kind', DomainKind::Custom->value)
            ->whereHas('serviceInstance', static fn (Builder $query) => $query->where('team_id', $source->team_id)->whereNull('removed_at'))
            ->orderBy('hostname')
            ->limit(100)
            ->pluck('hostname')
            ->all();

        foreach ($custom as $hostname) {
            if (is_string($hostname)) {
                $hosts[] = ['domain', $hostname];
            }
        }

        return array_map(fn (array $entry): MoveDnsRecordData => new MoveDnsRecordData(
            $entry[0],
            $entry[1],
            $after,
            $remove,
            $check && ! Hostname::isLocal(ltrim($entry[1], '*.')) ? ($entry[0] === 'apps' ? $this->dns->wildcard(substr($entry[1], 2), $after) : $this->dns->hostname($entry[1], $after)) : null,
        ), $hosts);
    }

    private function sslipDomains(Server $source): int
    {
        if ($source->public_ipv4 === null) {
            return 0;
        }

        return Domain::query()
            ->where('kind', DomainKind::Generated->value)
            ->where('hostname', 'like', '%.'.str_replace('.', '-', $source->public_ipv4).'.sslip.io')
            ->whereHas('serviceInstance', static fn (Builder $query) => $query->where('team_id', $source->team_id)->whereNull('removed_at'))
            ->count();
    }

    private static function order(ServiceInstance $instance, MoveItemKind $kind): int
    {
        return match (true) {
            $kind === MoveItemKind::Stateless && ! $instance->service->kind->requiresParent() => 0,
            $kind === MoveItemKind::Stateless => 1,
            DatabaseWorkloads::source($instance) instanceof DatabaseSource => 2,
            default => 3,
        };
    }
}
