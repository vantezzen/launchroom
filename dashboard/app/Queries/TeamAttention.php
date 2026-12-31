<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Attention\AttentionItemData;
use App\Data\Attention\AttentionSummaryData;
use App\Data\Canvas\ProjectSummaryData;
use App\Data\Scaling\ReplicaHintFinding;
use App\Enums\Alerts\AlertRule;
use App\Enums\Alerts\AlertSeverity;
use App\Enums\Alerts\AlertStatus;
use App\Enums\AppUpdates\UpdateCheckStatus;
use App\Enums\DeploymentStatus;
use App\Enums\EnvironmentKind;
use App\Enums\HealthCheckState;
use App\Enums\NodeStatusReason;
use App\Enums\Permission;
use App\Enums\Previews\PreviewStatus;
use App\Enums\ServerRole;
use App\Enums\ServerStatus;
use App\Enums\ServiceKind;
use App\Enums\StatusTone;
use App\Models\Alerts\Alert;
use App\Models\Alerts\AlertChannel;
use App\Models\AppUpdates\AppUpdateCheck;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Placement;
use App\Models\Previews\Preview;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\Team;
use App\Models\User;
use App\Queries\Security\FixGroups;
use App\Support\Scaling\ReplicaHint;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * "Needs attention" on the projects page (docs/08 §13): what in the team needs
 * the user right now, most urgent first, each with a link to the place that
 * fixes it. Failed services come from the project summaries (no second
 * status pass); then servers that are down, waiting for approval or almost
 * full, known problems live apps log (G12), backups that failed or are
 * overdue (open backup alerts; Backups sits in Settings since D114),
 * notification channels whose last message didn't arrive (D175), open
 * security findings that need action, app updates as one row (D106),
 * staged changes waiting to deploy, paused auto-deploy and fork pull requests waiting for approval.
 * Healthy, deploying and idle things never show up here, nor problems
 * older than a week (U26); the page shows three rows and a count.
 */
