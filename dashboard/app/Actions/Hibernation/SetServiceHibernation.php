<?php

declare(strict_types=1);

namespace App\Actions\Hibernation;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Hibernation\HibernationReasonData;
use App\Data\Hibernation\SchedulerCheckData;
use App\Data\Hibernation\SetHibernationData;
use App\Data\Protocol\V1\SchedulerFact;
use App\Enums\AuditAction;
use App\Enums\Hibernation\HibernationBlocker;
use App\Enums\Hibernation\HibernationMode;
use App\Events\Broadcasts\ServiceStatusChanged;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Placement;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\Hibernation\HibernationEligibility;
use Illuminate\Support\Facades\DB;

/**
 * Settings → Hibernation of a service in a lasting environment (docs/24
 * §2.1, §2.3): an operational setting like the firewall mode, applied at
 * once (its servers render again), not staged, no deploy. Turning it on is
 * refused while a blocking reason applies; "Hibernate anyway" confirms the
 * schedulers the latest build found (kept with their names, so a new one
 * asks again). Audited as `service.hibernation_changed`.
 */
final readonly class SetServiceHibernation
{
    public function __construct(
        private HibernationEligibility $eligibility,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, SetHibernationData $data, User $user, AuditActor $actor): ServiceInstance
    {
        return DB::transaction(function () use ($instance, $data, $user, $actor): ServiceInstance {
            $instance = ServiceInstance::query()->whereKey($instance->id)->with(['service', 'environment.lastAppliedRevision', 'activeDeployment'])->lockForUpdate()->firstOrFail();
            $check = $this->eligibility->forInstance($instance);

            if (! $check->offered) {
                throw DomainRuleViolation::on('mode', "{$instance->service->name} can’t hibernate: only apps and image services with a domain in lasting environments can. Previews hibernate as a whole.");
            }

            if ($data->acknowledgeSchedulers && $check->scheduler instanceof SchedulerCheckData) {
                $instance->forceFill([
                    'hibernation_scheduler_ack_at' => now(),
                    'hibernation_scheduler_ack_by_id' => $user->id,
                    'hibernation_scheduler_ack' => array_map(static fn (SchedulerFact $fact): string => $fact->library, $check->scheduler->libraries),
                ]);
                $check->scheduler->acknowledged = true;
            }

            $blocker = $check->blocker($data->mode);

            if ($blocker instanceof HibernationReasonData) {
                throw DomainRuleViolation::on($blocker->code === HibernationBlocker::Scheduler ? 'acknowledgeSchedulers' : 'mode', $blocker->text);
            }

            $from = $instance->hibernationMode();
            $fromIdle = $instance->hibernationIdleMinutes();
            $instance->forceFill([
                'hibernation_mode' => $data->mode === HibernationMode::Off ? null : $data->mode,
                'hibernation_idle_minutes' => $data->idleMinutes === ServiceInstance::HIBERNATION_IDLE_MINUTES ? null : $data->idleMinutes,
            ]);

            if (! $instance->isDirty()) {
                return $instance;
            }

            $instance->save();

            if ($from !== $data->mode || $fromIdle !== $data->idleMinutes) {
                $this->audit->handle(new AuditEntryData(
                    action: AuditAction::ServiceHibernationChanged,
                    actor: $actor,
                    teamId: $instance->team_id,
                    subjectType: 'service',
                    subjectId: $instance->service->public_id,
                    meta: ['environment' => $instance->environment->public_id, 'instance' => $instance->public_id, 'from' => $from->value, 'to' => $data->mode->value, 'idleMinutes' => (string) $data->idleMinutes],
                ));
            }

            // Its servers render the group again; turning it off wakes it (trigger policy).
            NodeStateInvalidated::servers(Placement::query()->where('service_instance_id', $instance->id)->distinct()->pluck('server_id'));
            ServiceStatusChanged::forInstances([$instance->id]);

            return $instance;
        });
    }
}
