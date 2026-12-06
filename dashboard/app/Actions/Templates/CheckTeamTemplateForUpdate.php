<?php

declare(strict_types=1);

namespace App\Actions\Templates;

use App\Data\Templates\TemplateUpdateData;
use App\Enums\Templates\TeamTemplateSource;
use App\Exceptions\DomainRuleViolation;
use App\Models\Templates\TeamTemplate;
use App\Services\Templates\TeamTemplateChecks;
use App\Services\Templates\TemplateFetcher;
use App\Support\Templates\TemplateDefinition;
use App\Support\Templates\TemplateDiff;

/**
 * "Check for updates" on a URL template (D136): reads the file at its
 * address again and says what would change. Never applies anything; an
 * unchanged file only moves "fetched" to now. The caller authorizes.
 */
final readonly class CheckTeamTemplateForUpdate
{
    public function __construct(
        private TemplateFetcher $fetcher,
        private TeamTemplateChecks $checks,
    ) {}

    public function handle(TeamTemplate $template): TemplateUpdateData
    {
        if ($template->source !== TeamTemplateSource::Url || $template->source_url === null) {
            return new TemplateUpdateData(changed: false, error: 'Only templates added from a URL can check for updates. Add the new file again to replace it.');
        }

        try {
            ['content' => $content] = $this->fetcher->fetch($template->source_url);
        } catch (DomainRuleViolation $e) {
            return new TemplateUpdateData(changed: false, error: $e->getMessage());
        }

        $sha256 = hash('sha256', $content);

        if (hash_equals($template->content_sha256, $sha256)) {
            $template->forceFill(['fetched_at' => now()])->save();

            return new TemplateUpdateData(changed: false, sha256: $sha256);
        }

        $check = $this->checks->check($template->team, $content, $template->source_url, $template);
        $current = $this->checks->parse($template->content);
        $next = $this->checks->parse($content);
        $changes = $current instanceof TemplateDefinition && $next instanceof TemplateDefinition ? TemplateDiff::between($current, $next) : [];

        return new TemplateUpdateData(changed: true, changes: $changes, check: $check, sha256: $sha256);
    }
}
