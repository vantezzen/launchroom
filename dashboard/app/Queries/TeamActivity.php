<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Activity\ActivityEntryData;
use App\Data\Activity\ActivityFiltersData;
use App\Data\Activity\ActivityOpenAlertsData;
use App\Data\Systems\RecoveryStoryData;
use App\Enums\ActorType;
use App\Enums\Alerts\AlertRule;
use App\Enums\Alerts\AlertSeverity;
use App\Enums\Alerts\AlertStatus;
use App\Enums\AppUpdates\AppUpdateStatus;
use App\Enums\AuditAction;
use App\Enums\DeploymentStatus;
use App\Enums\DeploymentTrigger;
use App\Enums\Hibernation\HibernationEventKind;
use App\Enums\PromotionKind;
use App\Enums\Transfers\CopyRunStatus;
use App\Models\Alerts\Alert;
use App\Models\AppUpdates\AppUpdate;
use App\Models\AuditEvent;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\EnvironmentPromotion;
use App\Models\Hibernation\HibernationEvent;
use App\Models\Project;
use App\Models\Recoveries\Recovery;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\Transfers\DataCopyRun;
use App\Models\User;
use App\Support\Hibernation\FreedMemory;
use App\Support\Links;
use App\Support\Recoveries\RecoveryWords;
use Carbon\CarbonInterval;
use Illuminate\Support\Collection;

/**
 * The activity feed (team page in the sidebar, project filter; direction.md
 * §5.4, docs/08): deployments grouped by commit or revision ("mara deployed
 * api and web to production"), rollbacks, promotions, environments created
 * from others, plus a few audit events (project and service created, server
 * approved, member joined). Team-scoped by construction: every source is
 * filtered by the team's projects or `team_id`. Newest first; the page
 * groups by day. Built from domain tables; the audit log keeps the full
 * trail.
 */
