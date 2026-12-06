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
use App\Models\Templates\TeamTemplate;
use App\Models\User;
use App\Services\Templates\TemplateCatalog;
use App\Services\Templates\TemplateFetcher;
use App\Support\Templates\TeamTemplateCheck;
use App\Support\Templates\TemplateDefinition;
use Illuminate\Support\Facades\DB;

/**
 * Applies the new version of a URL template that "Check for updates"
 * showed (D136). The file is read again and must be exactly the version
 * that was shown (`$sha256`), pass the strict checks and keep its id;
 * otherwise nothing changes. Projects created from the template keep their
 * services. The caller authorizes.
 */
final readonly class UpdateTeamTemplate
{
    public function __construct(
        private TemplateFetcher $fetcher,
        private DatabaseEngines $engines,
        private TemplateCatalog $catalog,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @throws DomainRuleViolation
     */
    public function handle(TeamTemplate $template, string $sha256, User $user, AuditActor $actor): TeamTemplate
    {
        if ($template->source !== TeamTemplateSource::Url || $template->source_url === null) {
            throw DomainRuleViolation::on('template', 'Only templates added from a URL can be updated from it.');
        }

        ['content' => $content] = $this->fetcher->fetch($template->source_url);
        $hash = hash('sha256', $content);

        if (! hash_equals($sha256, $hash)) {
            throw DomainRuleViolation::on('template', 'The file changed again since you checked it. Check for updates again.');
        }

        $check = TeamTemplateCheck::of($content, $this->engines, $this->catalog->builtInIds());

        if (! $check->template instanceof TemplateDefinition) {
            throw DomainRuleViolation::on('template', $check->firstProblem() ?? 'The new version doesn’t pass the checks.');
        }

        if ($check->template->id !== $template->slug) {
            throw DomainRuleViolation::on('template', "The new version has the id “{$check->template->id}”. A template keeps its id: add it as a new template instead.");
        }

        $definition = $check->template;

        return DB::transaction(function () use ($template, $content, $hash, $definition, $user, $actor): TeamTemplate {
            $previous = $template->content_sha256;
            $template->forceFill([
                'name' => $definition->name,
                'content' => $content,
                'content_sha256' => $hash,
                'fetched_at' => now(),
                'updated_by' => $user->id,
            ])->save();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::TeamTemplateUpdated,
                actor: $actor,
                teamId: $template->team_id,
                subjectType: 'team_template',
                subjectId: $template->public_id,
                meta: ['template' => $template->slug, 'name' => $definition->name, 'url' => $template->source_url, 'sha256' => $hash, 'previousSha256' => $previous],
            ));

            return $template;
        });
    }
}
