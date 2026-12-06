<?php

declare(strict_types=1);

namespace App\Actions\Security;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Jobs\Security\EvaluateSecurityFindingsJob;
use App\Models\Service;
use App\Models\ServiceInstance;
use Illuminate\Support\Facades\DB;

/**
 * Turns Security updates on or off for an app in one environment (D140,
 * Settings → Build): its workers and crons follow it (they run its image).
 * Applies right away (a build setting launchroom keeps per instance, not a
 * staged change: the next build sends the patches or doesn't), audited
 * (`security.updates_changed`); the security center re-evaluates the team.
 */
final readonly class SetSecurityUpdates
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, bool $enabled, AuditActor $actor): ServiceInstance
    {
        return DB::transaction(function () use ($instance, $enabled, $actor): ServiceInstance {
            $instance = ServiceInstance::query()->whereKey($instance->id)->with(['service', 'environment'])->lockForUpdate()->firstOrFail();

            if ($instance->security_updates === $enabled) {
                return $instance;
            }

            $instance->forceFill(['security_updates' => $enabled])->save();
            ServiceInstance::query()
                ->where('environment_id', $instance->environment_id)
                ->whereIn('service_id', Service::query()->select('id')->where('parent_service_id', $instance->service_id))
                ->update(['security_updates' => $enabled]);

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::SecurityUpdatesChanged,
                actor: $actor,
                teamId: $instance->team_id,
                subjectType: 'service',
                subjectId: $instance->service->public_id,
                meta: ['environment' => $instance->environment->public_id, 'enabled' => $enabled ? 'on' : 'off'],
            ));
            dispatch(new EvaluateSecurityFindingsJob($instance->team_id))->afterCommit();

            return $instance;
        });
    }
}
