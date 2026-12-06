<?php

declare(strict_types=1);

namespace App\Data\Templates;

use App\Data\Blueprints\BlueprintNote;
use App\Enums\Templates\TeamTemplateSource;
use Spatie\LaravelData\Data;

/**
 * What a template added by the team carries besides the template itself
 * (D136): where it came from, the images it runs and, when the file no
 * longer passes launchroom's checks, why.
 */
final class TeamTemplateFactsData extends Data
{
    /**
     * @param  list<TemplateImageData>  $images
     * @param  list<BlueprintNote>  $problems  empty while the template is usable
     */
    public function __construct(
        public string $publicId,
        public TeamTemplateSource $source,
        /** The https address it is read from (URL templates). */
        public ?string $sourceUrl,
        /** When the stored file was last read from its address (ISO 8601). */
        public ?string $fetchedAt,
        /** When the stored file last changed (ISO 8601). */
        public ?string $updatedAt,
        public array $images = [],
        public array $problems = [],
    ) {}
}
