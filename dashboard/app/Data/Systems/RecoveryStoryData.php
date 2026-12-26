<?php

declare(strict_types=1);

namespace App\Data\Systems;

use App\Enums\Recoveries\RecoveryStoryKind;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

/**
 * Something launchroom fixed by itself, as a finished story (D167): the
 * page writes "{title} at {time}. {outcome}" in the viewer's time zone,
 * "web stopped responding at 03:12. Restarted, back in 8 seconds."
 */
final class RecoveryStoryData extends Data
{
    public function __construct(
        public string $id,
        public RecoveryStoryKind $kind,
        /** "web stopped responding", without the time. */
        public string $title,
        /** "Restarted, back in 8 seconds." */
        public string $outcome,
        /** Where: "shop", "shop, staging"; null for launchroom's own services. */
        public ?string $context,
        /** When it went wrong. */
        public CarbonInterface $at,
        public ?string $href,
    ) {}
}
