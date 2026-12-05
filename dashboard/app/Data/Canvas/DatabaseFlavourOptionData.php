<?php

declare(strict_types=1);

namespace App\Data\Canvas;

use App\Enums\DatabaseFlavour;
use Spatie\LaravelData\Data;

/**
 * A flavour the "Add database" form offers for its engine (D132), with the
 * versions it has an image for (newest first) and why the team's servers
 * can't run it, when they can't.
 */
final class DatabaseFlavourOptionData extends Data
{
    /**
     * @param  list<string>  $versions
     */
    public function __construct(
        public DatabaseFlavour $flavour,
        public string $label,
        public string $tagline,
        public array $versions,
        /** Why this team can't use it (its servers' platform), shown on the disabled card. */
        public ?string $unavailable = null,
    ) {}
}
