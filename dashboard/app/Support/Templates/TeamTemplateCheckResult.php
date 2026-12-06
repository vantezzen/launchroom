<?php

declare(strict_types=1);

namespace App\Support\Templates;

use App\Data\Blueprints\BlueprintNote;
use App\Data\Templates\TemplateImageData;

/**
 * The outcome of {@see TeamTemplateCheck}: the template when nothing blocks
 * it, the notes (refused blocks, warnings advise) and the images it runs.
 */
final readonly class TeamTemplateCheckResult
{
    /**
     * @param  list<BlueprintNote>  $notes
     * @param  list<TemplateImageData>  $images
     */
    public function __construct(
        public ?TemplateDefinition $template,
        public array $notes,
        public array $images,
        public ?string $slug,
    ) {}

    public function passes(): bool
    {
        return $this->template instanceof TemplateDefinition;
    }

    /**
     * The first blocking problem as one sentence, with its line.
     */
    public function firstProblem(): ?string
    {
        foreach ($this->notes as $note) {
            if ($note->kind->value === 'refused') {
                return $note->message.($note->line !== null ? " (line {$note->line})" : '');
            }
        }

        return null;
    }
}
