<?php

declare(strict_types=1);

namespace App\Services\Templates;

use App\Data\Blueprints\BlueprintNote;
use App\Data\Templates\TemplateCheckData;
use App\Data\Templates\TemplateSummaryData;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\BlueprintNoteKind;
use App\Models\Team;
use App\Models\Templates\TeamTemplate;
use App\Support\Compose\ComposeRejected;
use App\Support\Compose\ComposeYaml;
use App\Support\Templates\TeamTemplateCheck;
use App\Support\Templates\TemplateCompiler;
use App\Support\Templates\TemplateDefinition;
use App\Support\Templates\TemplateInvalid;

/**
 * The live check of a template a team adds or updates (D136): the strict
 * check, the template as the gallery would show it, and whether it replaces
 * one of the team's templates. Nothing is stored.
 */
final readonly class TeamTemplateChecks
{
    public function __construct(
        private DatabaseEngines $engines,
        private TemplateCatalog $catalog,
    ) {}

    /**
     * @param  TeamTemplate|null  $updating  the template a new version is for: its id may not change
     */
    public function check(Team $team, string $content, ?string $url = null, ?TeamTemplate $updating = null): TemplateCheckData
    {
        $result = TeamTemplateCheck::of($content, $this->engines, $this->catalog->builtInIds());
        $notes = $result->notes;
        $summary = $result->template instanceof TemplateDefinition ? $this->catalog->summary($result->template) : null;

        if ($result->template instanceof TemplateDefinition && ! $summary instanceof TemplateSummaryData) {
            $notes[] = new BlueprintNote(BlueprintNoteKind::Refused, 'The template doesn’t compile with its sample inputs.');
        }

        if ($updating instanceof TeamTemplate && $result->slug !== null && $result->slug !== $updating->slug) {
            $notes[] = new BlueprintNote(BlueprintNoteKind::Refused, "The new version has the id “{$result->slug}”. A template keeps its id: add it as a new template instead.", 'id');
            $summary = null;
        }

        $replaces = ! $updating instanceof TeamTemplate && $result->slug !== null
            ? TeamTemplate::query()->where('team_id', $team->id)->where('slug', $result->slug)->value('name')
            : null;

        return new TemplateCheckData(
            template: $summary,
            notes: $notes,
            images: $result->images,
            slug: $result->slug,
            replaces: is_string($replaces) ? $replaces : null,
            url: $url,
        );
    }

    /**
     * The file as a template definition for comparing versions, without the
     * strict checks; null when it doesn't parse.
     */
    public function parse(string $content): ?TemplateDefinition
    {
        try {
            $data = ComposeYaml::parse($content);

            return TemplateCompiler::parse($content, is_string($data['id'] ?? null) ? $data['id'] : '');
        } catch (ComposeRejected|TemplateInvalid) {
            return null;
        }
    }
}
