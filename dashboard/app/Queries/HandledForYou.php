<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Servers\ControlPlaneHealthData;
use App\Data\Servers\DeviceData;
use App\Data\Servers\HostStealData;
use App\Data\Servers\ServerHardeningData;
use App\Data\Systems\HandledForYouData;
use App\Data\Systems\HandledLineData;
use App\Data\Systems\HandledRowData;
use App\Data\Systems\HandledServerData;
use App\Enums\Backups\BackupRunStatus;
use App\Enums\Backups\VerificationStatus;
use App\Enums\CertStatus;
use App\Enums\Security\SecurityPatchStatus;
use App\Enums\ServerRole;
use App\Enums\Servers\HardeningState;
use App\Enums\StatusTone;
use App\Models\Alerts\AlertChannel;
use App\Models\Backups\BackupDestination;
use App\Models\Backups\BackupRun;
use App\Models\Backups\BackupVerification;
use App\Models\Domain;
use App\Models\InstanceSettings;
use App\Models\Placement;
use App\Models\Security\SecurityPatch;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Queries\Metrics\HostSteal;
use App\Support\Links;
use App\Support\Recoveries\RecoveryWords;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The System status view (D167, docs/08 §26): what needs a person
 * (SystemStatus) first, then the servers as device renders, then what
 * launchroom runs without anyone, each read from its owner: backups (runs
 * and verifications), certificates (the domains' state), security updates
 * of apps (`security_patches`, D140), restarts and rollbacks this week
 * (RecoveryStories), basic hardening (ServerHardening, D164), the watchdog
 * (the dashboard server's report, D90) and, from D168, the CPU line.
 * Nothing here is a second copy of a fact.
 */
final readonly class HandledForYou
{
    /** Recoveries listed under their count. */
    public const int RECOVERIES_SHOWN = 6;

    /** The dashboard renews certificates this many days before they expire. */
    private const int RENEW_DAYS = 30;

    public function __construct(
        private SystemStatus $status,
        private RecoveryStories $recoveries,
        private ServerHardening $hardening,
        private HostSteal $steal,
    ) {}

    public function for(Team $team, User $user): HandledForYouData
    {
        $week = CarbonImmutable::now()->subDays(7);
        $servers = Gate::forUser($user)->allows('viewAny', [Server::class, $team])
            ? Server::query()->where('team_id', $team->id)->approved()->notRevoked()->orderByDesc('is_control_plane')->orderBy('name')->get()
            : new Collection;

        $rows = array_values(array_filter([
            $this->backups($team),
            $this->alerts($team, $user),
            $this->updates($user),
            $this->certificates($team),
            $this->securityUpdates($team),
            $this->recoveriesRow($team, $week),
            $this->hardening($servers),
            $this->watchdog($servers, $user),
        ]));

        return new HandledForYouData(
            status: $this->status->for($team, $user),
            servers: $this->servers($servers),
            rows: $rows,
            recoveries: $this->recoveries->for($team, $week, self::RECOVERIES_SHOWN),
            recoveryCount: $this->recoveries->count($team, $week),
        );
    }

    /**
     * @param  Collection<int, Server>  $servers
     * @return list<HandledServerData>
     */
    private function servers(Collection $servers): array
    {
        $workloads = Placement::query()
            ->whereIn('server_id', $servers->pluck('id')->all())
            ->groupBy('server_id')
            ->selectRaw('server_id, count(*) as workloads')
            ->pluck('workloads', 'server_id')
            ->all();
        $steal = $this->steal->forServers(array_values($servers->all()));

        return array_values($servers->map(fn (Server $server): HandledServerData => new HandledServerData(
            id: $server->public_id,
            name: $server->name,
            status: $server->status,
            device: DeviceData::fromServer($server)->kind,
            roles: array_values($server->roles->sortBy(static fn (ServerRole $role): int => (int) array_search($role, ServerRole::cases(), true))->values()->all()),
            isControlPlane: $server->is_control_plane,
            workloads: is_numeric($workloads[$server->id] ?? null) ? (int) $workloads[$server->id] : 0,
            href: Links::server($server),
            cpu: $this->cpu($server, $steal[$server->id] ?? null),
        ))->all());
    }

    /**
     * The server's CPU line (D168), HostSteal's sentence for the last hour:
     * a warning linking to the server while other customers take a
     * sustained share, calm otherwise. Null until the server has reported
     * steal for long enough.
     */
    private function cpu(Server $server, ?HostStealData $steal): ?HandledLineData
    {
        if (! $steal instanceof HostStealData || $steal->line === null) {
            return null;
        }

        return $steal->sustained
            ? new HandledLineData(StatusTone::Warning, $steal->line.'.', Links::server($server))
            : new HandledLineData(StatusTone::Active, $steal->line.'.');
    }

    private function backups(Team $team): HandledRowData
    {
        $href = route('backups.index', absolute: false);

        if (! BackupDestination::query()->where('team_id', $team->id)->exists()) {
            return new HandledRowData(
                key: 'backups',
                title: 'Backups',
                sentence: 'Add a backup destination and every database and volume is backed up each day.',
                tone: StatusTone::Idle,
                href: $href,
                action: 'Add a backup destination',
            );
        }

        $runs = BackupRun::query()
            ->where('team_id', $team->id)
            ->where('status', BackupRunStatus::Succeeded->value);
        $week = (clone $runs)->where('finished_at', '>=', now()->subDays(7))->count();
        $last = $this->stamp((clone $runs)->max('finished_at'));
        $verified = $this->stamp(BackupVerification::query()
            ->whereHas('serviceInstance', static fn (Builder $query) => $query->where('team_id', $team->id))
            ->where('status', VerificationStatus::Passed->value)
            ->max('finished_at'));

        if (! $last instanceof CarbonImmutable) {
            return new HandledRowData(
                key: 'backups',
                title: 'Backups',
                sentence: 'Databases and volumes are backed up each day once you add them.',
                tone: StatusTone::Idle,
                href: $href,
                action: 'Open backups',
            );
        }

        $sentence = 'Last backup '.$this->ago($last).'.';
        $sentence .= $verified instanceof CarbonImmutable ? ' A restore was tested '.$this->ago($verified).'.' : ' Restores are tested weekly.';

        return new HandledRowData(
            key: 'backups',
            title: 'Backups',
            sentence: $sentence,
            tone: StatusTone::Active,
            value: (string) $week,
            unit: $week === 1 ? 'backup this week' : 'backups this week',
            href: $href,
            action: 'Open backups',
        );
    }

    /** Where alerts go (D181); only for people who may change it. */
    private function alerts(Team $team, User $user): ?HandledRowData
    {
        if (! Gate::forUser($user)->allows('create', [AlertChannel::class, $team])) {
            return null;
        }

        $channels = AlertChannel::query()->where('team_id', $team->id)->where('enabled', true)->orderBy('id')->pluck('name')->all();
        $count = count($channels);
        $first = $channels[0] ?? null;

        return new HandledRowData(
            key: 'alerts',
            title: 'Alerts',
            sentence: is_string($first)
                ? "Problems are sent to {$first}".($count > 1 ? ' and '.($count - 1).' more.' : '.')
                : 'Problems only show in the dashboard. A channel also sends them by email, Slack, Discord or webhook.',
            tone: is_string($first) ? StatusTone::Active : StatusTone::Idle,
            href: route('notifications.edit', absolute: false),
            action: is_string($first) ? 'Open Notifications' : 'Add a channel',
        );
    }

    private function updates(User $user): ?HandledRowData
    {
        if (! $user->is_instance_owner) {
            return null;
        }

        $automatic = InstanceSettings::current()->auto_update;

        return new HandledRowData(
            key: 'updates',
            title: 'Updates of launchroom',
            sentence: $automatic
                ? 'New releases are installed at night, after a backup.'
                : 'New releases wait until you install them.',
            tone: $automatic ? StatusTone::Active : StatusTone::Idle,
            href: route('updates.edit', absolute: false),
            action: 'Open Updates',
        );
    }

    private function certificates(Team $team): HandledRowData
    {
        $issued = Domain::query()->where('team_id', $team->id)->where('cert_status', CertStatus::Issued->value);
        $count = (clone $issued)->count();
        $next = $this->stamp((clone $issued)->whereNotNull('cert_expires_at')->min('cert_expires_at'));

        if ($count === 0) {
            return new HandledRowData(
                key: 'certificates',
                title: 'Certificates',
                sentence: 'Every domain gets an HTTPS certificate with automatic renewal.',
                tone: StatusTone::Idle,
            );
        }

        $renews = $next?->subDays(self::RENEW_DAYS);

        return new HandledRowData(
            key: 'certificates',
            title: 'Certificates',
            sentence: match (true) {
                ! $renews instanceof CarbonImmutable => 'Renewed automatically before they expire.',
                $renews->isPast() => 'Renewed automatically before they expire. The next renewal is under way.',
                default => 'Renewed automatically before they expire. The next renewal is '.$renews->diffForHumans(['parts' => 1]).'.',
            },
            tone: StatusTone::Active,
            value: (string) $count,
            unit: $count === 1 ? 'certificate' : 'certificates',
        );
    }

    private function securityUpdates(Team $team): HandledRowData
    {
        $since = now()->subDays(30);
        $deployed = SecurityPatch::query()
            ->where('team_id', $team->id)
            ->where('status', SecurityPatchStatus::Deployed->value)
            ->where('finished_at', '>=', $since);
        $count = (clone $deployed)->count();
        $latest = (clone $deployed)->latest('finished_at')->first(['id', 'name', 'to_version', 'finished_at']);
        $href = Links::security();

        if (! $latest instanceof SecurityPatch || ! $latest->finished_at instanceof CarbonInterface) {
            return new HandledRowData(
                key: 'security_updates',
                title: 'Security updates',
                sentence: 'Apps that build from launchroom’s plan get patch updates for vulnerable packages automatically.',
                tone: StatusTone::Idle,
                href: $href,
                action: 'Open Security',
            );
        }

        return new HandledRowData(
            key: 'security_updates',
            title: 'Security updates',
            sentence: "The last one moved {$latest->name} to {$latest->to_version} ".$this->ago($latest->finished_at).'.',
            tone: StatusTone::Active,
            value: (string) $count,
            unit: $count === 1 ? 'security update in 30 days' : 'security updates in 30 days',
            href: $href,
            action: 'Open Security',
        );
    }

    private function recoveriesRow(Team $team, CarbonImmutable $week): HandledRowData
    {
        $count = $this->recoveries->count($team, $week);

        return new HandledRowData(
            key: 'recoveries',
            title: 'Restarts and rollbacks',
            sentence: $count === 0
                ? 'Nothing needed fixing this week. A service that stops responding is restarted, and a new version that fails after going live is rolled back.'
                : 'A service that stops responding is restarted, and a new version that fails after going live is rolled back.',
            tone: StatusTone::Active,
            value: (string) $count,
            unit: 'fixed this week',
        );
    }

    /**
     * @param  Collection<int, Server>  $servers
     */
    private function hardening(Collection $servers): ?HandledRowData
    {
        $known = [];

        foreach ($servers as $server) {
            $state = $this->hardening->for($server);

            if ($state instanceof ServerHardeningData && $state->securityUpdates instanceof HardeningState) {
                $known[] = [$server, $state->securityUpdates === HardeningState::On && $state->fail2ban === HardeningState::On];
            }
        }

        if ($known === []) {
            return null;
        }

        $on = count(array_filter($known, static fn (array $row): bool => $row[1]));
        $total = count($known);
        $missing = array_values(array_filter($known, static fn (array $row): bool => ! $row[1]));

        return new HandledRowData(
            key: 'hardening',
            title: 'Basic hardening',
            sentence: $on === $total
                ? ($total === 1 ? 'The server installs' : 'Servers install').' security updates each day and block repeated SSH sign-in attempts.'
                : "{$missing[0][0]->name} has no automatic security updates or SSH protection. The server page shows how to set it up.",
            tone: $on === $total ? StatusTone::Active : StatusTone::Idle,
            value: "{$on} of {$total}",
            unit: $total === 1 ? 'server' : 'servers',
            href: $on === $total ? null : Links::server($missing[0][0]),
            action: $on === $total ? null : 'Open '.$missing[0][0]->name,
        );
    }

    /**
     * The watchdog of launchroom's own services, for the team of the
     * dashboard's server.
     *
     * @param  Collection<int, Server>  $servers
     */
    private function watchdog(Collection $servers, User $user): ?HandledRowData
    {
        $server = $servers->first(static fn (Server $server): bool => $server->is_control_plane);
        $health = $server?->control_plane_health;

        if (! $health instanceof ControlPlaneHealthData) {
            return null;
        }

        $last = null;

        foreach ($health->restarts as $restart) {
            $last = $last === null || $restart['at'] > $last['at'] ? $restart : $last;
        }

        return new HandledRowData(
            key: 'watchdog',
            title: 'Watchdog',
            sentence: 'Checks launchroom’s own services every 30 seconds and restarts one that hangs. '.($last === null
                ? 'None has needed a restart.'
                : 'Last time: '.lcfirst(RecoveryWords::watchdogTitle($last['service'], $last['reason'])).', '.$this->ago(CarbonImmutable::parse($last['at'])).'.'),
            tone: StatusTone::Active,
            href: $user->is_instance_owner ? route('system.show', absolute: false) : null,
            action: $user->is_instance_owner ? 'Open System' : null,
        );
    }

    /** An aggregate's timestamp (min/max come back as strings). */
    private function stamp(mixed $value): ?CarbonImmutable
    {
        return is_string($value) || $value instanceof \DateTimeInterface ? CarbonImmutable::parse($value) : null;
    }

    private function ago(CarbonInterface|string $at): string
    {
        return CarbonImmutable::parse($at)->diffForHumans(['parts' => 1]);
    }
}
