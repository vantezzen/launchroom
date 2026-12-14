<?php

declare(strict_types=1);

namespace App\Data\External;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * "Found 3 outside services in your variables" (D162): one provider found
 * in the apps' variables, with the services and variables that name it and
 * the environments its values move from. Names only, never values.
 */
final class ExternalSuggestionData extends Data
{
    /**
     * @param  list<ExternalSuggestionServiceData>  $services
     * @param  list<string>  $environments  where every value it needs is there: those move
     * @param  list<string>  $incomplete  where something is missing, like "staging (From address)": those stay as they are
     */
    public function __construct(
        /** The suggestion's id: the preset and the services, stable while the variables stay. */
        public string $id,
        public string $preset,
        public string $label,
        public string $logo,
        public string $category,
        public string $serviceName,
        #[DataCollectionOf(ExternalSuggestionServiceData::class)]
        public array $services,
        public array $environments,
        public array $incomplete,
    ) {}
}
