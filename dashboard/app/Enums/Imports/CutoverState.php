<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * Where one imported domain's traffic goes (docs/25 §6.5), from its latest
 * DNS check: still the old platform, pointing here but not answering yet
 * (proxy, certificate), or served by launchroom.
 */
enum CutoverState: string
{
    /** Not added yet (the project is being created) or its DNS still points elsewhere. */
    case AtSource = 'at_source';
    /** The records point here; launchroom checks until requests arrive. */
    case Switching = 'switching';
    /** launchroom serves it. */
    case Live = 'live';

    public function label(): string
    {
        return match ($this) {
            self::AtSource => 'Old platform serves traffic',
            self::Switching => 'Switching',
            self::Live => 'launchroom serves traffic',
        };
    }
}
