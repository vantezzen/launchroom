<?php

declare(strict_types=1);

namespace App\Actions\External;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\External\ExternalCheckData;
use App\Data\Services\ExternalSource;
use App\Enums\AuditAction;
use App\Events\CanvasChanged;
use App\Exceptions\DomainRuleViolation;
use App\Models\ServiceInstance;
use App\Services\External\ExternalServiceCheck;
use App\Services\External\ExternalValues;

/**
 * "Check again" (D159): the read-only check of the values an external
 * service holds in this environment, its outcome stored as the node's
 * status. Nothing is changed at the provider.
 */
final readonly class CheckExternalService
{
    public function __construct(
        private ExternalValues $values,
        private ExternalServiceCheck $check,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(ServiceInstance $instance, AuditActor $actor): ExternalCheckData
    {
        $instance->loadMissing(['service', 'environment']);
        $source = $instance->service->source;

        if (! $source instanceof ExternalSource) {
            throw DomainRuleViolation::on('service', 'Only external services are checked like this.');
        }

        $rows = $this->values->current($instance);

        if ($rows === []) {
            throw DomainRuleViolation::on('service', 'It has no values in this environment yet.');
        }

        $result = $this->check->check($source, $rows);
        $instance->forceFill(['external_check' => $result])->save();

        $this->audit->handle(new AuditEntryData(
            action: AuditAction::ServiceExternalChecked,
            actor: $actor,
            teamId: $instance->team_id,
            subjectType: 'service',
            subjectId: $instance->service->public_id,
            meta: ['environment' => $instance->environment->public_id, 'check' => $result->state->value],
        ));
        CanvasChanged::forProject($instance->service->project_id);

        return $result;
    }
}
