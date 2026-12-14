<?php

declare(strict_types=1);

namespace App\Enums\External;

/**
 * Which values an external service has in previews (D159). Previews get
 * them as rows targeted at all previews, rewritten whenever the source
 * environment's values are saved (App\Services\External\ExternalValues).
 */
enum ExternalPreviewValues: string
{
    /** A lasting environment other than production (staging), when it has values; else none. */
    case Staging = 'staging';

    /** Connections inject nothing in previews; the edge says "Not in previews". */
    case None = 'none';

    /** Production's values: an opt-in, refused while "production secrets must differ from preview" is on. */
    case Production = 'production';

    public function label(): string
    {
        return match ($this) {
            self::Staging => 'Use staging’s values',
            self::None => 'Leave out',
            self::Production => 'Use production’s values',
        };
    }
}
