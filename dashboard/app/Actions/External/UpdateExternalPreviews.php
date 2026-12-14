<?php

declare(strict_types=1);

namespace App\Actions\External;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Services\ExternalSource;
use App\Enums\AuditAction;
use App\Enums\External\ExternalPreviewValues;
use App\Events\CanvasChanged;
use App\Exceptions\DomainRuleViolation;
use App\Models\Service;
use App\Models\User;
use App\Services\External\ExternalValues;
use App\Services\Variables\ProductionSecretPolicy;
use App\Services\Variables\VariableStore;

/**
 * Which values an external service has in previews (D159): staging's,
 * none, or production's. Production's are refused while "production
 * secrets must differ from preview" is on, like D150's previews opt-in.
 * The rows for all previews are rewritten at once (staged).
 */
final readonly class UpdateExternalPreviews
{
    public function __construct(
        private ExternalValues $values,
        private VariableStore $variables,
        private ProductionSecretPolicy $policy,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(Service $service, ExternalPreviewValues $previews, ?User $user, AuditActor $actor): void
    {
        $service->loadMissing('project');
        $source = $service->source;

        if (! $source instanceof ExternalSource) {
            throw DomainRuleViolation::on('previews', 'Only external services have this setting.');
        }

        if ($previews === ExternalPreviewValues::Production && $this->policy->enabled($service->project)) {
            throw DomainRuleViolation::on('previews', 'Production’s values can’t reach previews while “production secrets must differ from preview” is on.');
        }

        $from = $source->previews;

        $this->variables->write($service->project, function () use ($service, $source, $previews, $user): void {
            $service->forceFill(['source' => new ExternalSource($source->preset, $source->keys, $previews)])->save();
            $this->values->syncPreviews($service, $user);
        }, 'previews');

        $this->audit->handle(new AuditEntryData(
            action: AuditAction::ServiceExternalPreviewsChanged,
            actor: $actor,
            teamId: $service->team_id,
            subjectType: 'service',
            subjectId: $service->public_id,
            meta: ['from' => $from->value, 'to' => $previews->value],
        ));
        CanvasChanged::forProject($service->project_id);
    }
}
