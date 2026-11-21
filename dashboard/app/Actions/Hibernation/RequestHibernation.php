<?php

declare(strict_types=1);

namespace App\Actions\Hibernation;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Protocol\V1\Tasks\HibernationTaskSpec;
use App\Enums\AuditAction;
use App\Enums\DaemonFeature;
use App\Enums\DaemonTaskType;
use App\Enums\EnvironmentKind;
use App\Enums\Hibernation\HibernationAction;
use App\Enums\Hibernation\HibernationHold;
use App\Enums\Hibernation\HibernationState;
use App\Enums\ServerStatus;
use App\Events\Broadcasts\ServiceStatusChanged;
use App\Exceptions\DomainRuleViolation;
use App\Models\DaemonTask;
use App\Models\Environment;
use App\Models\Hibernation\HibernationGroup;
use App\Models\Server;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Tasks\DaemonTasks;
use Illuminate\Support\Facades\DB;

/**
 * Wake now and Hibernate now (docs/24 §2.4): a `hibernation` task for the
 * server that runs the group (a preview's whole environment, else the
 * service). The task succeeds once launchroomd accepted it; what happens
 * shows in its next reports. Hibernate now isn't possible while a hold says
 * nothing could wake it again. An open task for the same group and action
 * is reused. Audited as `service.woken` / `service.hibernated`.
 */
final readonly class RequestHibernation
{
    public const int TIMEOUT_SECONDS = 120;

    public function __construct(
        private DaemonTasks $tasks,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(Environment $environment, ?ServiceInstance $instance, HibernationAction $action, bool $force, User $user, AuditActor $actor): DaemonTask
    {
        $preview = $environment->kind === EnvironmentKind::Preview;
        $key = $preview || ! $instance instanceof ServiceInstance ? $environment->public_id : $instance->public_id;
        $name = $preview || ! $instance instanceof ServiceInstance ? 'This preview' : $instance->service->name;
        $group = HibernationGroup::query()->where('team_id', $environment->team_id)->where('key', $key)->with('server')->first();

        if (! $group instanceof HibernationGroup) {
            throw DomainRuleViolation::conflict("{$name} doesn’t hibernate on its server right now.");
        }

        $server = $group->server;

        if ($server->status !== ServerStatus::Online || ! $server->supportsDaemonFeature(DaemonFeature::Hibernation)) {
            throw DomainRuleViolation::conflict("{$server->name} isn’t reachable right now. Try again when it reports.");
        }

        if ($action === HibernationAction::Hibernate && $group->state === HibernationState::Waking) {
            throw DomainRuleViolation::conflict("{$name} is waking up. Hibernate it once it is awake.");
        }

        if ($action === HibernationAction::Hibernate && $group->state === HibernationState::Awake && $group->hold instanceof HibernationHold && $group->hold->blocksManualHibernation()) {
            throw DomainRuleViolation::conflict($group->hold->text($preview ? 'this preview' : ($instance->service->name ?? 'it')));
        }

        return DB::transaction(function () use ($environment, $instance, $action, $force, $user, $actor, $group, $server, $key, $preview): DaemonTask {
            Server::query()->whereKey($server->id)->lockForUpdate()->first();
            $open = DaemonTask::query()
                ->where('server_id', $server->id)
                ->where('type', DaemonTaskType::Hibernation->value)
                ->where('spec->group', $key)
                ->where('spec->action', $action->value)
                ->open()
                ->latest('id')
                ->first();

            if ($open instanceof DaemonTask) {
                return $open;
            }

            $task = $this->tasks->create($environment->team_id, new HibernationTaskSpec($group->key, $action, $action === HibernationAction::Wake && $force ? true : null), self::TIMEOUT_SECONDS, pin: $server, requestedById: $user->id);

            $this->audit->handle(new AuditEntryData(
                action: $action === HibernationAction::Wake ? AuditAction::ServiceWoken : AuditAction::ServiceHibernated,
                actor: $actor,
                teamId: $environment->team_id,
                subjectType: $preview || ! $instance instanceof ServiceInstance ? 'environment' : 'service',
                subjectId: $preview || ! $instance instanceof ServiceInstance ? $environment->public_id : $instance->service->public_id,
                meta: ['environment' => $environment->public_id, ...($instance instanceof ServiceInstance ? ['instance' => $instance->public_id] : []), 'trigger' => 'manual', ...($force ? ['force' => 'true'] : [])],
            ));

            ServiceStatusChanged::forInstances($instance instanceof ServiceInstance && ! $preview
                ? [$instance->id]
                : array_values(array_filter(ServiceInstance::query()->where('environment_id', $environment->id)->pluck('id')->all(), is_int(...))));

            return $task;
        });
    }
}
