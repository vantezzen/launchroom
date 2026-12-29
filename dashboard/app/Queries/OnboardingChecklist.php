<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Alerts\AlertChannelData;
use App\Data\Backups\RecoveryKitStatusData;
use App\Data\Instance\FirstAppData;
use App\Data\Instance\OnboardingAlertsData;
use App\Data\Instance\OnboardingData;
use App\Data\Instance\OnboardingNextData;
use App\Data\Instance\OnboardingProgressData;
use App\Data\Instance\OnboardingStateData;
use App\Data\Instance\OnboardingStepData;
use App\Data\Instance\TeamOnboardingStateData;
use App\Data\Mail\MailProviderData;
use App\Data\Servers\ServerData;
use App\Data\SitePreviews\SitePreviewData;
use App\Enums\Alerts\AlertChannelKind;
use App\Enums\Alerts\AlertDeliveryStatus;
use App\Enums\DomainKind;
use App\Enums\Git\GitConnectionStatus;
use App\Enums\Instance\OnboardingScope;
use App\Enums\Instance\OnboardingStep;
use App\Enums\Instance\OnboardingStepStatus;
use App\Enums\ServerStatus;
use App\Models\Alerts\AlertChannel;
use App\Models\Backups\BackupDestination;
use App\Models\Deployment;
use App\Models\Git\GitConnection;
use App\Models\Git\GitHubApp;
use App\Models\Git\GitHubInstallation;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Server;
use App\Models\ServerIngressSwitch;
use App\Models\ServiceInstance;
use App\Models\SitePreview;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Services\Dns\EdgeAddresses;
use App\Support\Auth\OutgoingMail;
use App\Support\GeneratedHostname;
use App\Support\Metrics\Cast;
use App\Support\Network\ServerAddress;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Laravel\Fortify\Features;

/**
 * The first-run checklist (docs/08 §3.1, U07) in the order server, first app
 * (on the free address), your own domain, deploys on every push, backups off
 * the server with automatic updates, alerts. Each step is derived from real state: the server is connected,
 * the first app is live (FirstApp), not just created, the platform domain
 * was confirmed after the DNS check (`domainConfirmed`), GitHub is installed,
 * backups are set up (team storage, and for the instance owner launchroom's
 * own storage and a confirmed recovery kit, all from the one setup on the
 * Backups page, and a decision about automatic updates, which need that
 * backup), and a channel delivered a message (D181).
 *
 * Two scopes (U06): the instance owner's checklist (every step; the server
 * is the control plane; stored in `instance_settings.onboarding`), and a
 * team owner's who may add servers to the current team (no platform domain,
 * the server is one of the team's own; stored per team in its `teams`
 * entry). Everyone else has none. A skipped step never counts as done (D109).
 */
