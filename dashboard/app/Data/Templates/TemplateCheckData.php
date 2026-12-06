<?php

declare(strict_types=1);

namespace App\Data\Templates;

use App\Data\Blueprints\BlueprintNote;
use Spatie\LaravelData\Data;

/**
 * The live check of a template someone is adding (D136): the template as
 * the gallery would show it when it passes, and every problem with its line
 * when it doesn't. Nothing is stored.
 */
final class TemplateCheckData extends Data
{
    /**
     * @param  list<BlueprintNote>  $notes  refused notes block saving; warnings don't
     * @param  list<TemplateImageData>  $images
     */
    public function __construct(
        public ?TemplateSummaryData $template = null,
        public array $notes = [],
        public array $images = [],
        /** The file's `id` when it has one. */
        public ?string $slug = null,
        /** Name of the team's template with the same id, which saving replaces. */
        public ?string $replaces = null,
        /** The address it was read from, after cleaning up (URL templates). */
        public ?string $url = null,
        /** Why the file couldn't be read at all (unreachable URL, too large, not YAML). */
        public ?string $error = null,
    ) {}
}
