<?php

declare(strict_types=1);

namespace App\Actions\Hibernation;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Enums\EnvironmentKind;
use App\Events\Broadcasts\ServiceStatusChanged;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Environment;
use App\Models\Placement;
use App\Models\ServiceInstance;
use Illuminate\Support\Facades\DB;

/**
 * A preview's Settings → Hibernation (docs/24 §2.2): "Project default" or
 * "Off". Applies at once (its servers render again; off wakes it), audited
 * as `service.hibernation_changed` with the environment as subject.
 */
final readonly class SetEnvironmentHibernation
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(Environment $environment, bool $off, AuditActor $actor): Environment
    {
        if ($environment->kind !== EnvironmentKind::Preview) {
            throw DomainRuleViolation::on('off', 'Only previews hibernate as a whole. Turn hibernation on for single services in their settings.');
        }

        return DB::transaction(function () use ($environment, $off, $actor): Environment {
            $environment = Environment::query()->whereKey($environment->id)->lockForUpdate()->firstOrFail();
            $value = $off ? 'off' : null;

            if ($environment->hibernation === $value) {
                return $environment;
            }

            $environment->forceFill(['hibernation' => $value])->save();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::ServiceHibernationChanged,
                actor: $actor,
                teamId: $environment->team_id,
                subjectType: 'environment',
                subjectId: $environment->public_id,
                meta: ['environment' => $environment->public_id, 'to' => $off ? 'off' : 'project_default'],
            ));

            $instances = ServiceInstance::query()->where('environment_id', $environment->id)->pluck('id')->all();
            NodeStateInvalidated::servers(Placement::query()->whereIn('service_instance_id', $instances)->distinct()->pluck('server_id'));
            ServiceStatusChanged::forInstances(array_values(array_filter($instances, is_int(...))));

            return $environment;
        });
    }
}