final readonly class TeamActivity
{
    /** Open alerts sent with the pinned group (its count is exact). */
    public const int OPEN_SHOWN = 20;

    /** Security alerts opened this many seconds apart belong to one scan (one row). */
    private const int SECURITY_BURST = 1800;

    /** Deployments of one group start within this many seconds of each other. */
    private const int GROUP_WINDOW = 600;

    public function __construct(private RecoveryStories $recoveries = new RecoveryStories) {}

    /**
     * The feed, newest first: at most `$filters->limit + 1` entries, so the
     * page knows whether "Load older" has anything to load.
     *
     * @return list<ActivityEntryData>
     */
    public function get(int $teamId, ActivityFiltersData $filters): array
    {
        $limit = $filters->limit + 1;
        $projects = Project::query()
            ->where('team_id', $teamId)
            ->when($filters->project !== null, static fn ($q) => $q->where('public_id', $filters->project))
            ->get(['id', 'public_id', 'name'])
            ->keyBy('id');

        $kinds = $filters->kind === null ? null : ActivityFiltersData::GROUPS[$filters->kind];
        $wants = static fn (string $kind): bool => $kinds === null || in_array($kind, $kinds, true);
        // Alerts (docs/15 §3.6) include servers, so they don't need a project.
        $alerts = $wants('alert') ? $this->alerts($teamId, $projects, $filters->project !== null, $filters->state === 'open', $limit) : [];

        // launchroom's own watchdog (D90) restarts aren't about a project.
        if ($wants('recovery') && $filters->project === null) {
            array_push($alerts, ...$this->watchdog($teamId));
        }

        if ($projects->isEmpty()) {
            return array_slice($alerts, 0, $limit);
        }

        $environments = Environment::query()
            ->whereIn('project_id', $projects->keys()->all())
            ->get(['id', 'public_id', 'name', 'project_id'])
            ->keyBy('id');

        $entries = $alerts;

        if ($wants('deploy') || $wants('rollback') || $wants('redeploy')) {
            array_push($entries, ...$this->deployments($environments, $projects, $wants, $limit));
        }

        if ($wants('update')) {
            array_push($entries, ...$this->updates($environments, $projects, $limit));
        }

        if ($wants('copy')) {
            array_push($entries, ...$this->copies($environments, $projects, $limit));
        }

        if ($wants('promotion') || $wants('created')) {
            array_push($entries, ...$this->promotions($environments, $projects, $wants, $limit));
        }

        if ($wants('service') || $wants('project') || $wants('server') || $wants('member')) {
            array_push($entries, ...$this->audit($teamId, $projects, $filters->project !== null, $wants, $limit));
        }

        if ($wants('service')) {
            array_push($entries, ...$this->hibernation($teamId, $environments, $projects, $limit));
        }

        if ($wants('recovery')) {
            array_push($entries, ...$this->restarts($teamId, $environments, $projects, $limit));
        }

        usort($entries, static fn (ActivityEntryData $a, ActivityEntryData $b): int => [$b->at, $b->id] <=> [$a->at, $a->id]);

        return array_slice($this->mergeServices($entries), 0, $limit);
    }

    /**
     * The alerts still firing (U41): the pinned group above the feed. The
     * most urgent first (critical, then newest); security alerts fold into
     * one "N security updates" row per scan, as in the feed. The newest
     * OPEN_SHOWN × 5 are enough to find the most urgent rows.
     */
    public function openAlerts(int $teamId, ?int $projectId = null): ActivityOpenAlertsData
    {
        $firing = static fn () => Alert::query()
            ->where('team_id', $teamId)
            ->where('status', AlertStatus::Firing->value)
            // An available update (D106) is news, not a problem (as in ShellSignals).
            ->where('rule', '!=', AlertRule::UpdateAvailable->value)
            ->when($projectId !== null, static fn ($q) => $q->where('project_id', $projectId));

        $alerts = $firing()
            ->with(['project:id,public_id,name', 'environment:id,public_id,name'])
            ->latest('opened_at')
            ->limit(self::OPEN_SHOWN * 5)
            ->get();

        $entries = array_map(
            fn (array $burst): ActivityEntryData => count($burst) > 1 ? $this->securityEntry($burst) : $this->alertEntry($burst[0]),
            $this->securityBursts($alerts),
        );
        usort($entries, static fn (ActivityEntryData $a, ActivityEntryData $b): int => [$b->severity === 'critical', $b->at] <=> [$a->severity === 'critical', $a->at]);

        // The count is alerts, like the sidebar's and More's; the rows fold scans.
        return new ActivityOpenAlertsData(
            total: $firing()->count(),
            entries: array_slice($entries, 0, self::OPEN_SHOWN),
        );
    }

    /**
     * @param  Collection<int, Environment>  $environments
     * @param  Collection<int, Project>  $projects
     * @param  callable(string): bool  $wants
     * @return list<ActivityEntryData>
     */
    private function deployments(Collection $environments, Collection $projects, callable $wants, int $limit): array
    {
        $deployments = Deployment::query()
            ->whereIn('environment_id', $environments->keys()->all())
            ->with(['serviceInstance.service:id,name', 'actor:id,name', 'revision:id,number,message'])
            ->latest('id')
            // An app update's deployment shows as its update (D106).
            ->where('trigger', '!=', DeploymentTrigger::Update->value)
            ->limit($limit * 3)
            ->get(['id', 'public_id', 'service_instance_id', 'environment_id', 'revision_id', 'trigger', 'commit_sha', 'commit_message', 'commit_author', 'status', 'actor_id', 'queued_at']);

        /** @var list<list<Deployment>> $groups */
        $groups = [];

        foreach ($deployments as $deployment) {
            $last = $groups === [] ? null : $groups[array_key_last($groups)];
            $head = $last[0] ?? null;

            if ($head instanceof Deployment
                && $head->environment_id === $deployment->environment_id
                && $head->revision_id === $deployment->revision_id
                && $head->commit_sha === $deployment->commit_sha
                && $head->trigger === $deployment->trigger
                && abs($head->queued_at->getTimestamp() - $deployment->queued_at->getTimestamp()) <= self::GROUP_WINDOW
                && ! array_any($last ?? [], static fn (Deployment $d): bool => $d->service_instance_id === $deployment->service_instance_id)) {
                $groups[array_key_last($groups)][] = $deployment;

                continue;
            }

            $groups[] = [$deployment];
        }

        $entries = [];

        foreach ($groups as $group) {
            $head = $group[0];
            $kind = match ($head->trigger) {
                DeploymentTrigger::Rollback => 'rollback',
                DeploymentTrigger::Manual => 'redeploy',
                default => 'deploy',
            };

            if (! $wants($kind)) {
                continue;
            }

            $environment = $environments->get($head->environment_id);
            $project = $environment instanceof Environment ? $projects->get($environment->project_id) : null;

            if (! $environment instanceof Environment || ! $project instanceof Project) {
                continue;
            }

            $names = array_values(array_unique(array_map(static fn (Deployment $d): string => $d->serviceInstance->service->name, array_reverse($group))));
            $services = $this->list($names);
            $statuses = array_map(static fn (Deployment $d): DeploymentStatus => $d->status, $group);
            $status = match (true) {
                in_array(DeploymentStatus::Failed, $statuses, true) => 'failed',
                array_any($statuses, static fn (DeploymentStatus $s): bool => ! $s->isSettled()) => 'deploying',
                in_array(DeploymentStatus::Ready, $statuses, true) => 'ready',
                array_all($statuses, static fn (DeploymentStatus $s): bool => $s === DeploymentStatus::Cancelled) => 'cancelled',
                default => 'live',
            };
            $message = $head->commit_message !== null ? strtok($head->commit_message, "\n") : $head->revision?->message;

            $entries[] = new ActivityEntryData(
                id: $head->public_id,
                kind: $kind,
                at: $head->queued_at->toIso8601String(),
                actor: $head->actor->name ?? $head->commit_author,
                title: match ($kind) {
                    'rollback' => "rolled back {$services} in {$environment->name}",
                    'redeploy' => "redeployed {$services} in {$environment->name}",
                    default => "deployed {$services} to {$environment->name}",
                },
                detail: is_string($message) && $message !== '' ? $message : ($head->revision !== null ? "Revision {$head->revision->number}" : null),
                environmentId: $environment->public_id,
                environmentName: $environment->name,
                href: count($group) === 1
                    ? Links::deployment($head)
                    : Links::deployments($environment),
                projectId: $project->public_id,
                projectName: $project->name,
                status: $status,
                sha: $head->commit_sha !== null ? substr($head->commit_sha, 0, 7) : null,
            );
        }

        return $entries;
    }

    /**
     * App updates (D106): "updated listmonk to v6.3.0 in production", with
     * the outcome; automatic ones have no actor and say so.
     *
     * @param  Collection<int, Environment>  $environments
     * @param  Collection<int, Project>  $projects
     * @return list<ActivityEntryData>
     */
    private function updates(Collection $environments, Collection $projects, int $limit): array
    {
        $updates = AppUpdate::query()
            ->whereIn('environment_id', $environments->keys()->all())
            ->with(['serviceInstance.service:id,name', 'actor:id,name', 'deployment'])
            ->latest('id')
            ->limit($limit)
            ->get();

        $entries = [];

        foreach ($updates as $update) {
            $environment = $environments->get($update->environment_id);
            $project = $environment instanceof Environment ? $projects->get($environment->project_id) : null;

            if (! $environment instanceof Environment || ! $project instanceof Project) {
                continue;
            }

            $name = $update->serviceInstance->service->name;
            $verb = match (true) {
                $update->status === AppUpdateStatus::Succeeded => 'updated',
                $update->status->isOpen() => 'is updating',
                default => 'tried to update',
            };

            $entries[] = new ActivityEntryData(
                id: $update->public_id,
                kind: 'update',
                at: $update->started_at->toIso8601String(),
                actor: $update->actor->name ?? ($update->automatic ? 'launchroom' : null),
                title: "{$verb} {$name} to {$update->to_version} in {$environment->name}",
                detail: $update->message ?? "From {$update->from_version}. ".$update->kind->label().'.',
                environmentId: $environment->public_id,
                environmentName: $environment->name,
                href: $update->deployment instanceof Deployment ? Links::deployment($update->deployment) : Links::service($update->serviceInstance),
                projectId: $project->public_id,
                projectName: $project->name,
                status: match ($update->status) {
                    AppUpdateStatus::Succeeded => 'live',
                    AppUpdateStatus::Failed, AppUpdateStatus::RolledBack => 'failed',
                    AppUpdateStatus::Cancelled => 'cancelled',
                    default => 'deploying',
                },
            );
        }

        return $entries;
    }

    /**
     * Copies between environments (D110): "copied postgres from production
     * to staging", with the outcome.
     *
     * @param  Collection<int, Environment>  $environments
     * @param  Collection<int, Project>  $projects
     * @return list<ActivityEntryData>
     */
    private function copies(Collection $environments, Collection $projects, int $limit): array
    {
        $copies = DataCopyRun::query()
            ->whereIn('target_service_instance_id', ServiceInstance::query()->select('id')->whereIn('environment_id', $environments->keys()->all()))
            ->with(['target.service', 'target.environment.project', 'source', 'actor:id,name', 'targetVolume'])
            ->latest('id')
            ->limit($limit)
            ->get();

        $entries = [];

        foreach ($copies as $copy) {
            $environment = $environments->get($copy->target->environment_id);
            $from = $environments->get($copy->source->environment_id);
            $project = $environment instanceof Environment ? $projects->get($environment->project_id) : null;

            if (! $environment instanceof Environment || ! $from instanceof Environment || ! $project instanceof Project) {
                continue;
            }

            $what = $copy->targetVolume?->mount_path === null ? $copy->target->service->name : "{$copy->target->service->name}’s {$copy->targetVolume->mount_path}";
            $verb = match ($copy->status) {
                CopyRunStatus::Succeeded => 'copied',
                CopyRunStatus::Exporting, CopyRunStatus::Importing => 'is copying',
                default => 'tried to copy',
            };

            $entries[] = new ActivityEntryData(
                id: $copy->public_id,
                kind: 'copy',
                at: ($copy->created_at ?? now())->toIso8601String(),
                actor: $copy->actor?->name,
                title: "{$verb} {$what} from {$from->name} to {$environment->name}",
                detail: $copy->status === CopyRunStatus::Cancelled ? 'Cancelled before anything was replaced.' : $copy->error,
                environmentId: $environment->public_id,
                environmentName: $environment->name,
                href: Links::service($copy->target),
                projectId: $project->public_id,
                projectName: $project->name,
                status: match ($copy->status) {
                    CopyRunStatus::Succeeded => 'live',
                    CopyRunStatus::Failed => 'failed',
                    CopyRunStatus::Cancelled => 'cancelled',
                    default => null,
                },
            );
        }

        return $entries;
    }

    /**
     * @param  Collection<int, Environment>  $environments
     * @param  Collection<int, Project>  $projects
     * @param  callable(string): bool  $wants
     * @return list<ActivityEntryData>
     */
    private function promotions(Collection $environments, Collection $projects, callable $wants, int $limit): array
    {
        $entries = [];
        $promotions = EnvironmentPromotion::query()
            ->whereIn('project_id', $projects->keys()->all())
            ->with('actor:id,name')
            ->latest('id')
            ->limit($limit)
            ->get(['id', 'public_id', 'project_id', 'from_environment_id', 'to_environment_id', 'kind', 'items', 'images', 'actor_id', 'created_at']);

        foreach ($promotions as $promotion) {
            $kind = $promotion->kind === PromotionKind::Created ? 'created' : 'promotion';

            if (! $wants($kind)) {
                continue;
            }

            $from = $environments->get($promotion->from_environment_id);
            $to = $environments->get($promotion->to_environment_id);
            $project = $projects->get($promotion->project_id);
            $count = count($promotion->items);
            $images = count($promotion->images);

            $entries[] = new ActivityEntryData(
                id: $promotion->public_id,
                kind: $kind,
                at: $promotion->created_at->toIso8601String(),
                actor: $promotion->actor?->name,
                title: $kind === 'created'
                    ? 'created '.($to->name ?? 'an environment').' from '.($from->name ?? 'another environment')
                    : "promoted {$count} ".($count === 1 ? 'change' : 'changes').' from '.($from->name ?? '?').' to '.($to->name ?? '?'),
                detail: $images > 0 ? "Also promoted {$images} ".($images === 1 ? 'image' : 'images').'.' : null,
                environmentId: $to?->public_id,
                environmentName: $to?->name,
                href: $to instanceof Environment ? Links::environment($to) : null,
                projectId: $project?->public_id,
                projectName: $project?->name,
            );
        }

        return $entries;
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @param  callable(string): bool  $wants
     * @return list<ActivityEntryData>
     */
    private function audit(int $teamId, Collection $projects, bool $projectOnly, callable $wants, int $limit): array
    {
        $actions = array_values(array_filter([
            $wants('project') ? AuditAction::ProjectCreated : null,
            $wants('service') ? AuditAction::ServiceCreated : null,
            ! $projectOnly && $wants('server') ? AuditAction::ServerApproved : null,
            ! $projectOnly && $wants('member') ? AuditAction::InvitationAccepted : null,
        ]));

        if ($actions === []) {
            return [];
        }

        $events = AuditEvent::query()
            ->where('team_id', $teamId)
            ->whereIn('action', array_map(static fn (AuditAction $action): string => $action->value, $actions))
            ->latest('id')
            ->limit($limit)
            ->get(['id', 'actor_type', 'actor_id', 'action', 'subject_type', 'subject_id', 'meta', 'created_at']);

        $users = User::query()
            ->whereIn('id', $events->where('actor_type', ActorType::User)->pluck('actor_id')->filter()->unique()->all())
            ->pluck('name', 'id');
        $byPublicId = $projects->keyBy('public_id');
        $servers = Server::query()
            ->where('team_id', $teamId)
            ->whereIn('public_id', $events->where('action', AuditAction::ServerApproved)->pluck('subject_id')->filter()->all())
            ->pluck('name', 'public_id');
        $services = Service::query()
            ->whereIn('project_id', $projects->keys()->all())
            ->whereIn('public_id', $events->where('action', AuditAction::ServiceCreated)->pluck('subject_id')->filter()->all())
            ->pluck('name', 'public_id');
        $entries = [];

        foreach ($events as $event) {
            $actor = $event->actor_type === ActorType::User && $event->actor_id !== null ? $users->get($event->actor_id) : null;
            $projectKey = match ($event->action) {
                AuditAction::ProjectCreated => $event->subject_id,
                AuditAction::ServiceCreated => is_string($event->meta['project'] ?? null) ? $event->meta['project'] : null,
                default => null,
            };
            $project = $projectKey === null ? null : $byPublicId->get($projectKey);

            if (in_array($event->action, [AuditAction::ProjectCreated, AuditAction::ServiceCreated], true) && ! $project instanceof Project) {
                continue; // another project (filtered) or deleted since
            }

            [$kind, $title, $href] = match ($event->action) {
                AuditAction::ProjectCreated => ['project', 'created the project '.$project->name, Links::project($project)],
                AuditAction::ServiceCreated => ['service', 'added '.$this->name($services->get((string) $event->subject_id), 'a service').' to '.$project->name, Links::project($project)],
                AuditAction::ServerApproved => ['server', 'connected the server '.$this->name($servers->get((string) $event->subject_id), 'a server'), $event->subject_id !== null ? Links::serverAt($event->subject_id) : null],
                default => ['member', 'joined the team', null],
            };

            $entries[] = new ActivityEntryData(
                id: 'evt_'.$event->id,
                kind: $kind,
                at: $event->created_at->toIso8601String(),
                actor: is_string($actor) ? $actor : null,
                title: $title,
                detail: null,
                environmentId: null,
                environmentName: null,
                href: $href,
                projectId: $project?->public_id,
                projectName: $project?->name,
            );
        }

        return $entries;
    }

    /**
     * Hibernation (docs/24 §12): setting changes, Wake now and Hibernate now
     * (audited), and wakes refused for memory. Not every wake: the service
     * panel has those.
     *
     * @param  Collection<int, Environment>  $environments
     * @param  Collection<int, Project>  $projects
     * @return list<ActivityEntryData>
     */
    private function hibernation(int $teamId, Collection $environments, Collection $projects, int $limit): array
    {
        $byPublicId = $environments->keyBy('public_id');
        $entries = [];
        $events = AuditEvent::query()
            ->where('team_id', $teamId)
            ->whereIn('action', [AuditAction::ServiceHibernationChanged->value, AuditAction::ServiceWoken->value, AuditAction::ServiceHibernated->value])
            ->latest('id')
            ->limit($limit)
            ->get(['id', 'actor_type', 'actor_id', 'action', 'subject_type', 'subject_id', 'meta', 'created_at']);
        $users = User::query()
            ->whereIn('id', $events->where('actor_type', ActorType::User)->pluck('actor_id')->filter()->unique()->all())
            ->pluck('name', 'id');
        $services = Service::query()
            ->whereIn('project_id', $projects->keys()->all())
            ->whereIn('public_id', $events->where('subject_type', 'service')->pluck('subject_id')->filter()->all())
            ->pluck('name', 'public_id');

        foreach ($events as $event) {
            $environment = $byPublicId->get(is_string($event->meta['environment'] ?? null) ? $event->meta['environment'] : '');

            if (! $environment instanceof Environment) {
                continue; // another project (filtered) or deleted since
            }

            $project = $projects->get($environment->project_id);

            if (! $project instanceof Project) {
                continue;
            }

            $environment->setRelation('project', $project);
            $subject = $event->subject_type === 'service' ? $this->name($services->get((string) $event->subject_id), 'a service') : "the preview {$environment->name}";
            $actor = $event->actor_type === ActorType::User && $event->actor_id !== null ? $users->get($event->actor_id) : null;
            $title = match ($event->action) {
                AuditAction::ServiceWoken => "woke {$subject}",
                AuditAction::ServiceHibernated => "hibernated {$subject}",
                default => ($event->meta['to'] ?? null) === 'off' ? "turned off hibernation for {$subject}" : "turned on hibernation for {$subject}",
            };

            $entries[] = new ActivityEntryData(
                id: 'evt_'.$event->id,
                kind: 'service',
                at: $event->created_at->toIso8601String(),
                actor: is_string($actor) ? $actor : null,
                title: $title,
                detail: null,
                environmentId: $environment->public_id,
                environmentName: $environment->name,
                href: Links::environment($environment),
                projectId: $project->public_id,
                projectName: $project->name,
                topic: 'hibernation',
            );
        }

        $refused = HibernationEvent::query()
            ->where('team_id', $teamId)
            ->whereIn('environment_id', $environments->keys()->all())
            ->where('kind', HibernationEventKind::WakeRefused->value)
            ->with('serviceInstance.service:id,name')
            ->latest('at')
            ->limit($limit)
            ->get();

        foreach ($refused as $event) {
            $environment = $environments->get($event->environment_id);

            if (! $environment instanceof Environment) {
                continue;
            }

            $project = $projects->get($environment->project_id);

            if (! $project instanceof Project) {
                continue;
            }

            $environment->setRelation('project', $project);
            $name = $event->serviceInstance?->service->name ?? "the preview {$environment->name}";

            $entries[] = new ActivityEntryData(
                id: 'hib_'.$event->id,
                kind: 'service',
                at: $event->at->toIso8601String(),
                actor: null,
                title: "{$name} couldn’t wake: its server is short on memory",
                detail: $event->need_mb !== null && $event->available_mb !== null ? 'Needs '.FreedMemory::text($event->need_mb).', '.FreedMemory::amount($event->available_mb).' available.' : null,
                environmentId: $environment->public_id,
                environmentName: $environment->name,
                href: Links::environment($environment),
                projectId: $project->public_id,
                projectName: $project->name,
                status: 'failed',
                topic: 'hibernation',
            );
        }

        return $entries;
    }

    /**
     * Restarts that brought a live container back (D167): "launchroom
     * restarted web in production", the story under it, at the moment it
     * went wrong. Automatic rollbacks are rollback rows already.
     *
     * @param  Collection<int, Environment>  $environments
     * @param  Collection<int, Project>  $projects
     * @return list<ActivityEntryData>
     */
    private function restarts(int $teamId, Collection $environments, Collection $projects, int $limit): array
    {
        $entries = [];

        foreach ($this->recoveries->restartsIn($teamId, array_values(array_map(intval(...), $environments->keys()->all())), $limit) as $recovery) {
            $environment = $environments->get($recovery->environment_id);
            $project = $environment instanceof Environment ? $projects->get($environment->project_id) : null;

            if (! $environment instanceof Environment || ! $project instanceof Project) {
                continue;
            }

            $environment->setRelation('project', $project);
            $recovery->serviceInstance->setRelation('environment', $environment);

            $entries[] = new ActivityEntryData(
                id: 'rcv_'.$recovery->id,
                kind: 'recovery',
                at: $recovery->started_at->toIso8601String(),
                actor: null,
                title: "restarted {$recovery->serviceInstance->service->name} in {$environment->name}",
                detail: RecoveryWords::activityDetail($recovery->kind, $recovery->cause, $recovery->backAfterSeconds()),
                environmentId: $environment->public_id,
                environmentName: $environment->name,
                href: Links::service($recovery->serviceInstance, 'logs'),
                projectId: $project->public_id,
                projectName: $project->name,
                status: 'resolved',
                topic: 'recovery',
            );
        }

        return $entries;
    }

    /**
     * The watchdog's restarts of launchroom's own services (D90), for the
     * team of the dashboard's server.
     *
     * @return list<ActivityEntryData>
     */
    private function watchdog(int $teamId): array
    {
        return array_map(static fn (RecoveryStoryData $story): ActivityEntryData => new ActivityEntryData(
            id: $story->id,
            kind: 'recovery',
            at: $story->at->toIso8601String(),
            actor: null,
            title: 'restarted one of its own services',
            detail: "{$story->title}.",
            environmentId: null,
            environmentName: null,
            href: null,
            status: 'resolved',
            topic: 'launchroom',
        ), $this->recoveries->watchdog($teamId, now()->subDays(Recovery::RETENTION_DAYS)));
    }

    /**
     * Alerts as activity (docs/15 §3.6): when each opened, open or resolved,
     * with its summary (or how long it lasted); security alerts of one scan
     * fold into one row (D107), and alerts closed because their project or
     * environment was deleted into one row at the deletion (U41). A project
     * filter keeps the project's alerts only; `$openOnly` the ones still
     * firing.
     *
     * @param  Collection<int, Project>  $projects
     * @return list<ActivityEntryData>
     */
    private function alerts(int $teamId, Collection $projects, bool $projectOnly, bool $openOnly, int $limit): array
    {
        $alerts = Alert::query()
            ->where('team_id', $teamId)
            ->when($openOnly, static fn ($q) => $q->where('status', AlertStatus::Firing->value))
            ->when($projectOnly, static fn ($q) => $q->whereIn('project_id', $projects->keys()->all()))
            ->with(['project:id,public_id,name', 'environment:id,public_id,name'])
            ->latest('opened_at')
            ->limit($limit)
            ->get();

        $closed = [];
        $open = [];

        foreach ($alerts as $alert) {
            if ($this->closedByDeletion($alert)) {
                $closed[$alert->resolve_reason.'@'.$alert->resolved_at?->format('Y-m-d H:i')][] = $alert;
            } else {
                $open[] = $alert;
            }
        }

        $entries = [];

        foreach ($this->securityBursts(collect($open)) as $burst) {
            $entries[] = count($burst) > 1 ? $this->securityEntry($burst) : $this->alertEntry($burst[0]);
        }

        foreach ($closed as $group) {
            $entries[] = $this->closedEntry($group);
        }

        return $entries;
    }

    /**
     * Deleting a project or environment closes its open alerts with "The
     * project was deleted." (DetachAlerts); a server's removal closes its
     * offline alert with "server-3 was removed.". Those rows tell nothing new.
     */
    private function closedByDeletion(Alert $alert): bool
    {
        return $alert->status === AlertStatus::Resolved
            && $alert->resolve_reason !== null
            && (str_ends_with($alert->resolve_reason, ' was deleted.') || str_ends_with($alert->resolve_reason, ' was removed.'));
    }

    /**
     * "Closed 3 alerts: the project was deleted.", at the deletion, with
     * the alerts' titles under it.
     *
     * @param  non-empty-list<Alert>  $alerts
     */
    private function closedEntry(array $alerts): ActivityEntryData
    {
        $head = $alerts[0];
        $count = count($alerts);
        $reason = lcfirst(rtrim((string) $head->resolve_reason, '.'));
        $titles = array_values(array_unique(array_map(static fn (Alert $a): string => $a->title, $alerts)));

        return new ActivityEntryData(
            id: 'closed-'.$head->public_id,
            kind: 'alert',
            at: ($head->resolved_at ?? $head->opened_at)->toIso8601String(),
            actor: null,
            title: $count === 1 ? "Closed an alert: {$reason}" : "Closed {$count} alerts: {$reason}",
            detail: implode(', ', array_slice($titles, 0, 3)).(count($titles) > 3 ? ' and '.(count($titles) - 3).' more' : ''),
            environmentId: null,
            environmentName: null,
            href: null,
            status: 'resolved',
            severity: $head->severity->value,
            topic: 'closed',
        );
    }

    /**
     * Which icon an alert gets in the feed.
     */
    private function topic(AlertRule $rule): string
    {
        return match ($rule) {
            AlertRule::DeployFailed => 'deploy',
            AlertRule::ServiceUnhealthy, AlertRule::ServiceCrashed => 'health',
            AlertRule::ErrorRateHigh => 'traffic',
            AlertRule::ServerOffline, AlertRule::IngressDown => 'server',
            AlertRule::CpuHigh, AlertRule::MemoryHigh => 'resources',
            AlertRule::DiskFull, AlertRule::DiskFilling, AlertRule::StorageMissing, AlertRule::StorageConflict, AlertRule::StorageMoveWaiting => 'disk',
            AlertRule::CertificateExpiring, AlertRule::CertificateFailed => 'certificate',
            AlertRule::BackupFailed => 'backup',
            AlertRule::Vulnerability => 'security',
            AlertRule::WafUnavailable => 'firewall',
            AlertRule::CronFailed => 'cron',
            AlertRule::ControlPlaneDegraded, AlertRule::QueueBacklog => 'launchroom',
            AlertRule::UpdateAvailable => 'update',
            AlertRule::BucketCopy => 'backup',
        };
    }

    private function alertEntry(Alert $alert): ActivityEntryData
    {
        $resolved = $alert->status === AlertStatus::Resolved && $alert->resolved_at !== null;
        $lasted = $resolved ? CarbonInterval::seconds(max(60, (int) $alert->opened_at->diffInSeconds($alert->resolved_at)))->cascade()->forHumans(['short' => true, 'parts' => 2]) : null;

        return new ActivityEntryData(
            id: $alert->public_id,
            kind: 'alert',
            at: $alert->opened_at->toIso8601String(),
            actor: null,
            title: $alert->title,
            detail: $resolved ? "Resolved after {$lasted}.".($alert->resolve_reason !== null ? ' '.$alert->resolve_reason : '') : $alert->summary,
            environmentId: $alert->environment?->public_id,
            environmentName: $alert->environment?->name,
            href: $alert->href,
            projectId: $alert->project?->public_id,
            projectName: $alert->project?->name,
            status: $resolved ? 'resolved' : 'firing',
            severity: $alert->severity->value,
            topic: $this->topic($alert->rule),
        );
    }

    /**
     * Alerts newest first, with security alerts that opened together (one
     * scan, less than SECURITY_BURST apart) as one burst (D107): a scan that
     * finds three packages to update is one row, and deploys stay visible.
     *
     * @param  Collection<int, Alert>  $alerts
     * @return list<non-empty-list<Alert>>
     */
    private function securityBursts(Collection $alerts): array
    {
        $bursts = [];
        $open = null;

        foreach ($alerts as $alert) {
            if ($alert->rule !== AlertRule::Vulnerability) {
                $bursts[] = [$alert];

                continue;
            }

            $last = $open === null ? null : $bursts[$open][array_key_last($bursts[$open])];

            if ($last instanceof Alert && abs($last->opened_at->getTimestamp() - $alert->opened_at->getTimestamp()) <= self::SECURITY_BURST) {
                $bursts[$open][] = $alert;

                continue;
            }

            $bursts[] = [$alert];
            $open = array_key_last($bursts);
        }

        return $bursts;
    }

    /**
     * "3 security updates: lodash, next and node" (the words table's "N
     * security updates"), the most urgent alert's title under it, linking
     * to the Security page.
     *
     * @param  non-empty-list<Alert>  $alerts  newest first
     */
    private function securityEntry(array $alerts): ActivityEntryData
    {
        usort($alerts, static fn (Alert $a, Alert $b): int => [$b->status === AlertStatus::Firing, $b->severity === AlertSeverity::Critical, $b->opened_at->getTimestamp()]
            <=> [$a->status === AlertStatus::Firing, $a->severity === AlertSeverity::Critical, $a->opened_at->getTimestamp()]);
        $packages = [];

        foreach ($alerts as $alert) {
            $package = strtok($alert->facts['Package'] ?? '', ' ');

            if ($package !== false) {
                $packages[$package] = true;
            }
        }

        $names = array_keys($packages);
        $shown = array_slice($names, 0, 3);
        $more = count($names) - count($shown);
        $list = match (true) {
            $shown === [] => null,
            $more > 0 => implode(', ', $shown)." and {$more} more",
            count($shown) === 1 => $shown[0],
            default => implode(', ', array_slice($shown, 0, -1)).' and '.end($shown),
        };
        $firing = array_any($alerts, static fn (Alert $a): bool => $a->status === AlertStatus::Firing);
        $projects = array_unique(array_map(static fn (Alert $a): ?int => $a->project_id, $alerts));
        $project = count($projects) === 1 ? $alerts[0]->project : null;
        $newest = max(array_map(static fn (Alert $a): string => $a->opened_at->toIso8601String(), $alerts));

        return new ActivityEntryData(
            id: 'security-'.$alerts[0]->public_id,
            kind: 'alert',
            at: $newest,
            actor: null,
            title: match (true) {
                $list === null => count($alerts).' security updates',
                count($names) === 1 => "1 security update: {$list}",
                default => count($names)." security updates: {$list}",
            },
            detail: 'Most urgent: '.$alerts[0]->title,
            environmentId: null,
            environmentName: null,
            href: Links::security(),
            projectId: $project?->public_id,
            projectName: $project?->name,
            status: $firing ? 'firing' : 'resolved',
            severity: array_any($alerts, static fn (Alert $a): bool => $a->severity === AlertSeverity::Critical) ? 'critical' : 'warning',
            topic: 'security',
        );
    }

    /**
     * Services added together (an import, a template) read as one item:
     * "added web, api and postgres to shop".
     *
     * @param  list<ActivityEntryData>  $entries
     * @return list<ActivityEntryData>
     */
    private function mergeServices(array $entries): array
    {
        $out = [];
        /** @var array<int, list<string>> $names */
        $names = [];

        foreach ($entries as $entry) {
            $last = $out === [] ? null : $out[array_key_last($out)];
            $name = $entry->kind === 'service' && preg_match('/^added (.+) to /', $entry->title, $m) === 1 ? $m[1] : null;

            // Only into another "added …" row: other service rows (hibernation) stay.
            if ($name !== null && $last instanceof ActivityEntryData && $last->kind === 'service' && str_starts_with($last->title, 'added ')
                && $last->projectId === $entry->projectId && $last->actor === $entry->actor
                && abs(strtotime($last->at) - strtotime($entry->at)) <= self::GROUP_WINDOW) {
                $key = array_key_last($out);
                $names[$key][] = $name;
                $merged = clone $last;
                $merged->title = 'added '.$this->list(array_reverse($names[$key])).' to '.$last->projectName;
                $out[$key] = $merged;

                continue;
            }

            $out[] = $entry;

            if ($name !== null) {
                $names[array_key_last($out)] = [$name];
            }
        }

        return $out;
    }

    private function name(mixed $name, string $fallback): string
    {
        return is_string($name) ? $name : $fallback;
    }

    /**
     * "web", "web and api", "web, api and worker", "web, api and 3 more".
     *
     * @param  list<string>  $names
     */
    private function list(array $names): string
    {
        return match (true) {
            count($names) <= 1 => $names[0] ?? 'a service',
            count($names) === 2 => "{$names[0]} and {$names[1]}",
            count($names) === 3 => "{$names[0]}, {$names[1]} and {$names[2]}",
            default => "{$names[0]}, {$names[1]} and ".(count($names) - 2).' more',
        };
    }
}
