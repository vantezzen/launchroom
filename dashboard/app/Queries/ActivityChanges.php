<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\Activity\ActivityEntryData;
use App\Enums\ActorType;
use App\Enums\AuditAction;
use App\Models\AuditEvent;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Support\Audit\AuditPlace;
use App\Support\Links;
use App\Support\NameList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Changes for the activity feed, from the audit log (D177): projects,
 * environments, services, connections, variables and domains added, changed
 * and removed, servers connected and members joined, with who did it. Names
 * come from what still exists, else from the entry itself (AuditNames), so
 * the entries of a deleted project stay readable. Values are never in the
 * audit log, so they can't show here.
 *
 * Several of one kind at once read as one item: "added web, api and
 * postgres to shop", "changed API_URL and API_KEY in web".
 */
final readonly class ActivityChanges
{
    /** What each kind of the feed reads from the audit log. */
    private const array ACTIONS = [
        'project' => [AuditAction::ProjectCreated, AuditAction::ProjectRenamed, AuditAction::ProjectDeleted],
        'environment' => [AuditAction::EnvironmentDeleted, AuditAction::EnvironmentProtectionChanged],
        'service' => [
            AuditAction::ServiceCreated, AuditAction::ServiceRemoved, AuditAction::ServiceRenamed,
            AuditAction::ServiceStopped, AuditAction::ServiceStarted, AuditAction::ServiceRestarted,
            AuditAction::DatabasePasswordChangeStarted,
            AuditAction::ServiceImageChanged, AuditAction::ServiceBucketsChanged,
            AuditAction::ServiceVolumeAdded, AuditAction::ServiceVolumeChanged, AuditAction::ServiceVolumeRemoved,
            AuditAction::ServiceVolumeAttached, AuditAction::ServiceVolumeDetached,
            AuditAction::ConnectionCreated, AuditAction::ConnectionDeleted,
        ],
        'variable' => [
            AuditAction::VariableCreated, AuditAction::VariableUpdated, AuditAction::VariableDeleted,
            AuditAction::VariablesImported, AuditAction::VariablesRawEdited, AuditAction::ServiceExternalValuesSaved,
        ],
        'domain' => [
            AuditAction::DomainAdded, AuditAction::DomainRemoved, AuditAction::DomainWwwRedirectChanged,
            AuditAction::DomainHstsChanged, AuditAction::DomainRoutingChanged,
        ],
        'server' => [AuditAction::ServerApproved],
        'member' => [AuditAction::InvitationAccepted],
    ];

    /** Not about a project: left out when the feed is filtered to one. */
    private const array TEAM_KINDS = ['server', 'member'];

    /** Several of these at once read as one item. */
    private const array FOLDED = [
        AuditAction::ServiceCreated, AuditAction::ServiceRemoved,
        AuditAction::VariableCreated, AuditAction::VariableUpdated, AuditAction::VariableDeleted,
        AuditAction::DomainAdded, AuditAction::DomainRemoved,
    ];

    /** Folded items are at most this many seconds apart. */
    private const int FOLD_WINDOW = 600;

    /** A new service's own variables and connections are written within this many seconds of it. */
    private const int CREATION_WINDOW = 5;

    /**
     * @param  Collection<int, Project>  $projects  the feed's projects (all of the team, or the filtered one)
     * @param  callable(string): bool  $wants
     * @return list<ActivityEntryData>
     */
    public function get(int $teamId, Collection $projects, bool $projectOnly, ?int $userId, callable $wants, int $limit): array
    {
        /** @var array<string, string> $kinds by action */
        $kinds = [];

        foreach (self::ACTIONS as $kind => $actions) {
            if ($wants($kind) && (! $projectOnly || ! in_array($kind, self::TEAM_KINDS, true))) {
                foreach ($actions as $action) {
                    $kinds[$action->value] = $kind;
                }
            }
        }

        if ($kinds === []) {
            return [];
        }

        $events = AuditEvent::query()
            ->where('team_id', $teamId)
            ->whereIn('action', array_keys($kinds))
            ->when($userId !== null, static fn (Builder $query) => $query->where('actor_type', ActorType::User)->where('actor_id', $userId))
            ->when($projectOnly, static fn (Builder $query) => $query->where(static function (Builder $query) use ($projects): void {
                $ids = $projects->pluck('public_id')->all();
                $query->whereIn('meta->project', $ids)
                    ->orWhere(static fn (Builder $q) => $q->where('subject_type', 'project')->whereIn('subject_id', $ids))
                    // Entries from before D177 name only the service.
                    ->orWhere(static fn (Builder $q) => $q->where('subject_type', 'service')
                        ->whereIn('subject_id', Service::query()->select('public_id')->whereIn('project_id', $projects->keys()->all())));
            }))
            ->latest('id')
            // Folding makes fewer items than events.
            ->limit($limit * 3)
            ->get(['id', 'actor_type', 'actor_id', 'action', 'subject_type', 'subject_id', 'meta', 'created_at'])
            // An empty Eloquent collection stays one when mapped to strings.
            ->toBase();

        $people = User::query()
            ->whereIn('id', $events->where('actor_type', ActorType::User)->pluck('actor_id')->filter()->unique()->all())
            ->pluck('name', 'id');
        $servers = Server::query()
            ->where('team_id', $teamId)
            ->whereIn('public_id', $events->where('action', AuditAction::ServerApproved)->pluck('subject_id')->filter()->all())
            ->pluck('name', 'public_id');
        $services = $this->services($events, $projects);
        $deleted = $this->deletedProjects($teamId, $events, $projects);
        $live = $projects->keyBy('public_id');
        $entries = [];
        /** @var array<string, array{index: int, at: int, names: list<string>}> $folds */
        $folds = [];

        foreach ($this->withoutCreationDetails($events) as $event) {
            $service = $services->get($this->serviceId($event) ?? '');
            $projectId = $event->subject_type === 'project' ? $event->subject_id : ($this->meta($event, 'project') ?? $service?->project?->public_id);
            $project = $projectId === null ? null : $live->get($projectId);
            $projectName = $project instanceof Project ? $project->name : ($this->meta($event, 'projectName') ?? $deleted->get($projectId ?? ''));
            $where = new AuditPlace(
                project: is_string($projectName) ? $projectName : null,
                environment: $this->meta($event, 'environmentName'),
                service: $service instanceof Service ? $service->name : $this->meta($event, 'serviceName'),
            );
            $names = [$this->subject($event, $where)];
            $key = null;

            if (in_array($event->action, self::FOLDED, true)) {
                $key = implode('|', [$event->action->value, $event->actor_type->value, $event->actor_id, $projectId, $event->action === AuditAction::ServiceCreated ? '' : $this->meta($event, 'environment'), $event->subject_type === 'service' ? '' : $this->serviceId($event), ($event->meta['generated'] ?? false) === true ? 'generated' : '']);
                $fold = $folds[$key] ?? null;

                if ($fold !== null && $fold['at'] - $event->created_at->getTimestamp() <= self::FOLD_WINDOW) {
                    $folds[$key]['names'] = array_values(array_unique([...$names, ...$fold['names']]));
                    $entries[$fold['index']]->title = $this->title($event, $folds[$key]['names'], $where, $servers);

                    continue;
                }
            }

            $actor = $event->actor_type === ActorType::User && $event->actor_id !== null ? $people->get($event->actor_id) : null;

            $entries[] = new ActivityEntryData(
                id: 'evt_'.$event->id,
                kind: $kinds[$event->action->value],
                at: $event->created_at->toIso8601String(),
                // An account that is gone isn't launchroom acting by itself.
                actor: match (true) {
                    is_string($actor) => $actor,
                    $event->actor_type === ActorType::User => 'A former member',
                    default => null,
                },
                title: $this->title($event, $names, $where, $servers),
                detail: $this->detail($event),
                environmentId: $this->meta($event, 'environment'),
                environmentName: $where->environment,
                href: $this->href($event, $project, $service),
                projectId: $projectId,
                projectName: $where->project,
                topic: $this->topic($event->action),
            );

            if ($key !== null) {
                $folds[$key] = ['index' => count($entries) - 1, 'at' => $event->created_at->getTimestamp(), 'names' => $names];
            }
        }

        return $entries;
    }

    /**
     * The services the events are about that still exist, by public id.
     *
     * @param  Collection<int, AuditEvent>  $events
     * @param  Collection<int, Project>  $projects
     * @return Collection<string, Service>
     */
    private function services(Collection $events, Collection $projects): Collection
    {
        $ids = $events
            ->flatMap(fn (AuditEvent $event): array => [$this->serviceId($event), $this->meta($event, 'to')])
            ->filter()
            ->unique()
            ->values()
            ->all();

        return Service::query()
            ->whereIn('project_id', $projects->keys()->all())
            ->whereIn('public_id', $ids)
            ->with(['project:id,public_id,name', 'instances:id,service_id,environment_id', 'instances.environment:id,public_id'])
            ->get(['id', 'public_id', 'project_id', 'name'])
            ->keyBy('public_id')
            ->toBase();
    }

    /**
     * Names of deleted projects for entries written before D177: the
     * deletion's own entry has always stored one.
     *
     * @param  Collection<int, AuditEvent>  $events
     * @param  Collection<int, Project>  $projects
     * @return Collection<string, string>
     */
    private function deletedProjects(int $teamId, Collection $events, Collection $projects): Collection
    {
        $ids = $events
            ->filter(fn (AuditEvent $event): bool => $this->meta($event, 'projectName') === null)
            ->map(fn (AuditEvent $event): ?string => $event->subject_type === 'project' ? $event->subject_id : $this->meta($event, 'project'))
            ->filter()
            ->unique()
            ->reject(static fn (string $id): bool => $projects->contains('public_id', $id));

        if ($ids->isEmpty()) {
            return new Collection;
        }

        /** @var array<string, string> $names */
        $names = [];

        foreach (AuditEvent::query()
            ->where('team_id', $teamId)
            ->where('action', AuditAction::ProjectDeleted)
            ->whereIn('subject_id', $ids->values()->all())
            ->get(['subject_id', 'meta']) as $event) {
            $names[(string) $event->subject_id] = $this->meta($event, 'name') ?? 'a deleted project';
        }

        return new Collection($names);
    }

    /**
     * An import or a template writes a service's variables and connections
     * with the service: "added web" says it all.
     *
     * @param  Collection<int, AuditEvent>  $events
     * @return list<AuditEvent>
     */
    private function withoutCreationDetails(Collection $events): array
    {
        $created = $events
            ->where('action', AuditAction::ServiceCreated)
            ->mapWithKeys(static fn (AuditEvent $event): array => [(string) $event->subject_id => $event->created_at->getTimestamp()]);
        $details = [AuditAction::VariableCreated, AuditAction::VariablesImported, AuditAction::ConnectionCreated, AuditAction::ServiceExternalValuesSaved, AuditAction::ServiceVolumeAdded];

        return array_values($events
            ->reject(function (AuditEvent $event) use ($created, $details): bool {
                $at = $created->get($this->serviceId($event) ?? '');

                return $at !== null && in_array($event->action, $details, true) && $event->created_at->getTimestamp() - $at <= self::CREATION_WINDOW;
            })
            ->all());
    }

    /**
     * What a folded item lists: the service, the variable's key, the domain.
     */
    private function subject(AuditEvent $event, AuditPlace $where): string
    {
        return match ($event->action) {
            AuditAction::VariableCreated, AuditAction::VariableUpdated, AuditAction::VariableDeleted => $this->meta($event, 'key') ?? 'a variable',
            AuditAction::DomainAdded, AuditAction::DomainRemoved, AuditAction::DomainWwwRedirectChanged,
            AuditAction::DomainHstsChanged, AuditAction::DomainRoutingChanged => $this->meta($event, 'hostname') ?? 'a domain',
            default => $where->service ?? 'a service',
        };
    }

    /**
     * The sentence after the actor.
     *
     * @param  list<string>  $names
     * @param  Collection<array-key, mixed>  $servers
     */
    private function title(AuditEvent $event, array $names, AuditPlace $where, Collection $servers): string
    {
        $what = NameList::of($names);
        $service = $where->service ?? 'a service';
        $in = $where->environment === null ? '' : " in {$where->environment}";
        $shared = $where->service === null && $event->subject_type === 'variable' && $where->project !== null ? 'the shared '.(count($names) === 1 ? 'variable' : 'variables').' ' : '';
        $to = static fn (string $word): string => $where->service === null ? '' : " {$word} {$where->service}";
        $on = ($event->meta['enabled'] ?? false) === true;
        $project = $where->project ?? 'a project';
        $environment = $where->environment ?? 'an environment';
        $generated = ($event->meta['generated'] ?? false) === true;

        return match ($event->action) {
            AuditAction::ProjectCreated => "created the project {$project}",
            AuditAction::ProjectRenamed => 'renamed the project '.($this->meta($event, 'from') ?? '').' to '.($this->meta($event, 'to') ?? $project),
            AuditAction::ProjectDeleted => "deleted the project {$project}",
            AuditAction::EnvironmentDeleted => 'deleted the environment '.($this->meta($event, 'name') ?? ''),
            AuditAction::EnvironmentProtectionChanged => $on ? "limited {$environment} to team members" : "opened {$environment} to everyone",
            AuditAction::ServiceCreated => "added {$what} to {$project}",
            AuditAction::ServiceRemoved => "removed {$what} from ".($where->environment ?? $project),
            AuditAction::ServiceRenamed => 'renamed '.($this->meta($event, 'from') ?? 'a service').' to '.($this->meta($event, 'to') ?? $service),
            AuditAction::ServiceStopped => "stopped {$service}{$in}",
            AuditAction::ServiceStarted => "started {$service}{$in}",
            AuditAction::ServiceRestarted => "restarted {$service}{$in}",
            AuditAction::DatabasePasswordChangeStarted => "changed the password of {$service}{$in}",
            AuditAction::ServiceImageChanged => "changed the image of {$service}",
            AuditAction::ServiceBucketsChanged => "changed the buckets of {$service}",
            AuditAction::ServiceVolumeAdded, AuditAction::ServiceVolumeAttached => "added a volume to {$service}{$in}",
            AuditAction::ServiceVolumeChanged => "changed the path of a volume of {$service}{$in}",
            AuditAction::ServiceVolumeRemoved, AuditAction::ServiceVolumeDetached => "removed a volume from {$service}{$in}",
            AuditAction::ConnectionCreated => "connected {$service} to ".($this->meta($event, 'toName') ?? 'another service'),
            AuditAction::ConnectionDeleted => "disconnected {$service} from ".($this->meta($event, 'toName') ?? 'another service'),
            AuditAction::VariableCreated => $generated ? "generated {$shared}{$what}".$to('for') : "added {$shared}{$what}".$to('to'),
            AuditAction::VariableUpdated => "changed {$shared}{$what}".$to('in'),
            AuditAction::VariableDeleted => "removed {$shared}{$what}".$to('from'),
            AuditAction::VariablesImported => $where->service === null ? 'imported shared variables' : "imported variables into {$service}",
            AuditAction::VariablesRawEdited => "edited the variables of {$service}{$in}",
            AuditAction::ServiceExternalValuesSaved => "changed the values of {$service}{$in}",
            AuditAction::DomainAdded => "added {$what}".$to('to'),
            AuditAction::DomainRemoved => "removed {$what}".$to('from'),
            AuditAction::DomainWwwRedirectChanged => ($on ? 'turned on' : 'turned off')." the www redirect of {$what}",
            AuditAction::DomainHstsChanged => ($on ? 'turned on' : 'turned off')." HSTS for {$what}",
            AuditAction::DomainRoutingChanged => "changed the routing of {$what}",
            AuditAction::ServerApproved => 'connected the server '.$this->text($servers->get((string) $event->subject_id), 'a server'),
            default => 'joined the team',
        };
    }

    /**
     * Counts, paths and variable names. Never a value.
     */
    private function detail(AuditEvent $event): ?string
    {
        $detail = match ($event->action) {
            AuditAction::ProjectDeleted => implode(' and ', array_filter([
                $this->count($event->meta['services'] ?? 0, 'service'),
                $this->count($event->meta['environments'] ?? 0, 'environment'),
            ])),
            AuditAction::VariablesImported, AuditAction::VariablesRawEdited => implode(' ', array_filter([
                $this->keys('Added', $event->meta['created'] ?? []),
                $this->keys('Changed', $event->meta['updated'] ?? []),
                $this->keys('Removed', $event->meta['removed'] ?? []),
            ])),
            AuditAction::ServiceExternalValuesSaved => $this->keys('Changed', $event->meta['fields'] ?? []),
            AuditAction::ServiceImageChanged, AuditAction::ServiceVolumeChanged => $this->meta($event, 'from') === null || $this->meta($event, 'to') === null
                ? null
                : "From {$this->meta($event, 'from')} to {$this->meta($event, 'to')}",
            AuditAction::ServiceVolumeAdded, AuditAction::ServiceVolumeAttached,
            AuditAction::ServiceVolumeRemoved, AuditAction::ServiceVolumeDetached => $this->meta($event, 'mountPath'),
            default => null,
        };

        return $detail === '' ? null : $detail;
    }

    /**
     * Only to what still exists.
     */
    private function href(AuditEvent $event, ?Project $project, ?Service $service): ?string
    {
        if ($event->action === AuditAction::ServerApproved) {
            return $event->subject_id !== null ? Links::serverAt($event->subject_id) : null;
        }

        if (! $project instanceof Project) {
            return null;
        }

        $environment = $this->meta($event, 'environment');
        $instance = $environment === null
            ? $service?->instances->first()
            : $service?->instances->first(static fn (ServiceInstance $instance): bool => $instance->environment->public_id === $environment);

        // Added services keep opening the project: one item can name several.
        if (! $service instanceof Service || ! $instance instanceof ServiceInstance || $event->action === AuditAction::ServiceCreated) {
            return Links::project($project);
        }

        $at = [$project->public_id, $instance->environment->public_id, $service->public_id];

        return match (true) {
            in_array($event->action, self::ACTIONS['domain'], true) => Links::serviceSettingsAt(...[...$at, 'domains']),
            in_array($event->action, self::ACTIONS['variable'], true) => Links::serviceAt(...[...$at, 'variables']),
            default => Links::serviceAt(...$at),
        };
    }

    /**
     * Removals and stops get their own icon; the rest the kind's.
     */
    private function topic(AuditAction $action): ?string
    {
        return match ($action) {
            AuditAction::ProjectDeleted, AuditAction::EnvironmentDeleted, AuditAction::ServiceRemoved,
            AuditAction::VariableDeleted, AuditAction::DomainRemoved => 'removed',
            AuditAction::ServiceVolumeAdded, AuditAction::ServiceVolumeAttached, AuditAction::ServiceVolumeChanged,
            AuditAction::ServiceVolumeRemoved, AuditAction::ServiceVolumeDetached => 'disk',
            AuditAction::ConnectionCreated, AuditAction::ConnectionDeleted => 'connection',
            AuditAction::EnvironmentProtectionChanged => 'protection',
            AuditAction::ServiceRenamed, AuditAction::DatabasePasswordChangeStarted, AuditAction::ServiceImageChanged, AuditAction::ServiceBucketsChanged, AuditAction::ProjectRenamed => 'edited',
            AuditAction::ServiceStopped, AuditAction::ServiceStarted, AuditAction::ServiceRestarted => 'power',
            default => null,
        };
    }

    private function serviceId(AuditEvent $event): ?string
    {
        return $event->subject_type === 'service' ? $event->subject_id : $this->meta($event, 'service');
    }

    private function meta(AuditEvent $event, string $key): ?string
    {
        $value = $event->meta[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function text(mixed $value, string $fallback): string
    {
        return is_string($value) ? $value : $fallback;
    }

    private function count(mixed $count, string $word): ?string
    {
        return is_int($count) && $count > 0 ? $count.' '.$word.($count === 1 ? '' : 's') : null;
    }

    private function keys(string $verb, mixed $keys): ?string
    {
        $keys = is_array($keys) ? array_values(array_filter($keys, is_string(...))) : [];

        return $keys === [] ? null : "{$verb} ".NameList::of($keys).'.';
    }
}
