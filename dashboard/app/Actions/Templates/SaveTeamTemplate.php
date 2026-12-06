<?php

declare(strict_types=1);

namespace App\Actions\Templates;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\AuditAction;
use App\Enums\Templates\TeamTemplateSource;
use App\Exceptions\DomainRuleViolation;
use App\Models\Team;
use App\Models\Templates\TeamTemplate;
use App\Models\User;
use App\Services\Templates\TemplateCatalog;
use App\Support\Templates\TeamTemplateCheck;
use App\Support\Templates\TemplateDefinition;
use Illuminate\Support\Facades\DB;

/**
 * Adds a template to the team's own shelf (D136), or replaces the team's
 * template with the same id. The file is checked again here (never trusted
 * from a preview) by the same strict compiler as launchroom's templates;
 * the audit entry names the template, its source and hash, never the
 * content. The caller authorizes and, for URL templates, fetches.
 */
final readonly class SaveTeamTemplate
{
    public function __construct(
        private DatabaseEngines $engines,
        private TemplateCatalog $catalog,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @throws DomainRuleViolation
     */
    public function handle(Team $team, TeamTemplateSource $source, string $content, ?string $url, User $user, AuditActor $actor): TeamTemplate
    {
        $field = $source === TeamTemplateSource::Url ? 'url' : 'content';
        $check = TeamTemplateCheck::of($content, $this->engines, $this->catalog->builtInIds());

        if (! $check->template instanceof TemplateDefinition) {
            throw DomainRuleViolation::on($field, $check->firstProblem() ?? 'The template doesn’t pass the checks.');
        }

        $template = $check->template;
        $hash = hash('sha256', $content);

        return DB::transaction(function () use ($team, $source, $content, $url, $user, $actor, $template, $hash, $field): TeamTemplate {
            $existing = TeamTemplate::query()->where('team_id', $team->id)->where('slug', $template->id)->lockForUpdate()->first();

            // The team row serializes concurrent additions, so the limit holds.
            Team::query()->whereKey($team->id)->lockForUpdate()->first();

            if (! $existing instanceof TeamTemplate
                && TeamTemplate::query()->where('team_id', $team->id)->count() >= TeamTemplate::MAX_PER_TEAM) {
                throw DomainRuleViolation::on($field, 'A team can keep '.TeamTemplate::MAX_PER_TEAM.' templates. Remove one first.');
            }

            $row = $existing ?? new TeamTemplate(['team_id' => $team->id, 'slug' => $template->id, 'created_by' => $user->id]);
            $previous = $existing?->content_sha256;
            $row->fill([
                'name' => $template->name,
                'source' => $source,
                'source_url' => $source === TeamTemplateSource::Url ? $url : null,
                'content' => $content,
                'content_sha256' => $hash,
                'fetched_at' => $source === TeamTemplateSource::Url ? now() : null,
                'updated_by' => $user->id,
            ])->save();

            $this->audit->handle(new AuditEntryData(
                action: $existing instanceof TeamTemplate ? AuditAction::TeamTemplateReplaced : AuditAction::TeamTemplateAdded,
                actor: $actor,
                teamId: $team->id,
                subjectType: 'team_template',
                subjectId: $row->public_id,
                meta: array_filter([
                    'template' => $template->id,
                    'name' => $template->name,
                    'source' => $source->value,
                    'url' => $source === TeamTemplateSource::Url ? $url : null,
                    'sha256' => $hash,
                    'previousSha256' => $previous,
                ], static fn (?string $value): bool => $value !== null),
            ));

            return $row;
        });
    }
}
