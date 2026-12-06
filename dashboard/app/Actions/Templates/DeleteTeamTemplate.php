<?php

declare(strict_types=1);

namespace App\Actions\Templates;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Enums\AuditAction;
use App\Models\Templates\TeamTemplate;
use Illuminate\Support\Facades\DB;

/**
 * Removes a team's own template (D136). Projects created from it keep
 * their services: a template is only where they started. The caller
 * authorizes.
 */
final readonly class DeleteTeamTemplate
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    public function handle(TeamTemplate $template, AuditActor $actor): void
    {
        DB::transaction(function () use ($template, $actor): void {
            $template->delete();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::TeamTemplateRemoved,
                actor: $actor,
                teamId: $template->team_id,
                subjectType: 'team_template',
                subjectId: $template->public_id,
                meta: ['template' => $template->slug, 'name' => $template->name, 'sha256' => $template->content_sha256],
            ));
        });
    }
}
