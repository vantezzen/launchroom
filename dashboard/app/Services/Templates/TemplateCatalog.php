<?php

declare(strict_types=1);

namespace App\Services\Templates;

use App\Data\Blueprints\BlueprintNote;
use App\Data\Blueprints\BlueprintPreviewData;
use App\Data\Templates\TeamTemplateFactsData;
use App\Data\Templates\TemplateFirstStepData;
use App\Data\Templates\TemplateSummaryData;
use App\Drivers\DatabaseEngines\DatabaseEngines;
use App\Enums\BlueprintNoteKind;
use App\Models\Team;
use App\Models\Templates\TeamTemplate;
use App\Support\Blueprints\BlueprintPreview;
use App\Support\Git\PublicRepositoryUrl;
use App\Support\Images\CuratedPin;
use App\Support\Templates\TeamTemplateCheck;
use App\Support\Templates\TeamTemplateCheckResult;
use App\Support\Templates\TemplateCompiler;
use App\Support\Templates\TemplateDefinition;
use App\Support\Templates\TemplateInvalid;
use Illuminate\Filesystem\Filesystem;

/**
 * The curated templates shipped in `resources/templates/*.yaml`
 * (docs/17 §3.2). Files are part of the release, reviewed like code and
 * validated by `make lint-templates`; a file that doesn't parse is left
 * out of the catalog (and fails the lint).
 *
 * A team's own templates (D136, docs/17 §3.6) join it after the built-ins:
 * the stored file is checked again by the same strict compiler every time
 * it is read, so a template that stops passing (a stricter launchroom) says
 * why instead of being used.
 */
final class TemplateCatalog
{
    /** @var array<string, TemplateDefinition>|null */
    private ?array $templates = null;

    public function __construct(
        private readonly Filesystem $files,
        private readonly DatabaseEngines $engines,
    ) {}

    public static function directory(): string
    {
        return resource_path('templates');
    }

    /**
     * @return array<string, TemplateDefinition> by id, ordered by category then name
     */
    public function all(): array
    {
        if ($this->templates !== null) {
            return $this->templates;
        }

        $templates = [];

        foreach ($this->paths() as $id => $path) {
            try {
                $templates[$id] = TemplateCompiler::parse($this->files->get($path), $id);
            } catch (TemplateInvalid) {
                continue;
            }
        }

        $order = array_flip(array_keys(TemplateCompiler::CATEGORIES));
        uasort($templates, static fn (TemplateDefinition $a, TemplateDefinition $b): int => [$order[$a->category] ?? 99, $a->name] <=> [$order[$b->category] ?? 99, $b->name]);

        return $this->templates = $templates;
    }

    public function template(string $id): ?TemplateDefinition
    {
        return $this->all()[$id] ?? null;
    }

    /**
     * What a template (`services.from_template`) asks for once it runs
     * (D185): launchroom's own, else the team's.
     */
    public function firstStep(string $id, Team $team): ?TemplateFirstStepData
    {
        $template = $this->template($id);

        if (! $template instanceof TemplateDefinition) {
            $own = TeamTemplate::query()->where('team_id', $team->id)->where('slug', $id)->first();
            $template = $own instanceof TeamTemplate ? $this->teamTemplate($own) : null;
        }

        return $template?->firstStep;
    }

    /**
     * The template whose upstream repository this is (D70): "This is Umami.
     * The Umami template sets up its database and secrets for you."
     */
    public function forRepository(PublicRepositoryUrl $url): ?TemplateDefinition
    {
        $canonical = $url->canonical();

        return array_find($this->all(), static fn (TemplateDefinition $template): bool => in_array($canonical, $template->repositories, true));
    }

    /**
     * Template pins of one image repository (docs/04 §14.1): newer pins are
     * update candidates for services running that image.
     *
     * @return list<CuratedPin>
     */
    public function pinsFor(string $registry, string $repository): array
    {
        $pins = [];

        foreach ($this->all() as $template) {
            foreach ($template->pins() as $pin) {
                if ($pin->registry === $registry && $pin->repository === $repository) {
                    $pins[] = $pin;
                }
            }
        }

        return $pins;
    }

    /**
     * @return array<string, string> id => path
     */
    public function paths(): array
    {
        $paths = [];

        foreach ($this->files->glob(self::directory().'/*.yaml') as $path) {
            if (is_string($path)) {
                $paths[basename($path, '.yaml')] = $path;
            }
        }

        ksort($paths);

        return $paths;
    }