final readonly class OnboardingChecklist
{
    public function __construct(
        private EdgeAddresses $edges,
        private SmallServerHint $smallServer,
        private FirstApp $firstApp,
        private TeamServerReadiness $readiness,
        private OutageCoverage $outage,
        private UpdatesPage $updates,
    ) {}

    /**
     * Whose checklist $user sees for $team, or null: none (a 403).
     */
    public function scopeFor(User $user, ?Team $team): ?OnboardingScope
    {
        if ($user->is_instance_owner === true) {
            return OnboardingScope::Instance;
        }

        return $team instanceof Team && Gate::forUser($user)->allows('create', [Server::class, $team])
            ? OnboardingScope::Team
            : null;
    }

    /**
     * The user's current team (the session's user model may be partial in
     * strict mode, so the id is read fresh).
     */
    public function teamOf(User $user): ?Team
    {
        $teamId = User::query()->whereKey($user->id)->value('current_team_id');

        return is_int($teamId) ? Team::query()->whereKey($teamId)->first() : null;
    }

    public function for(User $user, ?OnboardingScope $scope = null): OnboardingData
    {
        $settings = InstanceSettings::current();
        $team = $this->teamOf($user);
        $scope ??= $this->scopeFor($user, $team) ?? OnboardingScope::Instance;
        ['server' => $server, 'app' => $app, 'installation' => $installation, 'gitConnection' => $gitConnection, 'recoveryKit' => $recoveryKit, 'teamStorage' => $teamStorage, 'projectCount' => $projectCount, 'firstApp' => $firstApp, 'steps' => $steps, 'stored' => $stored, 'besideProxy' => $besideProxy] = $this->state($settings, $scope, $team);
        $down = $team instanceof Team ? $this->downServers($team) : ['servers' => [], 'count' => 0];
        $liveInstance = $this->liveInstance($firstApp);
        $githubConnected = $installation instanceof GitHubInstallation;
        $ipv4 = ServerAddress::ipv4($server?->public_ipv4);
        $address = $ipv4 ?? ServerAddress::ipv6($server?->public_ipv6);

        return new OnboardingData(
            steps: $steps,
            progress: $this->progress($stored, $steps),
            server: $server instanceof Server ? ServerData::fromServer($server) : null,
            serverAddress: $address,
            githubConnected: $githubConnected,
            githubAppName: $app?->name,
            appsDomain: $settings->apps_domain,
            edgeAddresses: $this->edges->addresses(null),
            freeWildcard: $ipv4 === null ? null : GeneratedHostname::sslipWildcard($ipv4),
            dashboardHost: (string) parse_url(config()->string('app.url'), PHP_URL_HOST),
            teamBackupsConfigured: $teamStorage,
            recoveryKit: $recoveryKit,
            projectCount: $projectCount,
            canCreateProject: $team instanceof Team && Gate::forUser($user)->allows('create', [Project::class, $team]),
            githubInstallUrl: $app instanceof GitHubApp ? $app->installUrl().'?state=onboarding' : null,
            githubAccount: $installation?->account_login,
            githubRepositories: is_numeric($installation?->getAttribute('repositories_count')) ? (int) $installation->getAttribute('repositories_count') : 0,
            gitConnection: $gitConnection?->name,
            gitProvider: $gitConnection?->provider,
            canConnectGitHub: $team instanceof Team && Gate::forUser($user)->allows('create', [GitHubApp::class, $team]),
            recommendTwoFactor: $this->recommendTwoFactor($settings, $user),
            appsDomainVerified: $settings->onboarding?->verified($settings->apps_domain),
            smallServerHint: $team instanceof Team ? $this->smallServer->for($user, $team) : null,
            firstApp: $firstApp,
            whatsNext: $this->whatsNext($user, $team, $liveInstance),
            scope: $scope,
            serverReadiness: $team instanceof Team ? $this->readiness->for($team, $user) : null,
            downServers: $down['servers'],
            downServerCount: $down['count'],
            besideProxy: $besideProxy,
            dnsProvider: $settings->dns_provider !== null,
            alerts: $team instanceof Team ? $this->alerts($user, $team) : new OnboardingAlertsData,
            updates: $scope === OnboardingScope::Instance ? $this->updates->preferences() : null,
            canManageBackups: $team instanceof Team && Gate::forUser($user)->allows('create', [BackupDestination::class, $team]),
            backupDestinationName: $team instanceof Team ? $this->destinationName($team) : null,
            sitePreview: $this->sitePreview($liveInstance, $firstApp),
        );
    }

    /**
     * Next steps (D109): offered only to someone who may do it, and only
     * while it isn't done.
     */
    private function whatsNext(User $user, ?Team $team, ?ServiceInstance $instance): OnboardingNextData
    {
        $gate = Gate::forUser($user);

        return new OnboardingNextData(
            customDomain: $instance instanceof ServiceInstance
                && $gate->allows('update', $instance->service)
                && ! $instance->domains()->where('kind', DomainKind::Custom)->exists(),
            invite: $team instanceof Team
                && $gate->allows('create', [TeamInvitation::class, $team])
                && $team->memberships()->count() <= 1,
        );
    }

    private function liveInstance(?FirstAppData $firstApp): ?ServiceInstance
    {
        return $firstApp?->state === 'live'
            ? ServiceInstance::query()
                ->whereHas('service', static fn (Builder $query) => $query->where('public_id', $firstApp->serviceId))
                ->whereHas('environment', static fn (Builder $query) => $query->where('public_id', $firstApp->environmentId))
                ->with(['service', 'activeDeployment.sitePreview'])
                ->first()
            : null;
    }

    /** The first app's picture (D166) beside its server once nothing is left. */
    private function sitePreview(?ServiceInstance $instance, ?FirstAppData $firstApp): ?SitePreviewData
    {
        $deployment = $instance?->activeDeployment;

        return $deployment instanceof Deployment && $deployment->sitePreview instanceof SitePreview && $firstApp instanceof FirstAppData
            ? SitePreviewData::fromModel($deployment->sitePreview, $firstApp->projectId, $firstApp->environmentId, $deployment->public_id)
            : null;
    }

    private function destinationName(Team $team): ?string
    {
        $name = BackupDestination::query()->where('team_id', $team->id)->orderBy('id')->value('name');

        return is_string($name) ? $name : null;
    }

    private function alerts(User $user, Team $team): OnboardingAlertsData
    {
        $gate = Gate::forUser($user);
        $canManage = $gate->allows('create', [AlertChannel::class, $team]);
        $mailConfigured = OutgoingMail::configured();
        $canSetUpEmail = $gate->allows('manageInstance');

        return new OnboardingAlertsData(
            channels: array_values(AlertChannel::query()->where('team_id', $team->id)->orderBy('id')->get()
                ->map(static fn (AlertChannel $channel): AlertChannelData => AlertChannelData::fromChannel($channel, $gate->allows('update', $channel)))->all()),
            canManage: $canManage,
            mailConfigured: $mailConfigured,
            canSetUpEmail: $canSetUpEmail,
            mailProviders: $canManage && $canSetUpEmail && ! $mailConfigured ? MailProviderData::offered() : [],
            defaultEmail: $user->email,
            outage: $this->outage->for($user, $team),
        );
    }

    /**
     * Whether a message reached a channel of the team. A later failure is
     * Needs attention's to report (D175); it doesn't reopen the step while
     * the earlier delivery is on record.
     */
    private function alertsArrive(Team $team): bool
    {
        return AlertChannel::query()
            ->where('team_id', $team->id)
            ->where('enabled', true)
            ->unless(OutgoingMail::configured(), static fn (Builder $query) => $query->where('kind', '!=', AlertChannelKind::Email->value))
            ->where(static fn (Builder $query) => $query
                ->where('last_delivery_ok', true)
                ->orWhereHas('deliveries', static fn (Builder $delivery) => $delivery->where('status', AlertDeliveryStatus::Sent->value)))
            ->exists();
    }

    private function recommendTwoFactor(InstanceSettings $settings, User $user): bool
    {
        if (! Features::canManageTwoFactorAuthentication()) {
            return false;
        }

        $confirmed = User::query()->whereKey($user->id)->whereNotNull('two_factor_confirmed_at')->exists();

        return ! $confirmed && ! in_array($user->id, $settings->onboarding->twoFactorDismissed ?? [], true);
    }

    /**
     * The sidebar's "Get started" (shared prop) and the redirect after sign-in.
     * Instance owners keep it until the checklist is complete or removed
     * (D109). A team owner gets it only while the team has no connected
     * server or no live app yet (U06): a team that already deploys isn't
     * sent back to a checklist; the page itself stays reachable.
     */
    public function progressFor(mixed $user): ?OnboardingProgressData
    {
        if (! $user instanceof User) {
            return null;
        }

        $team = $this->teamOf($user);
        $scope = $this->scopeFor($user, $team);

        if (! $scope instanceof OnboardingScope) {
            return null;
        }

        // Only what the steps need: the rest of the checklist page (edge
        // addresses, the small-server hint, …) would cost queries on every page.
        $settings = InstanceSettings::current();
        ['steps' => $steps, 'stored' => $stored] = $this->state($settings, $scope, $team);

        if ($scope === OnboardingScope::Team) {
            $required = array_filter($steps, static fn (OnboardingStepData $step): bool => in_array($step->id, [OnboardingStep::Server, OnboardingStep::Project], true));
            $started = array_filter($required, static fn (OnboardingStepData $step): bool => $step->status === OnboardingStepStatus::Done);

            if (count($started) === count($required)) {
                return null;
            }
        }

        return $this->progress($stored, $steps);
    }

    /**
     * What the steps are derived from, shared by the checklist page and the
     * sidebar's progress so both always agree.
     *
     * @return array{server: Server|null, app: GitHubApp|null, installation: GitHubInstallation|null, gitConnection: GitConnection|null, recoveryKit: RecoveryKitStatusData, teamStorage: bool, projectCount: int, firstApp: FirstAppData|null, steps: list<OnboardingStepData>, stored: OnboardingStateData|TeamOnboardingStateData, besideProxy: bool}
     */
    private function state(InstanceSettings $settings, OnboardingScope $scope, ?Team $team): array
    {
        $instance = $scope === OnboardingScope::Instance;
        $onboarding = $settings->onboarding ?? new OnboardingStateData;
        $stored = $instance || ! $team instanceof Team ? $onboarding : $onboarding->forTeam($team->id);
        $server = $instance ? Server::currentControlPlane() : ($team instanceof Team ? $this->teamServer($team) : null);
        $app = $team instanceof Team ? GitHubApp::query()->where('team_id', $team->id)->orderBy('id')->first() : null;
        $installation = $app instanceof GitHubApp ? GitHubInstallation::query()
            ->where('github_app_id', $app->id)
            ->whereNull('removed_at')
            ->whereNull('suspended_at')
            ->withCount('repositories')
            ->orderBy('id')
            ->first() : null;
        // GitLab and Gitea deliver pushes too.
        $gitConnection = $installation === null && $team instanceof Team ? GitConnection::query()
            ->where('team_id', $team->id)
            ->where('status', GitConnectionStatus::Active->value)
            ->orderBy('id')
            ->first() : null;
        $recoveryKit = RecoveryKitStatusData::fromSettings($settings, BackupDestination::forInstance() instanceof BackupDestination);
        // One query for both: every page's sidebar asks.
        $owned = $team instanceof Team ? Project::query()->where('team_id', $team->id)->toBase()
            ->selectRaw('count(*) as projects')
            ->selectSub(BackupDestination::query()->where('team_id', $team->id)->selectRaw('count(*)'), 'destinations')
            ->first() : null;
        $teamStorage = Cast::id($owned->destinations ?? null) > 0;
        $projectCount = Cast::id($owned->projects ?? null);
        $firstApp = $team instanceof Team && $projectCount > 0 ? $this->firstApp->for($team, $this->seen($stored)) : null;

        // Beside another proxy (D141): certificates can only come through the
        // DNS provider until the switch, so the domain step needs one and
        // can't be skipped.
        $besideProxy = $instance && ServerIngressSwitch::controlPlaneBesideProxy();
        $skipped = $besideProxy ? array_values(array_diff($stored->skipped, [OnboardingStep::Domain->value])) : $stored->skipped;

        $steps = $this->steps($scope, $skipped, [
            OnboardingStep::Server->value => $server instanceof Server && $server->status === ServerStatus::Online,
            // Live, not just created: a running or failed first deploy isn't done.
            OnboardingStep::Project->value => $firstApp?->state === 'live',
            // Done once the owner continued after the DNS check (saving alone isn't).
            OnboardingStep::Domain->value => $settings->onboarding?->confirmed($settings->apps_domain) === true
                && (! $besideProxy || $settings->dns_provider !== null),
            OnboardingStep::Github->value => $installation instanceof GitHubInstallation || $gitConnection instanceof GitConnection,
            // One setup (Backups page) connects storage for the team's data and,
            // for the instance owner, for launchroom itself, then the recovery kit.
            // Automatic updates need that backup, so the step also asks about them.
            OnboardingStep::Backups->value => $teamStorage && (! $instance || (! $recoveryKit->needsAttention && ($settings->auto_update || $onboarding->manualUpdates))),
            OnboardingStep::Alerts->value => $team instanceof Team && $this->alertsArrive($team),
        ]);

        if ($besideProxy) {
            $steps = array_map(static fn (OnboardingStepData $step): OnboardingStepData => $step->id === OnboardingStep::Domain
                ? new OnboardingStepData(id: $step->id, status: $step->status, skippable: false)
                : $step, $steps);
        }

        return ['server' => $server, 'app' => $app, 'installation' => $installation, 'gitConnection' => $gitConnection, 'recoveryKit' => $recoveryKit, 'teamStorage' => $teamStorage, 'projectCount' => $projectCount, 'firstApp' => $firstApp, 'steps' => $steps, 'stored' => $stored, 'besideProxy' => $besideProxy];
    }

    private function seen(OnboardingStateData|TeamOnboardingStateData $stored): bool
    {
        return $stored->firstAppSeenAt !== null;
    }

    /**
     * A team owner's server step: the team's first online server, else its
     * first approved one (down), else none.
     */
    private function teamServer(Team $team): ?Server
    {
        return Server::query()
            ->where('team_id', $team->id)
            ->notRevoked()
            ->whereIn('status', ServerStatus::approved())
            ->orderByRaw('case when status = ? then 0 else 1 end', [ServerStatus::Online->value])
            ->orderBy('id')
            ->first();
    }

    /**
     * The team's approved servers that stopped reporting (U07): the hero
     * names them instead of saying "ready".
     *
     * @return array{servers: list<ServerData>, count: int}
     */
    private function downServers(Team $team): array
    {
        $query = Server::query()
            ->where('team_id', $team->id)
            ->notRevoked()
            ->whereIn('status', ServerStatus::down());

        return [
            'servers' => array_values($query->clone()->orderBy('name')->limit(3)->get()->map(static fn (Server $server): ServerData => ServerData::fromServer($server))->all()),
            'count' => $query->count(),
        ];
    }

    /**
     * @param  list<string>  $skipped
     * @param  array<string, bool>  $done
     * @return list<OnboardingStepData>
     */
    private function steps(OnboardingScope $scope, array $skipped, array $done): array
    {
        return array_map(static fn (OnboardingStep $step): OnboardingStepData => new OnboardingStepData(
            id: $step,
            status: match (true) {
                $done[$step->value] ?? false => OnboardingStepStatus::Done,
                in_array($step->value, $skipped, true) => OnboardingStepStatus::Skipped,
                default => OnboardingStepStatus::Pending,
            },
            skippable: $step->skippable(),
        ), OnboardingStep::for($scope));
    }

    /**
     * @param  list<OnboardingStepData>  $steps
     */
    private function progress(OnboardingStateData|TeamOnboardingStateData $stored, array $steps): OnboardingProgressData
    {
        $count = static fn (OnboardingStepStatus $status): int => count(array_filter($steps, static fn (OnboardingStepData $step): bool => $step->status === $status));
        $done = $count(OnboardingStepStatus::Done);
        $skipped = $count(OnboardingStepStatus::Skipped);

        return new OnboardingProgressData(
            done: $done,
            skipped: $skipped,
            total: count($steps),
            settled: $done + $skipped === count($steps),
            complete: $done === count($steps),
            dismissed: $stored->dismissedAt !== null,
        );
    }
}
