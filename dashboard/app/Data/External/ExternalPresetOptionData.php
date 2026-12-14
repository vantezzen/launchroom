<?php

declare(strict_types=1);

namespace App\Data\External;

use App\Data\Services\ExternalSource;
use App\Support\External\ExternalCatalog;
use App\Support\External\ExternalPresetDefinition;
use App\Support\External\ExternalPresetVariables;
use Spatie\LaravelData\Data;

/**
 * A preset in Add a service → External service (D159, D162): its mark,
 * name, category and the fields its form asks for (a key/values preset
 * asks for its keys), from resources/external-services.
 */
final class ExternalPresetOptionData extends Data
{
    /**
     * @param  list<ExternalFieldData>  $fields
     * @param  list<string>  $keywords
     */
    public function __construct(
        /** The preset id. */
        public string $preset,
        public string $label,
        public string $logo,
        public string $defaultName,
        /** The category id: the sheet's groups. */
        public string $group,
        public string $groupLabel,
        public bool $checkable,
        public array $fields,
        /** Extra words the search finds it by (its variable names among them). */
        public array $keywords,
    ) {}

    /**
     * @return list<self>
     */
    public static function options(): array
    {
        return array_values(array_map(static function (ExternalPresetDefinition $preset): self {
            $fields = ExternalPresetVariables::fields(new ExternalSource($preset->id));

            return new self(
                preset: $preset->id,
                label: $preset->label(),
                logo: $preset->logo(),
                defaultName: $preset->defaultName(),
                group: $preset->category,
                groupLabel: $preset->categoryLabel(),
                checkable: $preset->isCheckable(),
                fields: $fields,
                keywords: array_values(array_unique([...$preset->keywords, ...array_map(static fn (ExternalFieldData $field): string => $field->key, $fields)])),
            );
        }, ExternalCatalog::all()));
    }
}