    /**
     * Problems per file (`make lint-templates`).
     *
     * @return array<string, list<string>>
     */
    public function lint(): array
    {
        $problems = [];
        $owners = [];

        foreach ($this->paths() as $id => $path) {
            try {
                $template = TemplateCompiler::parse($this->files->get($path), $id);
                $problems[$id] = TemplateCompiler::lint($template, $this->engines);

                foreach ($template->repositories as $repository) {
                    if (isset($owners[$repository])) {
                        $problems[$id][] = "{$repository} is already listed by {$owners[$repository]}: a repository recommends one template.";
                    }

                    $owners[$repository] ??= $id;
                }
            } catch (TemplateInvalid $e) {
                $problems[$id] = $e->problems;
            }
        }

        return $problems;
    }

    /**
     * @return list<TemplateSummaryData>
     */
    public function summaries(): array
    {
        $summaries = [];

        foreach ($this->all() as $template) {
            $summary = $this->summary($template);

            if ($summary instanceof TemplateSummaryData) {
                $summaries[] = $summary;
            }
        }

        return $summaries;
    }

    /**
     * launchroom's templates first, then the team's own.
     *
     * @return list<TemplateSummaryData>
     */
    public function summariesFor(Team $team): array
    {
        return [...$this->summaries(), ...$this->teamSummaries($team)];
    }

    /**
     * Ids of launchroom's own templates: a team's template can't take one.
     *
     * @return list<string>
     */
    public function builtInIds(): array
    {
        return array_map(strval(...), array_keys($this->paths()));
    }

    /**
     * @return list<TemplateSummaryData>
     */
    public function teamSummaries(Team $team): array
    {
        return array_values(TeamTemplate::query()
            ->where('team_id', $team->id)
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(fn (TeamTemplate $template): TemplateSummaryData => $this->teamSummary($template))
            ->all());
    }

    /**
     * The team's template as the gallery shows it; when the stored file no
     * longer passes, a card that says why (it can still be removed or
     * updated).
     */
    public function teamSummary(TeamTemplate $template): TemplateSummaryData
    {
        $check = $this->check($template);
        $summary = $check->template instanceof TemplateDefinition ? $this->summary($check->template, $this->facts($template, $check)) : null;

        if ($summary instanceof TemplateSummaryData) {
            return $summary;
        }

        $facts = $this->facts($template, $check);

        if ($facts->problems === []) {
            $facts->problems = [new BlueprintNote(BlueprintNoteKind::Refused, 'The template no longer compiles.')];
        }

        return new TemplateSummaryData(
            id: $template->slug,
            name: $template->name,
            tagline: 'Open it to see what to fix.',
            description: '',
            category: 'developer',
            logo: 'app',
            website: null,
            license: null,
            inputs: [],
            preview: new BlueprintPreviewData([], [], 0.0, 0, 0),
            needsRepository: false,
            teamTemplate: $facts,
        );
    }

    /**
     * The team's template, ready to compile; null when it no longer passes.
     */
    public function teamTemplate(TeamTemplate $template): ?TemplateDefinition
    {
        return $this->check($template)->template;
    }

    private function check(TeamTemplate $template): TeamTemplateCheckResult
    {
        // No reserved ids here: a template stored before launchroom shipped
        // one with the same id stays usable (they have their own routes).
        return TeamTemplateCheck::of($template->content, $this->engines);
    }

    private function facts(TeamTemplate $template, TeamTemplateCheckResult $check): TeamTemplateFactsData
    {
        return new TeamTemplateFactsData(
            publicId: $template->public_id,
            source: $template->source,
            sourceUrl: $template->source_url,
            fetchedAt: $template->fetched_at?->toIso8601String(),
            updatedAt: $template->updated_at?->toIso8601String(),
            images: $check->images,
            problems: array_values(array_filter($check->notes, static fn (BlueprintNote $note): bool => $note->kind === BlueprintNoteKind::Refused)),
        );
    }

    public function summary(TemplateDefinition $template, ?TeamTemplateFactsData $teamTemplate = null): ?TemplateSummaryData
    {
        $samples = [];

        foreach ($template->inputs as $input) {
            // Stand-ins for the picture only; the real values come from the guided setup.
            $samples[$input->id] = match ($input->type) {
                'email' => 'admin@example.com',
                'text' => $input->placeholder ?? 'example',
                default => '',
            };
        }

        try {
            $translation = TemplateCompiler::compile($template, $samples, $this->engines, $template->needsRepository());
        } catch (TemplateInvalid) {
            return null;
        }

        return new TemplateSummaryData(
            id: $template->id,
            name: $template->name,
            tagline: $template->tagline,
            description: $template->description,
            category: $template->category,
            logo: $template->logo,
            website: $template->website,
            license: $template->license,
            inputs: $template->inputs,
            preview: BlueprintPreview::of($translation->blueprint),
            needsRepository: $template->needsRepository(),
            notes: $template->notes,
            starter: $template->starter,
            signIn: $template->signIn,
            teamTemplate: $teamTemplate,
        );
    }
}