final readonly class TeamAttention
{
    /** Rows "Needs attention" shows before its summary row (U26). */
    public const int ROWS = 3;

    /** Older problems are left to Activity. */
    public const int MAX_AGE_DAYS = 7;

    public function __construct(
        private StagedChangesView $staged,
        private ServerHealth $health,
    ) {}

    /**
     * @param  list<ProjectSummaryData>  $summaries  ProjectSummaries::for($team)
     * @return list<AttentionItemData>
     */
    public function for(Team $team, User $user, array $summaries): array
    {
        // Nothing older than a week (U26): a problem that old is in Activity.
        // A server that is down stays: it is the team's state right now.
        $since = now()->subDays(self::MAX_AGE_DAYS);

        return array_values(array_filter($this->all($team, $user, $summaries), static fn (AttentionItemData $item): bool => $item->kind === 'server' || ! $item->at instanceof CarbonInterface || $item->at->gte($since)));
    }

    /**
     * Every row however old, most urgent first: the systems badge (D167,
     * App\Queries\SystemStatus) counts what still needs someone, not only
     * this week's. Without `$suggestions` it leaves out what is the user's
     * own work in progress or a suggestion (staged changes, the replica
     * hint), which also skips the staged-changes diff.
     *
     * @param  list<ProjectSummaryData>  $summaries  ProjectSummaries::for($team)
     * @return list<AttentionItemData>
     */
    public function all(Team $team, User $user, array $summaries, bool $suggestions = true): array
    {
        if (! $user->hasTeamPermission($team, Permission::View)) {
            return [];
        }

        $items = [
            ...$this->services($summaries),
            ...$this->servers($team),
            ...$this->runtimeFindings($team),
            ...($suggestions ? $this->replicaHints($team) : []),
            ...$this->backups($team),
            ...($user->hasTeamPermission($team, Permission::ManageAlerts) ? $this->channels($team) : []),
            ...$this->security($team),
            ...$this->updates($team),
            ...$this->environments($team, $suggestions),
            ...$this->previews($team),
        ];

        // Most urgent first, newest first within a state.
        usort($items, static fn (AttentionItemData $a, AttentionItemData $b): int => [$b->state->rank(), $b->at?->getTimestamp() ?? 0] <=> [$a->state->rank(), $a->at?->getTimestamp() ?? 0]);

        return $items;
    }

    /**
     * The projects page's "Needs attention": the three most urgent rows, the app
     * updates row, and how many more there are (one summary row, U26).
     *
     * @param  list<ProjectSummaryData>  $summaries  ProjectSummaries::for($team)
     */
    public function summary(Team $team, User $user, array $summaries): AttentionSummaryData
    {
        $items = $this->for($team, $user, $summaries);
        // App updates are one row that always shows (its list opens from it,
        // Activity doesn't have it); the three most urgent problems come first.
        $updates = array_values(array_filter($items, static fn (AttentionItemData $item): bool => $item->kind === 'update'));
        $problems = array_values(array_filter($items, static fn (AttentionItemData $item): bool => $item->kind !== 'update'));

        return new AttentionSummaryData(
            items: [...array_slice($problems, 0, self::ROWS), ...$updates],
            more: max(0, count($problems) - self::ROWS),
        );
    }

    /**
     * @param  list<ProjectSummaryData>  $summaries
     * @return list<AttentionItemData>
     */
    private function services(array $summaries): array
    {
        $items = [];

        foreach ($summaries as $summary) {
            foreach ($summary->environments as $environment) {
                foreach ($environment->problems as $problem) {
                    // The server's own row says it isn't reporting (one thing, one row).
                    if ($problem->status->reason === NodeStatusReason::ServerUnreachable) {
                        continue;
                    }

                    $items[] = new AttentionItemData(
                        key: "service:{$environment->id}:{$problem->serviceId}",
                        kind: 'service',
                        state: $problem->status->state === StatusTone::Failed ? StatusTone::Failed : StatusTone::Warning,
                        title: $problem->sentence,
                        context: $environment->kind === EnvironmentKind::Production ? $summary->name : "{$summary->name}, {$environment->name}",
                        detail: $problem->status->reason === NodeStatusReason::LastDeployFailed ? 'The previous version is still serving.' : null,
                        at: $problem->status->since,
                        href: $problem->href,
                        action: $problem->link,
                    );
                }
            }
        }

        return $items;
    }

    /**
     * Known problems live apps log while they serve (G12): the deploy went
     * green, but visitors hit them. Only while that deployment is live.
     *
     * @return list<AttentionItemData>
     */
    private function runtimeFindings(Team $team): array
    {
        $items = [];
        $deployments = Deployment::query()
            ->where('deployments.team_id', $team->id)
            ->whereNotNull('runtime_finding')
            ->where('status', DeploymentStatus::Active->value)
            ->with(['serviceInstance.service:id,public_id,name,project_id', 'environment:id,public_id,name,kind,project_id', 'environment.project:id,public_id,name'])
            ->latest('id')
            ->limit(20)
            ->get();

        foreach ($deployments as $deployment) {
            $finding = $deployment->runtime_finding;
            $instance = $deployment->serviceInstance;

            if ($finding === null || $instance->active_deployment_id !== $deployment->id) {
                continue;
            }

            $environment = $deployment->environment;
            $project = $environment->project;
            $service = $instance->service;

            $items[] = new AttentionItemData(
                key: "runtime:{$deployment->public_id}",
                kind: 'service',
                state: StatusTone::Warning,
                title: "{$service->name}: {$finding->title}",
                context: $environment->kind === EnvironmentKind::Production ? $project->name : "{$project->name}, {$environment->name}",
                detail: $finding->fix,
                at: CarbonImmutable::parse($finding->at),
                href: route('projects.services.show', [$project->public_id, $environment->public_id, $service->public_id, 'logs'], absolute: false),
                action: 'Open',
            );
        }

        return $items;
    }

    /**
     * The CPU-bound insight (D153) once it has held for a day without a
     * break: a calm row, never a notification. Shorter runs stay on the
     * service panel and Analytics → Resources.
     *
     * @return list<AttentionItemData>
     */
    private function replicaHints(Team $team): array
    {
        $items = [];
        $instances = ServiceInstance::query()
            ->where('service_instances.team_id', $team->id)
            ->whereNotNull('replica_hint')
            ->whereNull('removed_at')
            ->with(['service:id,public_id,name,project_id', 'environment:id,public_id,name,kind,project_id', 'environment.project:id,public_id,name'])
            ->limit(20)
            ->get();

        foreach ($instances as $instance) {
            $finding = $instance->replica_hint;

            if (! $finding instanceof ReplicaHintFinding || ! ReplicaHints::visible($instance)) {
                continue;
            }

            $since = CarbonImmutable::parse($finding->since);

            if ($since->greaterThan(now()->subHours(ReplicaHint::SUSTAINED_HOURS))) {
                continue;
            }

            $environment = $instance->environment;
            $project = $environment->project;
            $service = $instance->service;

            $items[] = new AttentionItemData(
                key: "replicas:{$environment->public_id}:{$service->public_id}",
                kind: 'scaling',
                state: StatusTone::Staged,
                title: "{$service->name} could use another replica",
                context: $environment->kind === EnvironmentKind::Production ? $project->name : "{$project->name}, {$environment->name}",
                detail: 'CPU-bound for '.$since->diffForHumans(now(), CarbonInterface::DIFF_ABSOLUTE).', and another replica fits.',
                at: CarbonImmutable::parse($finding->evaluatedAt),
                href: route('projects.services.show', [$project->public_id, $environment->public_id, $service->public_id], absolute: false),
                action: 'Open',
            );
        }

        return $items;
    }

    /**
     * @return list<AttentionItemData>
     */
    private function servers(Team $team): array
    {
        $items = [];
        $servers = Server::query()
            ->where('team_id', $team->id)
            ->notRevoked()
            ->orderBy('name')
            ->get();

        foreach ($servers as $server) {
            $href = route('servers.show', [$server->public_id], absolute: false);

            if ($server->status->isDown()) {
                // No services and no public traffic: nobody is affected.
                $empty = ! $server->hasRole(ServerRole::Edge) && ! Placement::query()->present()->where('server_id', $server->id)->exists();
                $items[] = new AttentionItemData(
                    key: "server:{$server->public_id}",
                    kind: 'server',
                    state: $empty ? StatusTone::Warning : StatusTone::Failed,
                    title: "{$server->name} is ".strtolower($server->status->label()),
                    context: null,
                    detail: $empty ? 'Nothing runs there.' : 'Services placed there may be down.',
                    at: $server->last_seen_at,
                    href: $href,
                    action: 'Open',
                );

                continue;
            }

            if ($server->status === ServerStatus::PendingApproval) {
                $items[] = new AttentionItemData(
                    key: "server:{$server->public_id}",
                    kind: 'server',
                    state: StatusTone::Staged,
                    title: "{$server->name} is waiting for approval",
                    context: null,
                    detail: null,
                    at: $server->enrolled_at,
                    href: $href,
                    action: 'Review',
                );

                continue;
            }

            foreach ($this->health->evaluate($server)->checks as $check) {
                if ($check->key === 'disk' && in_array($check->state, [HealthCheckState::Warning, HealthCheckState::Critical], true)) {
                    $items[] = new AttentionItemData(
                        key: "server-disk:{$server->public_id}",
                        kind: 'server',
                        state: $check->state === HealthCheckState::Critical ? StatusTone::Failed : StatusTone::Warning,
                        title: "{$server->name} is running out of disk space",
                        context: null,
                        detail: $check->summary ?? $check->value,
                        at: null,
                        // Straight to the service that fills it, when one does (D169).
                        href: $check->href ?? $href,
                        action: $check->action ?? 'Open',
                    );
                }
            }
        }

        return $items;
    }

    /**
     * Backups that failed, failed their check, are overdue or whose archive
     * lags: the open backup alerts (docs/14 §10.6), launchroom's own
     * included. Each links to where it's fixed (the service's Backups
     * settings, or Settings → Backups).
     *
     * @return list<AttentionItemData>
     */
    private function backups(Team $team): array
    {
        return array_values(Alert::query()
            ->where('team_id', $team->id)
            ->where('rule', AlertRule::BackupFailed->value)
            ->where('status', AlertStatus::Firing->value)
            ->with(['environment:id,public_id,name,kind,project_id', 'environment.project:id,public_id,name'])
            ->latest('opened_at')
            ->limit(10)
            ->get()
            ->map(static function (Alert $alert): AttentionItemData {
                $environment = $alert->environment;

                return new AttentionItemData(
                    key: "backup:{$alert->public_id}",
                    kind: 'backup',
                    state: $alert->severity === AlertSeverity::Critical ? StatusTone::Failed : StatusTone::Warning,
                    title: $alert->title,
                    context: match (true) {
                        ! $environment instanceof Environment => null,
                        $environment->kind === EnvironmentKind::Production => $environment->project->name,
                        default => "{$environment->project->name}, {$environment->name}",
                    },
                    detail: null,
                    at: $alert->opened_at,
                    href: $alert->href ?? route('backups.index', absolute: false),
                    action: 'See why',
                );
            })
            ->all());
    }

    /**
     * Enabled notification channels whose last message didn't arrive
     * (D175): alerts go nowhere until someone fixes them. No time on the
     * row, so it stays for as long as the channel is broken.
     *
     * @return list<AttentionItemData>
     */
    private function channels(Team $team): array
    {
        return array_values(AlertChannel::query()
            ->where('team_id', $team->id)
            ->where('enabled', true)
            ->where('last_delivery_ok', false)
            ->orderBy('id')
            ->get()
            ->map(static fn (AlertChannel $channel): AttentionItemData => new AttentionItemData(
                key: "channel:{$channel->public_id}",
                kind: 'channel',
                state: StatusTone::Warning,
                title: "Notifications to {$channel->name} don’t arrive",
                context: null,
                detail: $channel->last_error,
                at: null,
                href: route('notifications.edit', absolute: false),
                action: 'See why',
            ))
            ->all());
    }

    /**
     * @return list<AttentionItemData>
     */
    private function security(Team $team): array
    {
        // One per package to update, like the sidebar badge and the Security hero (docs/22 §9).
        $count = FixGroups::count($team->id);

        if ($count === 0) {
            return [];
        }

        return [new AttentionItemData(
            key: 'security',
            kind: 'security',
            state: StatusTone::Warning,
            title: $count === 1 ? '1 security fix needed' : "{$count} security fixes needed",
            context: null,
            detail: null,
            at: null,
            href: route('security.index', absolute: false),
            action: 'Review',
        )];
    }

    /**
     * App updates (D106) as one row (U26): how many image services have a
     * newer release, and whether one of them fell more than a year behind
     * (then it is a warning, else a quiet row). The list itself opens from
     * the row on the projects page.
     *
     * @return list<AttentionItemData>
     */
    private function updates(Team $team): array
    {
        $checks = AppUpdateCheck::query()
            ->where('team_id', $team->id)
            ->where('status', UpdateCheckStatus::Available->value)
            ->whereHas('serviceInstance', static fn (Builder $query) => $query->whereNull('removed_at')
                ->whereHas('service', static fn (Builder $service) => $service->where('kind', ServiceKind::Image->value))
                ->whereHas('environment', static fn (Builder $environment) => $environment->where('kind', '!=', EnvironmentKind::Preview->value)))
            ->get(['id', 'running_published_at']);

        $count = $checks->count();

        if ($count === 0) {
            return [];
        }

        $behind = $checks->filter(static fn (AppUpdateCheck $check): bool => $check->running_published_at !== null && $check->running_published_at->lte(now()->subYear()))->count();

        return [new AttentionItemData(
            key: 'updates',
            kind: 'update',
            state: $behind > 0 ? StatusTone::Warning : StatusTone::Idle,
            title: $count === 1 ? '1 app has an update' : "{$count} apps have updates",
            context: null,
            detail: match (true) {
                $behind === 0 => null,
                $behind === 1 && $count === 1 => 'It runs a version more than a year old.',
                $behind === 1 => 'One runs a version more than a year old.',
                default => "{$behind} run versions more than a year old.",
            },
            at: null,
            href: route('projects.index', ['updates' => 1], absolute: false),
            action: 'Review',
        )];
    }

    /**
     * Staged changes waiting to deploy and paused auto-deploy, per
     * persistent environment.
     *
     * @return list<AttentionItemData>
     */
    private function environments(Team $team, bool $staged = true): array
    {
        $items = [];
        $environments = Environment::query()
            ->where('team_id', $team->id)
            ->where('kind', '!=', EnvironmentKind::Preview->value)
            ->with(['project', 'lastAppliedRevision'])
            ->orderBy('project_id')
            ->orderBy('id')
            ->get();
        $counts = $staged ? $this->staged->counts($environments) : [];

        foreach ($environments as $environment) {
            $project = $environment->project;
            $context = $environment->kind === EnvironmentKind::Production ? $project->name : "{$project->name}, {$environment->name}";
            $canvas = route('projects.canvas', [$project->public_id, $environment->public_id], absolute: false);

            if ($environment->auto_deploy_paused) {
                $items[] = new AttentionItemData(
                    key: "paused:{$environment->public_id}",
                    kind: 'paused',
                    state: StatusTone::Idle,
                    title: 'Auto-deploy is paused after a rollback',
                    context: $context,
                    detail: 'New pushes won’t go live until you resume it.',
                    at: null,
                    href: $canvas,
                    action: 'Open',
                );
            }

            $count = $counts[$environment->id] ?? 0;

            if ($count > 0) {
                $items[] = new AttentionItemData(
                    key: "staged:{$environment->public_id}",
                    kind: 'staged',
                    state: StatusTone::Staged,
                    title: $count === 1 ? '1 change is waiting to deploy' : "{$count} changes are waiting to deploy",
                    context: $context,
                    detail: null,
                    at: null,
                    href: route('staged-changes.show', [$project->public_id, $environment->public_id], absolute: false),
                    action: 'Review',
                );
            }
        }

        return $items;
    }

    /**
     * @return list<AttentionItemData>
     */
    private function previews(Team $team): array
    {
        return array_values(Preview::query()
            ->where('team_id', $team->id)
            ->where('status', PreviewStatus::AwaitingApproval->value)
            ->with('project:id,public_id,name')
            ->latest('last_activity_at')
            ->get()
            ->map(static fn (Preview $preview): AttentionItemData => new AttentionItemData(
                key: "preview:{$preview->public_id}",
                kind: 'preview',
                state: StatusTone::Staged,
                title: "Pull request #{$preview->pr_number} from a fork is waiting for approval",
                context: $preview->project->name,
                detail: $preview->title,
                at: $preview->last_activity_at,
                href: route('projects.previews', [$preview->project->public_id], absolute: false),
                action: 'Review',
            ))
            ->all());
    }
}
